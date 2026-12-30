package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"slices"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type selectionResponse struct {
	Result struct {
		RecordSelection struct {
			Token string `json:"token"`
		} `json:"recordSelection"`
		AppliedFilters map[string]any    `json:"appliedFilters"`
		Search         string            `json:"search"`
		ColumnSearches map[string]string `json:"columnSearches"`
		NextCursor     string            `json:"nextCursor"`
		PreviousCursor string            `json:"previousCursor"`
		Records        []struct {
			Key      string `json:"key"`
			Selected bool   `json:"selected"`
		} `json:"records"`
	} `json:"result"`
}

func TestTableSelectionAndRecordActionsShareViewChecksButNotTargets(t *testing.T) {
	inspect := actions.NewAction("inspect").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (int64, error) {
		record, err := ctx.Subject[project]()
		if err != nil {
			return 0, err
		}

		return record.ID, nil
	}))
	archive := actions.NewAction("archive").RecordHandler(func(_ context.Context, record *project) (int64, error) {
		return record.ID, nil
	})
	displayReads := 0
	table := tables.NewTable().Columns(
		tables.NewTextColumn("name").Requires(func(*filament.Context) ([]string, error) {
			displayReads++

			return []string{"status"}, nil
		}),
		tables.NewTextColumn("active").Toggleable(true).ToggledHiddenByDefault(true),
	).Paginated(3).
		RecordActions(inspect).RecordAction("inspect").ToolbarActions(actions.NewBulkAction(archive)).
		SelectCurrentPageOnly(true).CheckIfRecordIsSelectableUsing(func(_ *filament.Context, record filament.Record) (bool, error) {
		return record.Attributes["active"] == true && record.Key != int64(2), nil
	})
	checks := 0
	projects := filament.NewResource[project]().Table(table).Actions(archive).
		AuthorizeRecordUsing(func(_ context.Context, record *project) error {
			checks++

			return auth.Allow(record.Active && record.ID != 3)
		})
	page := filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable()))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 1})
	for id := int64(1); id <= 3; id++ {
		if err := model.Create(client.Context(), &project{ID: id, Active: true}); err != nil {
			t.Fatal(err)
		}
	}
	result := client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"select": []string{"1"}}, nil)).AssertOK().
		AssertJSONCount("result.records.0.cells", 1).
		AssertJSONPath("result.records.0.selected", true).
		AssertJSONPath("result.records.1.selectable", false).AssertJSONPath("result.records.1.recordAction", "projects.recordActions-32.inspect").
		AssertJSONPath("result.records.2.selectable", false).AssertJSONMissingPath("result.records.2.recordActions").JSON[selectionResponse]().Result
	if checks != 3 {
		t.Fatalf("got %d view checks, want one per record", checks)
	}
	row := call("projects.recordActions-32.inspect", "action", nil, nil)
	row["table"] = map[string]any{"component": "projects", "key": "2"}
	client.PostJSON(methodsURL, row).AssertOK().AssertJSONPath("result", 2)
	row["table"] = map[string]any{"component": "projects", "key": "2", "selection": result.RecordSelection.Token}
	client.PostJSON(methodsURL, row).AssertNotFound()
	bulk := call("projects.toolbarActions.archive", "action", nil, nil)
	bulk["table"] = map[string]any{"component": "projects", "selection": result.RecordSelection.Token, "page": 2}
	client.PostJSON(methodsURL, bulk).AssertConflict()
	bulk["table"] = map[string]any{"component": "projects", "selection": result.RecordSelection.Token}
	client.PostJSON(methodsURL, bulk).AssertOK().AssertJSONPath("result.bulkResults", []filament.BulkActionResult{{Key: "1", Status: "completed"}})
	if displayReads != 1 {
		t.Fatalf("got %d display reads, want one for getRecords only", displayReads)
	}
}

func TestTableSelectionSharesTheSelectionAndBulkActionCases(t *testing.T) {
	var records struct {
		Open, Closed []int64
		PageSize     int
	}
	var fixture struct {
		Cases []struct {
			Name           string
			Keep, PageOnly bool
			Maximum        int
			Mode           filament.PaginationMode
			Steps          []struct {
				Arguments               map[string]any
				Status, Count, Excluded int
				Message                 string
				All                     bool
				Selected                []string
			}
			Results []filament.BulkActionResult
		}
	}
	for path, target := range map[string]any{"bulk-actions.json": &records, "table-selection.json": &fixture} {
		data, err := os.ReadFile("../../conformance/" + path)
		if err != nil {
			t.Fatal(err)
		}
		if err := json.Unmarshal(data, target); err != nil {
			t.Fatal(err)
		}
	}
	for _, test := range fixture.Cases {
		t.Run(test.Name, func(t *testing.T) {
			archive := actions.NewAction("archive").RecordHandler(func(ctx context.Context, record *project) (int64, error) {
				if err := auth.Allow(record.ID != 2 && record.ID != 4); err != nil {
					return 0, err
				}
				if record.ID == 5 {
					return 0, filament.ErrActionFailed
				}

				return record.ID, model.Update(ctx, record, db.Values{"status": "archived"})
			})
			bulk := actions.NewBulkAction(archive).DeselectRecordsAfterCompletion(func(*filament.Context) (bool, error) { return !test.Keep, nil })
			table := tables.NewTable().Columns(tables.NewTextColumn("status").Searchable(true).SearchableIsIndividual(true)).
				SortQuery("newest", func(_ context.Context, query *model.Builder[project], _ db.Direction) *model.Builder[project] {
					return query.OrderByDesc("id")
				}).
				ToolbarActions(actions.NewActionGroup("bulk").Actions([]filament.Component{bulk})).
				CheckIfRecordIsSelectableUsing(func(_ *filament.Context, record filament.Record) (bool, error) {
					if len(record.Attributes) != 1 || record.Attributes["status"] == nil {
						t.Fatalf("got %v, want only the projected status", record.Attributes)
					}

					return record.Key != int64(3), nil
				}).PaginationMode(test.Mode).SelectCurrentPageOnly(test.PageOnly).DeselectAllRecordsWhenFiltered(!test.Keep)
			if test.Maximum > 0 {
				table.MaxSelectableRecords(func(*filament.Context) (int, error) { return test.Maximum, nil })
			}
			projects := filament.NewResource[project]().Table(table).Actions(archive).
				List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("status")}).Paginated(records.PageSize))
			client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).ActingAs(&projectUser{ID: 1})
			for status, ids := range map[string][]int64{"open": records.Open, "closed": records.Closed} {
				for _, id := range ids {
					if err := model.Create(client.Context(), &project{ID: id, Status: status}); err != nil {
						t.Fatal(err)
					}
				}
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.props.slot", "toolbarActions").
				AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.bulk", true)
			var applied selectionResponse
			for _, step := range test.Steps {
				arguments := step.Arguments
				if _, supplied := arguments["filters"]; !supplied {
					arguments["filters"] = map[string]any{"status": "open"}
				}
				if token := applied.Result.RecordSelection.Token; token != "" {
					arguments["selection"] = token
				}
				response := client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil))
				if step.Status != 0 {
					response.AssertStatus(step.Status).AssertInvalid("arguments.selection")
					if step.Message != "" {
						response.AssertJSONPath("errors", map[string][]string{"arguments.selection": {step.Message}})
					}

					continue
				}
				applied = response.AssertOK().JSON[selectionResponse]()
				result := applied.Result
				if test.Mode != filament.PaginationModeDefault {
					response.AssertJSONMissingPath("result.total")
				}
				if step.Count == 0 {
					response.AssertJSONMissingPath("result.recordSelection")
				} else {
					response.AssertJSONPath("result.recordSelection.count", step.Count).AssertJSONPath("result.recordSelection.all", step.All).
						AssertJSONPath("result.recordSelection.excluded", step.Excluded)
				}
				var selected []string
				for _, row := range result.Records {
					if row.Selected {
						selected = append(selected, row.Key)
					}
				}
				if step.Selected != nil && !slices.Equal(selected, step.Selected) {
					t.Fatalf("got selected %v, want %v", selected, step.Selected)
				}
			}
			if test.Results == nil {
				return
			}
			if _, err := db.Table("projects").WhereEq("id", 9).Update(client.Context(), db.Values{"status": "open"}); err != nil {
				t.Fatal(err)
			}
			request := call("projects.toolbarActions.bulk.archive", "action", nil, nil)
			arguments := map[string]any{"component": "projects", "selection": applied.Result.RecordSelection.Token, "filters": applied.Result.AppliedFilters}
			if applied.Result.Search != "" {
				arguments["search"] = applied.Result.Search
			}
			if len(applied.Result.ColumnSearches) > 0 {
				arguments["columnSearches"] = applied.Result.ColumnSearches
			}
			request["table"] = arguments
			client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.bulkResults", test.Results).
				AssertJSONPath("result.deselectRecordsAfterCompletion", !test.Keep)
		})
	}
}

func TestTableSelectionRechecksSearchPermissionAfterEachWrite(t *testing.T) {
	for _, test := range []struct {
		name string
		keep bool
	}{
		{"applied search", false},
		{"frozen keys after removing the search", true},
	} {
		t.Run(test.name, func(t *testing.T) {
			allowed := true
			archive := actions.NewAction("archive").RecordHandler(func(ctx context.Context, record *project) (int64, error) {
				allowed = false

				return record.ID, model.Update(ctx, record, db.Values{"status": "archived"})
			})
			matches := func(_ context.Context, query *model.Builder[project], search string) *model.Builder[project] {
				return query.WhereEq("status", search)
			}
			status := tables.NewTextColumn("status").Searchable(func(context.Context) (bool, error) { return allowed, nil }).SearchableQuery(matches).SearchableIsIndividual(true)
			summary := tables.NewTextColumn("summary").State("Project").Searchable(func(context.Context) (bool, error) { return !allowed, nil }).SearchableQuery(matches)
			table := tables.NewTable().Columns(status, summary).ToolbarActions(actions.NewBulkAction(archive)).DeselectAllRecordsWhenFiltered(!test.keep)
			projects := filament.NewResource[project]().Table(table).Actions(archive)
			client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).ActingAs(&projectUser{ID: 1})
			for index, status := range []string{"open", "open", "closed"} {
				if err := model.Create(client.Context(), &project{ID: int64(index + 1), Status: status}); err != nil {
					t.Fatal(err)
				}
			}
			arguments := map[string]any{"selectAll": true}
			if test.keep {
				arguments["columnSearches"] = map[string]string{"status": "open"}
			} else {
				arguments["search"] = "open"
			}
			result := client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil)).AssertOK().
				AssertJSONPath("result.recordSelection.count", 2).JSON[selectionResponse]().Result
			request := call("projects.toolbarActions.archive", "action", nil, nil)
			applied := map[string]any{"component": "projects", "selection": result.RecordSelection.Token}
			request["table"] = applied
			if !test.keep {
				client.PostJSON(methodsURL, request).AssertConflict()
				applied["search"] = result.Search
			}
			client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
				{Key: "1", Status: "completed"}, {Key: "2", Status: "rejected"},
			})
			client.AssertDatabaseHas("projects", db.Values{"id": 1, "status": "archived"}).
				AssertDatabaseHas("projects", db.Values{"id": 2, "status": "open"})
		})
	}
}

func TestTableSelectionRejectsRemappedFiltersEvenWhenKeepingRecordsAcrossFilterChanges(t *testing.T) {
	column := "status"
	archive := actions.NewAction("archive").RecordHandler(func(context.Context, *project) (int, error) {
		if column != "status" {
			t.Error("the handler ran after the filter changed attributes")
		}
		column = "name"

		return 0, nil
	})
	table := tables.NewTable().Columns(tables.NewTextColumn("status"), tables.NewTextColumn("name")).
		ToolbarActions(actions.NewBulkAction(archive))
	projects := filament.NewResource[project]().Table(table).Actions(archive).
		List(filament.NewRecordList().Filters(func(context.Context, []filament.ListFilter) ([]filament.ListFilter, error) {
			return []filament.ListFilter{filters.NewTextFilter("match").Attribute(column)}, nil
		}))
	page := filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable(), projects.GetTable().Key("retained").DeselectAllRecordsWhenFiltered(false)))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Status: "open", Name: "open"}); err != nil {
		t.Fatal(err)
	}
	applied := map[string]any{"match": "open"}
	for _, component := range []string{"projects", "retained"} {
		column = "status"
		result := client.PostJSON(methodsURL, call(component, "getRecords", map[string]any{"selectAll": true, "filters": applied}, nil)).
			AssertOK().AssertJSONPath("result.recordSelection.count", 1).JSON[selectionResponse]().Result
		column = "name"
		request := call(component+".toolbarActions.archive", "action", nil, nil)
		request["table"] = map[string]any{"component": component, "filters": applied, "selection": result.RecordSelection.Token}
		client.PostJSON(methodsURL, request).AssertConflict()
		client.PostJSON(methodsURL, call(component, "getRecords", map[string]any{"filters": map[string]any{}, "selection": result.RecordSelection.Token}, nil)).
			AssertOK().AssertJSONMissingPath("result.recordSelection")
	}
	column = "status"
	if err := model.Create(client.Context(), &project{ID: 2, Status: "open", Name: "open"}); err != nil {
		t.Fatal(err)
	}
	result := client.PostJSON(methodsURL, call("retained", "getRecords", map[string]any{"selectAll": true, "filters": applied}, nil)).
		AssertOK().JSON[selectionResponse]().Result
	request := call("retained.toolbarActions.archive", "action", nil, nil)
	request["table"] = map[string]any{"component": "retained", "filters": applied, "selection": result.RecordSelection.Token}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
		{Key: "1", Status: "completed"}, {Key: "2", Status: "rejected"},
	})
}

func TestTableSelectionRechecksTheOriginalMountedSelectOptionAfterEachWrite(t *testing.T) {
	for _, clear := range []bool{true, false} {
		name := "keep"
		if clear {
			name = "clear"
		}
		t.Run(name, func(t *testing.T) {
			// The option key is "005", but the database comparison uses the integer 5.
			options := []forms.SelectOption{forms.NewSelectOption("005", "Five"), forms.NewSelectOption("010", "Ten")}
			budget := filters.NewSelectFilter("cost").Attribute("budget").Options(func(context.Context) ([]forms.SelectOption, error) {
				return options, nil
			})
			archive := actions.NewAction("archive").RecordHandler(func(ctx context.Context, record *project) (int64, error) {
				if record.ID == 1 {
					options = options[1:]
				}

				return record.ID, model.Update(ctx, record, db.Values{"status": "archived"})
			})
			projects := filament.NewResource[project]().Actions(archive).
				Table(tables.NewTable().Columns(tables.NewTextColumn("budget")).ToolbarActions(actions.NewBulkAction(archive)))
			mounted := projects.GetTable().Filters([]filament.ListFilter{budget}).DeselectAllRecordsWhenFiltered(clear)
			client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(mounted)))).ActingAs(&projectUser{ID: 1})
			for _, id := range []int64{1, 2} {
				if err := model.Create(client.Context(), &project{ID: id, Budget: 5, Status: "open"}); err != nil {
					t.Fatal(err)
				}
			}
			applied := map[string]any{"cost": "005"}
			result := client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"selectAll": true, "filters": applied}, nil)).
				AssertOK().AssertJSONPath("result.recordSelection.count", 2).JSON[selectionResponse]().Result
			request := call("projects.toolbarActions.archive", "action", nil, nil)
			request["table"] = map[string]any{"component": "projects", "filters": applied, "selection": result.RecordSelection.Token}
			client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
				{Key: "1", Status: "completed"}, {Key: "2", Status: "rejected"},
			})
			client.AssertDatabaseHas("projects", db.Values{"id": 1, "status": "archived"}).
				AssertDatabaseHas("projects", db.Values{"id": 2, "status": "open"})
		})
	}
}

func TestTableSelectionRebuildsResourceAndListRestrictionsAfterEachWrite(t *testing.T) {
	allowed := []int64{1, 2, 3}
	ceiling := int64(3)
	archive := actions.NewAction("archive").RecordHandler(func(ctx context.Context, record *project) (int64, error) {
		if err := model.Update(ctx, record, db.Values{"status": "archived"}); err != nil {
			return 0, err
		}
		allowed, ceiling = []int64{1, 3}, 2

		return record.ID, nil
	})
	list := filament.NewRecordList().ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
		return query.WhereIn("id", allowed)
	})
	table := tables.NewTable().Columns(tables.NewTextColumn("status")).ToolbarActions(actions.NewBulkAction(archive)).DeselectAllRecordsWhenFiltered(false)
	projects := filament.NewResource[project]().Table(table).Actions(archive).List(list).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.Where("id", "<=", ceiling)
		})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).ActingAs(&projectUser{ID: 1})
	for _, id := range allowed {
		if err := model.Create(client.Context(), &project{ID: id, Status: "open"}); err != nil {
			t.Fatal(err)
		}
	}
	result := client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"selectAll": true}, nil)).
		AssertOK().AssertJSONPath("result.recordSelection.count", 3).JSON[selectionResponse]().Result
	request := call("projects.toolbarActions.archive", "action", nil, nil)
	request["table"] = map[string]any{"component": "projects", "selection": result.RecordSelection.Token}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
		{Key: "1", Status: "completed"}, {Key: "2", Status: "rejected"}, {Key: "3", Status: "rejected"},
	})
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "status": "archived"}).
		AssertDatabaseHas("projects", db.Values{"id": 2, "status": "open"}).
		AssertDatabaseHas("projects", db.Values{"id": 3, "status": "open"})
}

func TestTableSelectionScopesSnapshotsToTheResolvedTabAndRechecksNamedListsAndTabPredicates(t *testing.T) {
	for _, test := range []struct {
		name, status string
		keep         bool
	}{
		{"same filters", "open", false},
		{"retain after editing filters", "closed", true},
	} {
		t.Run(test.name, func(t *testing.T) {
			ceiling := int64(5)
			archive := actions.NewAction("archive").RecordHandler(func(ctx context.Context, record *project) (int64, error) {
				// The first write removes 2 from the named list and 3 from the tab.
				if _, err := db.Table("projects").WhereEq("id", 2).Update(ctx, db.Values{"active": false}); err != nil {
					return 0, err
				}
				ceiling = 2

				return record.ID, model.Update(ctx, record, db.Values{"status": "archived"})
			})
			page := filament.NewListRecords("/").Tabs(
				filament.NewListTab("all"),
				filament.NewListTab("team").List("active"),
				filament.NewListTab("mine").List("active").ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
					return query.Where("id", "<=", ceiling)
				}),
			)
			table := tables.NewTable().Columns(tables.NewTextColumn("status")).ToolbarActions(actions.NewBulkAction(archive)).DeselectAllRecordsWhenFiltered(!test.keep)
			projects := filament.NewResource[project]().Table(table).Actions(archive).Lists(map[string]*filament.RecordList{
				"active": filament.NewRecordList().Where("active", true).Paginated(1).Filters([]filament.ListFilter{filters.NewTextFilter("status")}),
			}).Pages(map[string]*filament.Page{"index": page})
			client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 1})
			for index, status := range []string{"open", "open", "open", "open", "closed", "open"} {
				id := int64(index + 1)
				if err := model.Create(client.Context(), &project{ID: id, Status: status, Active: id != 4}); err != nil {
					t.Fatal(err)
				}
			}
			const path = "/admin/projects"
			applied := map[string]any{"status": "open"}
			result := client.PostJSON(path, call("projects", "getRecords", map[string]any{"tab": "mine", "filters": applied, "selectAll": true}, nil)).
				AssertOK().AssertJSONPath("result.activeTab", "mine").AssertJSONCount("result.records", 1).
				AssertJSONPath("result.recordSelection.count", 3).JSON[selectionResponse]().Result
			token := result.RecordSelection.Token
			client.PostJSON(path+"?tab=mine", call("projects", "getRecords", map[string]any{"selection": token, "filters": applied}, nil)).
				AssertOK().AssertJSONPath("result.recordSelection.token", token)
			client.PostJSON(path, call("projects", "getRecords", map[string]any{"tab": "team", "selection": token, "filters": applied}, nil)).
				AssertOK().AssertJSONMissingPath("result.recordSelection")
			request := call("projects.toolbarActions.archive", "action", nil, nil)
			arguments := map[string]any{"component": "projects", "tab": "team", "selection": token, "filters": applied}
			request["table"] = arguments
			client.PostJSON(path, request).AssertConflict()
			arguments["tab"], applied["status"] = "mine", test.status
			client.PostJSON(path+"?tab=team", request).AssertOK().AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
				{Key: "1", Status: "completed"}, {Key: "2", Status: "rejected"}, {Key: "3", Status: "rejected"},
			})
			client.AssertDatabaseHas("projects", db.Values{"id": 1, "status": "archived"}).
				AssertDatabaseHas("projects", db.Values{"id": 2, "status": "open"}).
				AssertDatabaseHas("projects", db.Values{"id": 3, "status": "open"})
		})
	}
}

func TestTableSelectionBindsCursorMatchesToTheTenantEvenForSharedResources(t *testing.T) {
	mark := actions.NewAction("mark").RecordHandler(func(ctx context.Context, record *tenantProject) (int64, error) {
		return record.ID, model.Update(ctx, record, db.Values{"name": record.Name + "x"})
	})
	table := tables.NewTable().Columns(tables.NewTextColumn("sponsor_id")).Paginated(1).PaginationMode(filament.PaginationModeCursor).
		ToolbarActions(actions.NewBulkAction(mark))
	projects := filament.NewResource[tenantProject]().Slug("projects").Actions(mark).Table(table)
	shared := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).Actions(mark).Table(table)
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects, shared).
		Pages(filament.NewPage("projects").Content(filament.NewSchema(projects.GetTable(), shared.GetTable())))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	methods := map[string]string{}
	for _, visit := range cases.Visits {
		if visit.Status == 200 {
			methods[visit.Path] = client.Get(visit.Path).AssertOK().Prop[string]("page.methodsUrl")
		}
	}
	for _, test := range cases.Visits {
		if test.Status != 200 {
			continue
		}
		for component, count := range map[string]int{"projects": len(test.Projects), "catalogue": test.Catalogue} {
			result := client.PostJSON(methods[test.Path], call(component, "getRecords", map[string]any{"selectAll": true}, nil)).AssertOK().
				AssertJSONMissingPath("result.total").AssertJSONPath("result.recordSelection.count", count).JSON[selectionResponse]().Result
			request := call(component+".toolbarActions.mark", "action", nil, nil)
			request["table"] = map[string]any{"component": component, "selection": result.RecordSelection.Token}
			for path, url := range methods {
				if test.Path != path {
					client.PostJSON(url, request).AssertConflict()
				}
			}
			client.PostJSON(methods[test.Path], request).AssertOK().AssertJSONCount("result.bulkResults", count).AssertJSONPath("result.deselectRecordsAfterCompletion", true)
		}
	}
	client.AssertDatabaseCount("tenant_projects", 3)
	for _, row := range cases.Projects {
		client.AssertDatabaseHas("tenant_projects", db.Values{"id": row["id"], "name": "xxx"})
	}
}

func TestTableSelectionRechecksPermissionsEligibilityAndReadIdentifiersAfterModalValidation(t *testing.T) {
	var denied int64
	rename := actions.NewAction("rename").RequiresReadIdentifier(true).Handler(renameProject)
	bulk := actions.NewBulkAction(rename).
		Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
		Modal(func(modal *schemas.Modal) { modal.Heading("Rename projects") }).DeselectRecordsAfterCompletion(false)
	table := tables.NewTable().Columns(tables.NewTextColumn("active")).ToolbarActions(bulk).
		CheckIfRecordIsSelectableUsing(func(_ *filament.Context, record filament.Record) (bool, error) {
			return record.Attributes["active"] == true, nil
		})
	projects := filament.NewResource[project]().Actions(rename).Table(table).
		AuthorizeRecordUsing(func(_ context.Context, record *project) error { return auth.Allow(record.ID != denied) }).
		ReadIdentifierUsing(func(_ context.Context, record *project) (int64, error) { return record.Budget, nil })
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).ActingAs(&projectUser{ID: 1, Editor: true})
	for id := int64(1); id <= 4; id++ {
		if err := model.Create(client.Context(), &project{ID: id, Active: true}); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.schema.0.surfaces.modal.props.heading", "Rename projects")
	result := client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"selectAll": true}, nil)).AssertOK().JSON[selectionResponse]().Result
	state := map[string]any{"name": ""}
	request := call("projects.toolbarActions.rename", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, state),
	}, nil)
	request["table"] = map[string]any{"component": "projects", "selection": result.RecordSelection.Token}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONStructure(map[string]any{"result": map[string]any{"errors": []any{"name"}}})
	state["name"] = "Edited"
	denied = 1
	for id, values := range map[int]db.Values{2: {"active": false}, 3: {"budget": 42}} {
		if _, err := db.Table("projects").WhereEq("id", id).Update(client.Context(), values); err != nil {
			t.Fatal(err)
		}
	}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.result.deselectRecordsAfterCompletion", false).
		AssertJSONPath("result.result.bulkResults", []filament.BulkActionResult{
			{Key: "1", Status: "rejected"}, {Key: "2", Status: "rejected"}, {Key: "3", Status: "rejected"}, {Key: "4", Status: "completed"},
		})
	client.AssertDatabaseHas("projects", db.Values{"id": 4, "name": "Edited"})
}

func TestTableSelectionReplacesAllMatchesInsideAModalAndKeepsResultsWhenClearingFails(t *testing.T) {
	failure := errors.New("could not resolve deselection")
	archive := actions.NewAction("archive").Label("Archive this record").Before(func(*filament.Context) error {
		return errors.New("a single record hook must not run on the toolbar")
	}).RecordHandler(func(ctx context.Context, record *project) (int64, error) {
		return record.ID, model.Update(ctx, record, db.Values{"status": "archived"})
	})
	bulk := actions.NewBulkAction(archive).RequiresConfirmation(true).DeselectRecordsAfterCompletion(func(*filament.Context) (bool, error) {
		return false, failure
	})
	table := tables.NewTable().Columns(tables.NewTextColumn("status")).ToolbarActions(bulk).
		DeselectAllRecordsWhenFiltered(func(*filament.Context) (bool, error) { return false, nil })
	projects := filament.NewResource[project]().Table(table).Actions(archive).
		List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("status")}))
	open := actions.NewAction("open").Modal(schemas.NewModal().Schema(filament.NewSchema(projects.GetTable())))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(open)))).ActingAs(&projectUser{ID: 1})
	for id, status := range []string{"open", "closed"} {
		if err := model.Create(client.Context(), &project{ID: int64(id + 1), Status: status}); err != nil {
			t.Fatal(err)
		}
	}
	client.PostJSON(methodsURL, call("open", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.1.schema.0.surfaces.modal.props.heading", "Archive")
	arguments := map[string]any{"selectAll": true}
	read := call("open", "readSurface", map[string]any{
		"surface": "modal", "key": "modal", "request": call("projects", "getRecords", arguments, map[string]any{}),
	}, nil)
	for _, status := range []string{"open", "closed"} {
		arguments["filters"] = map[string]any{"status": status}
		result := client.PostJSON(methodsURL, read).AssertOK().JSON[struct {
			Result selectionResponse `json:"result"`
		}]().Result
		arguments["selection"] = result.Result.RecordSelection.Token
	}
	delete(arguments, "selectAll")
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.result.recordSelection.all", true)
	request := call("projects.toolbarActions.archive", "action", map[string]any{}, map[string]any{})
	arguments["component"] = "projects"
	request["table"] = arguments
	submit := call("open", "surface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)
	submit["table"] = map[string]any{"component": "different"}
	client.PostJSON(methodsURL, submit).AssertOK().AssertReported(failure).AssertJSONPath("result.result.deselectRecordsAfterCompletion", true).
		AssertJSONPath("result.result.bulkResults", []filament.BulkActionResult{{Key: "2", Status: "completed"}})
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "status": "open"}).AssertDatabaseHas("projects", db.Values{"id": 2, "status": "archived"})
}

func TestTableSelectionRechecksTheQueryAndEligibilityBeforeOneInlineCallback(t *testing.T) {
	limit, locked, calls := int64(6), int64(1), 0
	type input struct {
		Name string `json:"name"`
	}
	bulk := actions.NewBulkAction("rename").Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
		Action(func(ctx *filament.Context, records []project, data input) error {
			calls++
			if len(records) != 1 || records[0].ID != 5 || data.Name != "Edited" {
				t.Fatalf("got %v and %v, want only record 5 and the validated name", records, data)
			}

			return model.Update(ctx, &records[0], db.Values{"name": data.Name})
		})
	table := tables.NewTable().Query[project](func(*filament.Context) (*model.Builder[project], error) {
		return model.Query[project]().WhereLe("id", limit), nil
	}).Columns(tables.NewTextColumn("status").Searchable(true)).Paginated(2).
		CheckIfRecordIsSelectableUsing(func(_ *filament.Context, record filament.Record) (bool, error) { return record.Key != locked, nil }).
		ToolbarActions(actions.NewActionGroup("tools").Actions([]filament.Component{bulk}))
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(table)))).ActingAs(&projectUser{ID: 1})
	for id := int64(1); id <= 7; id++ {
		if err := model.Create(client.Context(), &project{ID: id, Status: "open"}); err != nil {
			t.Fatal(err)
		}
	}
	selection := client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"selectAll": true, "search": "open"}, nil)).AssertOK().
		AssertJSONPath("result.recordSelection.count", 5).JSON[selectionResponse]().Result.RecordSelection
	selection = client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"selection": selection.Token, "deselect": []string{"3"}, "page": 2, "search": "open"}, nil)).AssertOK().
		AssertJSONPath("result.recordSelection.excluded", 1).JSON[selectionResponse]().Result.RecordSelection
	limit, locked = 5, 2
	if _, err := db.Table("projects").WhereEq("id", 4).Update(client.Context(), db.Values{"status": "closed"}); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"name": "Edited"}
	request := call("table.toolbarActions.tools.rename", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, state),
	}, nil)
	request["table"] = map[string]any{"component": "table", "selection": selection.Token, "search": "closed"}
	client.PostJSON(methodsURL, request).AssertConflict()
	request["table"] = map[string]any{"component": "table", "selection": selection.Token, "search": "open"}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.result.bulkResults", []filament.BulkActionResult{
		{Key: "2", Status: "rejected"}, {Key: "4", Status: "rejected"}, {Key: "5", Status: "completed"}, {Key: "6", Status: "rejected"},
	})
	client.AssertDatabaseHas("projects", db.Values{"id": 5, "name": "Edited"})
	if calls != 1 {
		t.Fatalf("got %d calls, want 1", calls)
	}
}

func TestTableSelectionRechecksResourcePermissionsAndReadIdentifiersForInlineActions(t *testing.T) {
	denied := int64(1)
	var seen []int64
	bulk := actions.NewBulkAction("review").Action(func(_ *filament.Context, records []project, _ struct{}) error {
		for _, record := range records {
			seen = append(seen, record.ID)
		}

		return nil
	})
	projects := filament.NewResource[project]().Table(tables.NewTable().Columns(tables.NewTextColumn("name")).ToolbarActions(bulk)).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereLe("id", 4)
		}).
		AuthorizeRecordUsing(func(_ context.Context, record *project) error { return auth.Allow(record.ID != denied) }).
		ReadIdentifierUsing(func(_ context.Context, record *project) (int64, error) { return record.Budget, nil })
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).ActingAs(&projectUser{ID: 1})
	for id := int64(1); id <= 5; id++ {
		if err := model.Create(client.Context(), &project{ID: id}); err != nil {
			t.Fatal(err)
		}
	}
	selection := client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"selectAll": true}, nil)).AssertOK().
		AssertJSONPath("result.recordSelection.count", 3).JSON[selectionResponse]().Result.RecordSelection
	denied = 2
	if _, err := db.Table("projects").WhereEq("id", 3).Update(client.Context(), db.Values{"budget": 42}); err != nil {
		t.Fatal(err)
	}
	request := call("projects.toolbarActions.review", "action", nil, nil)
	request["table"] = map[string]any{"component": "projects", "selection": selection.Token}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
		{Key: "2", Status: "rejected"}, {Key: "3", Status: "rejected"}, {Key: "4", Status: "completed"},
	})
	if !slices.Equal(seen, []int64{4}) {
		t.Fatalf("got %v, want [4]", seen)
	}
}

func TestTableSelectionKeepsQueryTabsAndRelatedColumnsWithinTheTenant(t *testing.T) {
	var seen []int64
	bulk := actions.NewBulkAction("review").Action(func(_ *filament.Context, records []tenantProject, _ struct{}) error {
		for _, record := range records {
			seen = append(seen, record.ID)
		}

		return nil
	})
	table := tables.NewTable().Query[tenantProject](model.Query[tenantProject]()).
		Relationships(filament.NewRelationship[organization]("organization")).
		Columns(tables.NewTextColumn("organization.slug").Searchable(true)).Paginated(1).
		List(filament.NewRecordList().DefaultGroup("organization.slug")).
		ListTabs("all", filament.NewListTab("all").Badge(), filament.NewListTab("early").Badge().
			ModifyQueryUsing(func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
				return query.WhereEq("id", 11).OrWhereEq("id", 12)
			})).ToolbarActions(bulk)
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").ScopeModelToTenant[tenantProject]().
		Pages(filament.NewPage("projects").Content(filament.NewSchema(table)))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	north := client.Get("/app/north/projects").AssertOK().AssertProp("page.schema.0.props.perPage", 1).Prop[string]("page.methodsUrl")
	south := client.Get("/app/south/projects").AssertOK().Prop[string]("page.methodsUrl")
	badges := call("table", "getTabBadges", nil, nil)
	client.PostJSON(north, badges).AssertOK().AssertJSONPath("result", map[string]string{"all": "2", "early": "1"})
	client.PostJSON(south, badges).AssertOK().AssertJSONPath("result", map[string]string{"all": "1", "early": "1"})
	selection := client.PostJSON(north, call("table", "getRecords", map[string]any{"tab": "early", "selectAll": true, "search": "north"}, nil)).AssertOK().
		AssertJSONPath("result.records.0.group.key", "north").AssertJSONPath("result.recordSelection.count", 1).JSON[selectionResponse]().Result.RecordSelection
	request := call("table.toolbarActions.review", "action", map[string]any{"records": []string{"12"}}, nil)
	request["table"] = map[string]any{"component": "table", "selection": selection.Token, "tab": "all", "search": "north"}
	client.PostJSON(north, request).AssertConflict()
	request["table"] = map[string]any{"component": "table", "selection": selection.Token, "tab": "early", "search": "north"}
	client.PostJSON(south, request).AssertConflict()
	client.PostJSON(north, request).AssertOK()
	if !slices.Equal(seen, []int64{11}) {
		t.Fatalf("got %v, want [11]", seen)
	}
}

func TestTableSelectionCannotReplaceTheRegisteredBulkHandler(t *testing.T) {
	bulk := actions.NewBulkAction(actions.NewAction("rename").Handler(renameProject))
	defer func() {
		if recover() == nil {
			t.Fatal("a bulk action accepted a replacement handler")
		}
	}()
	bulk.Action(func(*filament.Context, []project, struct{}) error { return nil })
}

func TestTableSelectionRejectsNullChangesAndMalformedTokens(t *testing.T) {
	rename := actions.NewAction("rename").Handler(renameProject)
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).ToolbarActions(actions.NewBulkAction(rename))
	projects := filament.NewResource[project]().Table(table).Actions(rename)
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).ActingAs(&projectUser{ID: 1})
	for _, change := range []string{"select", "deselect", "selectAll"} {
		client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{change: nil}, nil)).
			AssertUnprocessable().AssertInvalidMessage("arguments.selection", "Choose records by key.")
	}
	arguments := map[string]any{"selection": "012345678901234567890123456789012345678!"}
	client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil)).AssertOK().AssertJSONMissingPath("result.recordSelection").
		AssertJSONCount("result.emptyState", 1).AssertJSONPath("result.emptyState.0.props.slot", "emptyState")
	arguments["selectAll"] = true
	client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil)).AssertUnprocessable().AssertInvalidMessage("arguments.selection", "Select the records again.")
}

func TestTableSelectionKeepsImmutablePageSnapshotsAndRefusesChangedOrExpiredScope(t *testing.T) {
	archive := actions.NewAction("archive").RecordHandler(func(_ context.Context, record *project) (int64, error) {
		return record.ID, nil
	})
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).Paginated(2, 3).PaginationMode(filament.PaginationModeCursor).
		ToolbarActions(actions.NewBulkAction(archive)).SelectCurrentPageOnly(func(*filament.Context) (bool, error) { return true, nil }).
		MaxSelectableRecords(1).WithoutMaxSelectableRecords().
		CheckIfRecordIsSelectableUsing(func(*filament.Context, filament.Record) (bool, error) { return false, nil }).WithoutCheckIfRecordIsSelectableUsing()
	projects := filament.NewResource[project]().Table(table).Actions(archive)
	panel := filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable(), projects.GetTable().Key("other"))))
	client := newClient(t, panel)
	actor := client.ActingAs(&projectUser{ID: 1})
	for id := int64(1); id <= 3; id++ {
		if err := model.Create(actor.Context(), &project{ID: id}); err != nil {
			t.Fatal(err)
		}
	}
	first := actor.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"select": []string{"1"}}, nil)).AssertOK().
		AssertJSONPath("result.selectsCurrentPageOnly", true).AssertJSONMissingPath("result.maxSelectableRecords").JSON[selectionResponse]().Result
	token := first.RecordSelection.Token
	actor.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"selection": token, "select": []string{"2"}}, nil)).
		AssertOK().AssertJSONPath("result.recordSelection.count", 2)
	request := call("projects.toolbarActions.archive", "action", nil, nil)
	for _, change := range []map[string]any{{"cursor": first.NextCursor}, {"perPage": 3}} {
		change["selection"] = token
		actor.PostJSON(methodsURL, call("projects", "getRecords", change, nil)).AssertOK().AssertJSONMissingPath("result.recordSelection")
		change["component"] = "projects"
		request["table"] = change
		actor.PostJSON(methodsURL, request).AssertConflict()
	}
	request["table"] = map[string]any{"component": "other", "selection": token}
	actor.PostJSON(methodsURL, request).AssertNotFound()
	request["component"] = "other.toolbarActions.archive"
	actor.PostJSON(methodsURL, request).AssertConflict()
	request["component"] = "projects.toolbarActions.archive"
	request["table"] = map[string]any{"component": "projects", "selection": token}
	// An unrelated URL parameter is not a tab on this table.
	actor.PostJSON(methodsURL+"?tab=other", call("projects", "getRecords", map[string]any{"selection": token}, nil)).
		AssertOK().AssertJSONPath("result.recordSelection.token", token)
	client.ActingAs(&projectUser{ID: 2}).PostJSON(methodsURL, request).AssertConflict()
	actor.Travel(59*time.Minute).PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.bulkResults", []filament.BulkActionResult{{Key: "1", Status: "completed"}})
	actor.Travel(2*time.Minute).PostJSON(methodsURL, request).AssertConflict()
	actor.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"selection": token, "select": []string{"2"}}, nil)).AssertUnprocessable().AssertInvalid("arguments.selection")
}
