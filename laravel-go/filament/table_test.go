package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/model"
	"go.laravel.com/schema"
)

func TestTableRemembersAppliedColumnsForTheCurrentUserAndTableAndRechecksTheirSettings(t *testing.T) {
	table := func(key string) *tables.Table {
		return tables.NewTable().Key(key).Columns(
			tables.NewTextColumn("name").ToggledHiddenByDefault(true),
			tables.NewTextColumn("status").Toggleable(func(ctx *filament.Context) (bool, error) {
				return ctx.Request().Header.Get("X-Fixed") == "", nil
			}),
			tables.NewTextColumn("team").Toggleable(true).ToggledHiddenByDefault(true).Toggleable(true),
		).ColumnManager(false).AutoColumnManager().
			ReorderableColumns(func(*filament.Context) (bool, error) { return key == "first", nil }).
			DeferColumnManager(false).
			PersistColumnsInSession(func(ctx *filament.Context) (bool, error) {
				return ctx.Request().Header.Get("X-Temporary") == "", nil
			}).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: 1, Attributes: map[string]any{"name": "Oak", "status": "Open", "team": "Design"}}}, nil
			})
	}
	client := newClient(t, filament.NewPanel("admin").Pages(
		filament.NewPage("edit").Content(filament.NewSchema(table("first"), table("second"))),
		filament.NewPage("other").Content(filament.NewSchema(table("first"))),
	))
	first := client.ActingAs(&panelUser{ID: 1})
	state := map[string]any{"reordered": true, "columns": []map[string]any{{"name": "team", "visible": true}, {"name": "status", "visible": false}}}
	read := func(arguments map[string]any) map[string]any { return call("first", "getRecords", arguments, nil) }
	first.PostJSON(editPage, read(map[string]any{"columnManager": state})).AssertOK().
		AssertJSONPath("result.columnManager.deferred", false).AssertJSONPath("result.columnManager.persists", true).
		AssertJSONCount("result.columns", 2).AssertJSONPath("result.columns.0.name", "team")
	first.Get(editPage+"?project=1").AssertOK().AssertPropCount("page.schema.0.props.columns", 2).
		AssertProp("page.schema.0.props.columns.0.name", "team").AssertPropCount("page.schema.1.props.columns", 3)
	first.WithHeader("X-Fixed", "1").Get(editPage).AssertOK().AssertProp("page.schema.0.props.columns.1.name", "status")
	first.Get("/admin/other").AssertOK().AssertPropCount("page.schema.0.props.columns", 3)
	client.ActingAs(&panelUser{ID: 2}).Get(editPage).AssertOK().AssertPropCount("page.schema.0.props.columns", 3)

	temporary := first.WithHeader("X-Temporary", "1")
	temporary.Get(editPage).AssertOK().AssertPropCount("page.schema.0.props.columns", 3).AssertProp("page.schema.0.props.columnManager.persists", false)
	temporary.PostJSON(editPage, read(map[string]any{"columnState": state})).AssertOK().AssertJSONCount("result.columns", 2)
	temporary.PostJSON(editPage, read(map[string]any{"columnState": state, "columnManager": nil})).AssertOK().AssertJSONCount("result.columns", 3)
	first.PostJSON(editPage, read(map[string]any{"columnManager": map[string]any{"columns": []any{}}})).AssertUnprocessable().AssertInvalid("arguments.columnManager")
	first.PostJSON(editPage, read(map[string]any{"columnState": false})).AssertOK().AssertJSONCount("result.columns", 2)
	first.PostJSON(editPage, read(map[string]any{"columnManager": nil})).AssertOK()
	first.Get(editPage).AssertOK().AssertPropCount("page.schema.0.props.columns", 3).AssertProp("page.schema.0.props.columns.0.name", "name")
}

func TestTableRemembersFixedColumnPositionsWithoutOverridingNewVisibilityDefaults(t *testing.T) {
	table := tables.NewTable().ReorderableColumns(true).Columns(
		tables.NewTextColumn("name"),
		tables.NewTextColumn("status").Toggleable(func(ctx *filament.Context) (bool, error) {
			return ctx.Request().Header.Get("X-Fixed") == "", nil
		}).ToggledHiddenByDefault(true),
	).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil })
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(table)))).ActingAs(&panelUser{ID: 1})
	state := map[string]any{"reordered": true, "columns": []map[string]any{{"name": "status", "visible": nil}, {"name": "name", "visible": nil}}}
	apply := call("table", "getRecords", map[string]any{"columnManager": state}, nil)
	client.WithHeader("X-Fixed", "1").PostJSON(editPage, apply).AssertOK().AssertJSONPath("result.columns.0.name", "status")
	client.Get(editPage).AssertOK().AssertPropCount("page.schema.0.props.columns", 1).
		AssertProp("page.schema.0.props.columnManager.columns.0.name", "status").AssertProp("page.schema.0.props.columnManager.columns.0.visible", false)
	client.PostJSON(editPage, apply).AssertOK().AssertJSONCount("result.columns", 1).
		AssertJSONPath("result.columnManager.columns.0.name", "status").AssertJSONPath("result.columnManager.columns.0.visible", false)
}

func TestTableRemembersAppliedColumnsByTenantEvenWhenASlugIsReused(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status").Toggleable(true)).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil })
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Pages(filament.NewPage("projects").Content(filament.NewSchema(table)))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	const path = "/app/north/projects"
	methods := client.Get(path).AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(methods, call("table", "getRecords", map[string]any{"columnManager": map[string]any{
		"reordered": false, "columns": []map[string]any{{"name": "status", "visible": false}},
	}}, nil)).AssertOK()
	client.Get(path).AssertOK().AssertPropCount("page.schema.0.props.columns", 1)
	for index, slug := range []string{"other", "north"} {
		if _, err := db.Table("organizations").WhereEq("id", index+1).Update(client.Context(), db.Values{"slug": slug}); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(path).AssertOK().AssertPropCount("page.schema.0.props.columns", 2)
}

func TestTableQueriesFilterSortAndPageEligibleModelsWithoutChangingTheBuilder(t *testing.T) {
	type tableCase struct {
		Mode           filament.PaginationMode
		HasMore        bool
		PreviousCursor any
		NextCursor     any
		Arguments      map[string]any
		Keys           []string
		Total          int
		Status         int
		ErrorField     string
		Indicators     []string
	}
	var cases, searches []tableCase
	var fixture struct{ Projects []db.Values }
	for path, target := range map[string]any{"query-table.json": &cases, "list-search.json": &searches, "reads.json": &fixture} {
		data, err := os.ReadFile("../../conformance/" + path)
		if err != nil {
			t.Fatal(err)
		}
		if err := json.Unmarshal(data, target); err != nil {
			t.Fatal(err)
		}
	}

	query := model.Query[project]().WhereEq("organization_id", 7).OrderBy("budget")
	for _, source := range []string{"fixed", "contextual"} {
		t.Run(source, func(t *testing.T) {
			table := tables.NewTable().
				List(filament.NewRecordList().Groups([]string{"status", "active"})).
				Columns(
					tables.NewTextColumn("name").Sortable(true).Searchable(true).SearchableIsIndividual(true),
					tables.NewTextColumn("status").Sortable([]string{"status", "budget"}).Searchable(true),
					tables.NewTextColumn("organization_id"),
				).
				Searchable([]string{"budget"}).
				SortQuery("status_then_name", func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
					return query.OrderByDirection("status", direction).OrderByDirection("name", direction)
				}).
				Filters([]filament.ListFilter{
					filters.NewTextFilter("status"),
					filters.NewFilter("activeOnly").Label("Active only").Toggle().BaseQuery[project](func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
						return query.WhereEq("active", true)
					}),
					filters.NewFilter("cost").Form([]filament.Component{forms.NewTextInput("from").Integer(), forms.NewTextInput("until").Integer()}).
						Query[project](func(_ context.Context, query *model.Builder[project], data map[string]any) *model.Builder[project] {
						if data["from"] != nil {
							query = query.Where("budget", ">=", data["from"])
						}
						if data["until"] != nil {
							query = query.Where("budget", "<=", data["until"])
						}

						return query
					}).IndicateUsing(func(_ context.Context, data map[string]any) ([]*filters.Indicator, error) {
						var indicators []*filters.Indicator
						if data["from"] != nil {
							indicators = append(indicators, filters.NewIndicator(fmt.Sprint("From ", data["from"])).RemoveField("from"))
						}
						if data["until"] != nil {
							indicators = append(indicators, filters.NewIndicator(fmt.Sprint("Until ", data["until"])).Removable(false))
						}

						return indicators, nil
					}),
					filters.NewQueryBuilder().MaxRules(3).MaxNestingDepth(2).Constraints(
						filters.NewTextConstraint("name").Nullable(true),
						filters.NewTextConstraint("status"),
					),
				}).
				DefaultSort("name").Paginated(2, 5).
				RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
					return fmt.Sprintf("/projects/%d", record.Key), nil
				})
			if source == "fixed" {
				table.Query[project](func(*filament.Context) (*model.Builder[project], error) {
					return nil, errors.New("replaced query called")
				}).Query[project](query)
			} else {
				table.Query[project](model.Query[project]()).Query[project](func(*filament.Context) (*model.Builder[project], error) {
					return query, nil
				})
			}
			client := newPage(t, table)
			if err := db.Table("projects").Insert(client.Context(), fixture.Projects...); err != nil {
				t.Fatal(err)
			}

			for _, test := range slices.Concat(cases, searches) {
				table.PaginationMode(test.Mode)
				response := client.PostJSON(methodsURL, call("table", "getRecords", test.Arguments, nil))
				if test.ErrorField != "" && test.Status == 0 {
					test.Status = 422
				}
				if test.Status != 0 {
					response.AssertStatus(test.Status)
					if test.ErrorField != "" {
						response.AssertInvalid(test.ErrorField)
					}

					continue
				}
				response.AssertOK().AssertJSONCount("result.columns", 2).
					AssertJSONCount("result.records", len(test.Keys))
				if test.Mode == filament.PaginationModeCursor {
					response.AssertJSONMissingPath("result.sorts").AssertJSONPath("result.columns.1.sortable", false)
				} else {
					response.AssertJSONPath("result.sorts", []map[string]string{{"name": "status_then_name", "label": "Status then name"}})
				}
				switch test.Mode {
				case filament.PaginationModeSimple:
					response.AssertJSONMissingPath("result.total").AssertJSONPath("result.hasMore", test.HasMore)
				case filament.PaginationModeCursor:
					response.AssertJSONMissingPath("result.total").AssertJSONMissingPath("result.page").AssertJSONMissingPath("result.hasMore").
						AssertJSONPath("result.previousCursor", test.PreviousCursor).AssertJSONPath("result.nextCursor", test.NextCursor)
				default:
					response.AssertJSONPath("result.total", test.Total).AssertJSONMissingPath("result.hasMore")
				}
				for index, key := range test.Keys {
					response.AssertJSONPath(fmt.Sprintf("result.records.%d.key", index), key)
				}
				if test.Indicators != nil {
					response.AssertJSONCount("result.filterIndicators", len(test.Indicators))
					if test.Arguments["filters"].(map[string]any)["cost"] != nil {
						response.AssertJSONPath("result.filterIndicators.1.removeField", "from").AssertJSONPath("result.filterIndicators.2.removable", false)
					}
					for index, label := range test.Indicators {
						response.AssertJSONPath(fmt.Sprintf("result.filterIndicators.%d.label", index), label)
					}
				}
			}
			keys, err := query.Pluck[int64](client.Context(), "id")
			if err != nil || !slices.Equal(keys, []int64{6, 4, 5, 3, 1, 8}) {
				t.Fatalf("got %v, %v, want the original query in budget order", keys, err)
			}

			open := call("table", "openRecord", map[string]any{"key": "6"}, nil)
			client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result", "/projects/6")
			if _, err := db.Table("projects").WhereEq("id", 6).Update(client.Context(), db.Values{"organization_id": 9}); err != nil {
				t.Fatal(err)
			}
			client.PostJSON(methodsURL, open).AssertNotFound()
		})
	}
}

func TestTableRecordsReceiveTheEffectiveNamedOrderWithoutRunningModelQueries(t *testing.T) {
	byName := func(context.Context, *model.Builder[project], db.Direction) *model.Builder[project] {
		panic("a records provider must handle the sort itself")
	}
	allowed := false
	table := tables.NewTable().Columns(
		tables.NewTextColumn("name").SortableQuery(byName),
		tables.NewTextColumn("status").SortableQuery(byName).Sortable(false),
		tables.NewTextColumn("summary").State("Normal").Sortable(func(context.Context) (bool, error) { return allowed, nil }),
	).Sort("urgentFirst").Sort("status").Sort("summary").DefaultSort("urgentFirst").DefaultSortDirection(db.Desc).
		Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: 1, Attributes: map[string]any{"name": options.Sort + ":" + options.Direction}}}, nil
		})
	client := newPage(t, table)
	for _, test := range []struct {
		arguments map[string]any
		order     string
	}{
		{nil, "urgentFirst:desc"},
		{map[string]any{"sort": "urgentFirst"}, "urgentFirst:asc"},
		{map[string]any{"sort": "name", "direction": "desc"}, "name:desc"},
	} {
		client.PostJSON(methodsURL, call("table", "getRecords", test.arguments, nil)).AssertOK().
			AssertJSONPath("result.sorts", []map[string]string{{"name": "urgentFirst", "label": "Urgent first"}}).
			AssertJSONPath("result.columns.1.sortable", false).AssertJSONPath("result.columns.2.sortable", false).
			AssertJSONPath("result.records.0.cells.0.props.state", test.order)
	}
	for _, name := range []string{"status", "summary"} {
		client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"sort": name}, nil)).AssertStatus(422)
	}
	allowed = true
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"sort": "summary"}, nil)).AssertOK().
		AssertJSONPath("result.columns.2.sortable", true).AssertJSONPath("result.records.0.cells.0.props.state", "summary:asc")
	table.WithoutDefaultSort()
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().AssertJSONPath("result.records.0.cells.0.props.state", ":asc")
}

func TestTableQueriesKeepTheSourceConnectionAndFilterEveryBranchBeforePagination(t *testing.T) {
	archive, err := db.Open(db.Config{URL: "sqlite::memory:"}, sqlite.Driver)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = archive.Close() })
	ctx := archive.Context(t.Context())
	if err := resourceMigration.Run(ctx); err != nil {
		t.Fatal(err)
	}
	for _, row := range []project{
		{ID: 1, Name: "Closed", Status: "closed", OrganizationID: 7},
		{ID: 2, Name: "Oak", Status: "open", OrganizationID: 7},
		{ID: 3, Name: "Ash", Status: "open", OrganizationID: 9},
		{ID: 4, Name: "Other", Status: "open", OrganizationID: 10},
	} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	query := model.Query[project]().On(archive).Join("projects as peers", "peers.status", "=", "status").
		WhereEq("organization_id", 7).OrWhereEq("organization_id", 9).OrderBy("id")
	table := tables.NewTable().Query[project](query).
		Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status")).
		Filters([]filament.ListFilter{filters.NewTextFilter("status"), filters.NewQueryBuilder()}).DefaultSort("name").Paginated(1)
	client := newPage(t, table)
	if err := model.Create(client.Context(), &project{ID: 3, Name: "Current", Status: "open", OrganizationID: 7}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]string{"status": "open"}}, nil)).
		AssertOK().AssertJSONPath("result.total", 2).AssertJSONCount("result.records", 1).
		AssertJSONPath("result.records.0.cells.0.props.state", "Ash")
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{
		"queryBuilder": map[string]any{"boolean": "or", "rules": []any{
			map[string]any{"constraint": "name", "operator": "contains", "settings": map[string]any{"text": "Oa"}},
			map[string]any{"constraint": "status", "operator": "isFilled.inverse"},
		}},
	}}, nil)).AssertOK().AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.cells.0.props.state", "Oak")

	client = newPage(t, table.PaginationMode(filament.PaginationModeCursor))
	arguments := map[string]any{"filters": map[string]string{"status": "open"}}
	first := client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().
		AssertJSONPath("result.records.0.cells.0.props.state", "Ash").JSON[map[string]any]()
	arguments["cursor"] = first["result"].(map[string]any)["nextCursor"]
	client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().
		AssertJSONPath("result.records.0.cells.0.props.state", "Oak").AssertJSONPath("result.nextCursor", nil)
}

func TestTableQueriesCanPageModelsWithPostgreSQLJSONColumns(t *testing.T) {
	type report struct {
		ID       int64
		Name     string
		Metadata string
	}
	client := newPage(t, tables.NewTable().Query[report](model.Query[report]()).
		Columns(tables.NewTextColumn("name")).DefaultSort("name").Paginated(1))
	ctx := client.Context()
	if err := schema.Create(ctx, "reports", func(columns *schema.Blueprint) {
		columns.Temporary()
		columns.ID()
		columns.String("name")
		// PostgreSQL has no equality operator for JSON, unlike JSONB.
		columns.JSON("metadata")
	}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("reports").Insert(ctx,
		db.Values{"name": "Oak", "metadata": `{"active":true}`},
		db.Values{"name": "Ash", "metadata": `{"active":false}`},
	); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.total", 2).
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "Ash")
}

func TestTableQueriesPaginateByDefaultAndResolveOnceForEachCaller(t *testing.T) {
	calls := 0
	client := newPage(t, tables.NewTable().Query[project](func(ctx *filament.Context) (*model.Builder[project], error) {
		calls++

		return model.Query[project]().WhereEq("organization_id", auth.User[projectAccess](ctx).Tenant), nil
	}).Columns(tables.NewTextColumn("name")).RecordURL("/projects"))
	if err := model.Create(client.Context(), &project{ID: 1, OrganizationID: 7}); err != nil {
		t.Fatal(err)
	}
	client.ActingAs(&projectAccess{Tenant: 7}).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.paginationPageOptions", []int{5, 10, 25, 50}).
		AssertProp("page.schema.0.props.perPage", 10).AssertProp("page.schema.0.props.total", 1)
	client.ActingAs(&projectAccess{Tenant: 9}).PostJSON(methodsURL, call("table", "openRecord", map[string]any{"key": "1"}, nil)).AssertNotFound()
	if calls != 2 {
		t.Fatalf("got %d query calls, want 2", calls)
	}
}

func TestTableQueriesRequireColumnsAndExcludeOtherSourcesUntilRemoved(t *testing.T) {
	query := func() *tables.Table {
		return tables.NewTable().Query[project](model.Query[project]()).Columns(tables.NewTextColumn("name"))
	}
	rows := func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }
	for _, table := range []*tables.Table{
		query().Records(rows), query().Columns(), query().WithoutQuery(),
	} {
		if err := table.Validate(); err == nil {
			t.Error("accepted an invalid table source")
		}
	}
	if err := query().WithoutQuery().Records(rows).Validate(); err != nil {
		t.Fatal(err)
	}
	if err := query().Records(rows).WithoutRecords().Validate(); err != nil {
		t.Fatal(err)
	}
	defer func() {
		if recover() == nil {
			t.Error("accepted a query on a resource's table definition")
		}
	}()
	filament.NewResource[project]().Table(query())
}

func TestTablesReopenPointerBackedModelKeysUnlessTheMountDisablesNavigation(t *testing.T) {
	row := project{ID: 7, Name: "Elm"}
	type project struct {
		ID   *int64
		Name string
	}
	projects := filament.NewResource[project]().Table(tables.NewTable().Columns(tables.NewTextColumn("name")).RecordURL("/projects"))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{
		projects.GetTable(),
		projects.GetTable().Key("disabled").RecordURL("/other").WithoutRecordURL(),
		tables.NewTable().Query[project](model.Query[project]()).Columns(tables.NewTextColumn("name")).WithoutRecordURL().RecordURL("/projects"),
	})))
	if err := model.Create(client.Context(), &row); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.key", "7").
		AssertProp("page.schema.1.props.hasRecordUrl", false).AssertProp("page.schema.2.props.records.0.key", "7")
	for _, component := range []string{"projects", "table"} {
		client.PostJSON(methodsURL, call(component, "openRecord", map[string]any{"key": "7"}, nil)).AssertOK().AssertJSONPath("result", "/projects")
		client.PostJSON(methodsURL, call(component, "openRecord", map[string]any{"key": "07"}, nil)).AssertNotFound()
	}
	client.PostJSON(methodsURL, call("disabled", "openRecord", map[string]any{"key": "7"}, nil)).AssertNotFound()
}

func TestTableCustomRecordsStillRequireScalarKeys(t *testing.T) {
	client := newPage(t, tables.NewTable().Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: new("007")}}, nil
		}))
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{}, nil)).AssertInternalServerError()
}

func TestTableBindingsSupplyResourceDefaultsWithoutRenderingDirectReads(t *testing.T) {
	ctx := newClient(t).Context()
	for _, row := range []project{{ID: 1, Name: "Oak", Status: "open"}, {ID: 2, Name: "Ash", Status: "closed"}} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	projects := filament.NewResource[project]().
		List(filament.NewRecordList().DefaultPaginationPageOption(1)).
		Lists(map[string]*filament.RecordList{
			"active": filament.NewRecordList().Where("status", "open"),
			"plain":  filament.NewRecordList().WithoutDefaultSort().Sorts().Filters([]filament.ListFilter{}),
		}).Table(tables.NewTable().Columns(
		tables.NewTextColumn("name").Sortable(true).FormatStateUsing(func(*filament.Context, any) (any, error) {
			return nil, errors.New("rendering a direct read")
		}),
		newStatusColumn("status"),
		tables.NewTextColumn("budget").State(func(*filament.Context, filament.Record) (any, error) {
			return nil, errors.New("rendering a computed column")
		}),
	).Filters([]filament.ListFilter{filters.NewTextFilter("status")}).DefaultSort("name").Paginated(5, 1))
	want := filament.Record{Key: int64(1), Attributes: map[string]any{"name": "Oak", "status": "open"}}
	record, err := projects.Find(ctx, 1)
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, record, want)
	page, err := projects.Paginate(ctx)
	if err != nil || page.PerPage() != 1 || page.Items()[0].Key != int64(2) {
		t.Fatalf("got %+v, %v, want Ash and the explicit page size", page, err)
	}
	page, err = projects.Paginate(ctx, filament.ListOptions{List: "active", Sort: "name", Filters: map[string]any{"status": "open"}})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, page.Items(), []filament.Record{want})
	page, err = projects.Paginate(ctx, filament.ListOptions{List: "plain"})
	if err != nil || page.Items()[0].Key != int64(1) {
		t.Fatalf("got %+v, %v, want the first key", page, err)
	}
	for _, test := range []struct {
		options filament.ListOptions
		field   filament.InvalidSelection
	}{
		{filament.ListOptions{Page: -1}, "page"},
		{filament.ListOptions{PerPage: 10}, "perPage"},
		{filament.ListOptions{Direction: "random"}, "direction"},
		{filament.ListOptions{List: "plain", Sort: "name"}, "sort"},
		{filament.ListOptions{List: "plain", Filters: map[string]any{"status": "open"}}, "filters.status"},
		{filament.ListOptions{Filters: map[string]any{"status": nil}}, "filters.status"},
	} {
		if _, err := projects.Paginate(ctx, test.options); !errors.Is(err, test.field) {
			t.Fatalf("got %v, want %v", err, test.field)
		}
	}
	projects.WithoutList()
	if _, err := projects.Paginate(ctx); err == nil {
		t.Fatal("table recreated a removed default list")
	}
	page, err = projects.Paginate(ctx, filament.ListOptions{List: "active"})
	if err != nil || page.PerPage() != 10 {
		t.Fatalf("got %+v, %v, want no inherited page size", page, err)
	}
	projects.Attributes([]filament.ResourceAttribute{})
	record, err = projects.Find(ctx, 1)
	if err != nil || len(record.Attributes) != 0 {
		t.Fatalf("got %+v, %v, want only the key", record, err)
	}
}

func TestAResourceTableInASharedActionModalUsesThePanelAndCurrentCaller(t *testing.T) {
	projects := scopedProjects().Table(tables.NewTable().Columns(tables.NewTextColumn("name")))
	sync := actions.NewAction("sync").
		Modal(schemas.NewModal().Schema(filament.NewSchema(projects.GetTable()))).
		ContextHandler(func(context.Context) (bool, error) { return true, nil })
	panel := filament.NewPanel("admin").Resources(projects).Actions(sync)
	placement, err := actions.Lookup(panel, "sync")
	if err != nil {
		t.Fatal(err)
	}
	client := newClient(t, panel.Pages(filament.NewPage("edit").Content(filament.NewSchema(placement))))
	if err := model.Create(client.Context(), &project{ID: 99, OrganizationID: 7, Name: "Oak"}); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&projectUser{ID: 10, OrganizationID: 7})
	member.PostJSON(methodsURL, call("sync", "prepareSurface", map[string]any{"surface": "modal"}, nil)).
		AssertOK().AssertJSONPath("result.schema.0.props.records.0.cells.0.props.state", "Oak")
	refresh := call("sync", "readSurface", map[string]any{
		"surface": "modal", "key": "modal", "request": call("projects", "getRecords", map[string]any{}, map[string]any{}),
	}, nil)
	member.PostJSON(methodsURL, refresh).AssertOK().AssertJSONPath("result.result.total", 1).
		AssertJSONMissingPath("result.result.emptyState")
	client.ActingAs(&projectUser{ID: 11, OrganizationID: 8}).PostJSON(methodsURL, refresh).
		AssertOK().AssertJSONPath("result.result.total", 0).
		AssertJSONPath("result.result.emptyState.0.key", "projects.emptyState")
}

func TestTableControlsAndRowsShareAnAuthorizedListResolutionEvenOnEmptyPages(t *testing.T) {
	var sizes, sorts, choices, restrictions int
	projects := filament.NewResource[project]().
		Table(tables.NewTable().Columns(
			tables.NewTextColumn("name").Label("Project").Sortable(func(context.Context) (bool, error) {
				sorts++

				return true, nil
			}).FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
				return strings.ToUpper(state.(string)), nil
			}),
			newStatusColumn("status").Sortable(false),
			tables.NewTextColumn("budget"),
			tables.NewTextColumn("summary").State(func(_ *filament.Context, row filament.Record) (any, error) {
				return fmt.Sprintf("%s: %d", row.Attributes["name"], len(row.Attributes)), nil
			}),
		).Filters([]filament.ListFilter{
			filters.NewSelectFilter("stage").Attribute("status").Options(func(context.Context) ([]forms.SelectOption, error) {
				choices++

				return []forms.SelectOption{forms.NewSelectOption("open", "In progress"), forms.NewSelectOption("closed", "Finished")}, nil
			}),
			filters.NewSelectFilter("cost").Attribute("active").Options(func(context.Context) ([]forms.SelectOption, error) {
				return nil, errors.New("unreadable filter resolved")
			}),
		}).PaginationPageOptions(func(context.Context) ([]int, error) {
			sizes++

			return []int{2, 5}, nil
		}).EmptyStateHeading("No matching projects")).
		List(filament.NewRecordList().Filters(func(_ context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error) {
			return append(inherited, filters.NewTextFilter("name")), nil
		})).
		Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true)}).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			restrictions++

			return query.WhereEq("organization_id", 7)
		})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		projects.GetTableForList("active"),
	))))
	for _, row := range []project{
		{ID: 1, Name: "Oak", OrganizationID: 7, Status: "open", Budget: 5, Active: true},
		{ID: 2, Name: "Elm", OrganizationID: 9, Status: "open", Active: true},
		{ID: 3, Name: "Ash", OrganizationID: 7, Status: "open"},
	} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.key", "projects:active").
		AssertProp("page.schema.0.props.total", 1).
		AssertPropMissing("page.schema.0.props.emptyStateHeading").
		AssertProp("page.schema.0.schema.0.schema.0.props.heading", "No matching projects").
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "OAK").
		AssertProp("page.schema.0.props.records.0.cells.1.type", "status-column").
		AssertProp("page.schema.0.props.records.0.cells.3.props.state", "Oak: 3")
	client.PostJSON(methodsURL, call("projects:active", "getRecords", map[string]any{
		"sort": "name", "direction": "desc", "filters": map[string]any{"stage": "closed"}, "perPage": 5,
	}, nil)).AssertOK().AssertJSONPath("result.records", []any{}).
		AssertJSONPath("result.columns.0.label", "Project").AssertJSONPath("result.columns.0.sortable", true).
		AssertJSONPath("result.columns.1.sortable", false).
		AssertJSONPath("result.filters.0.props.name", "stage").AssertJSONPath("result.filters.0.props.options.0.label", "In progress").
		AssertJSONPath("result.filters.0.props.options.1.label", "Finished").AssertJSONPath("result.filters.1.type", "text-input").
		AssertJSONPath("result.paginationPageOptions", []int{2, 5}).AssertJSONPath("result.perPage", 5).
		AssertJSONPath("result.emptyState.0.schema.0.props.heading", "No matching projects").
		AssertJSONMissingPath("result.emptyStateHeading")
	if sizes != 2 || sorts != 2 || choices != 2 || restrictions != 2 {
		t.Fatalf("got %d size, %d sort, %d option and %d scope calls, want two each", sizes, sorts, choices, restrictions)
	}
	for _, arguments := range []map[string]any{
		{"sort": "budget"},
		{"sort": "status"},
		{"sort": "summary"},
		{"direction": "random"},
		{"page": 0},
		{"perPage": 10},
		{"filters": map[string]any{"cost": "1"}},
		{"filters": map[string]any{"stage": "unknown"}},
	} {
		client.PostJSON(methodsURL, call("projects:active", "getRecords", arguments, nil)).AssertStatus(422)
	}
}

func TestTableMountsOverrideTheEmptyStateAndItsHeadingIndependently(t *testing.T) {
	projects := filament.NewResource[project]().Table(tables.NewTable().
		Columns(tables.NewTextColumn("name")).
		EmptyStateHeading("No projects").
		EmptyState(func(_ *filament.Context, state *schemas.EmptyState) (filament.Component, error) {
			return state.Description("Try changing the filters."), nil
		}))
	page := filament.NewPage("edit").Content(filament.NewSchema(
		projects.GetTable().Key("active").
			EmptyState(schemas.NewText("Unused")).WithoutEmptyState().
			EmptyStateHeading(func(*filament.Context) (string, error) { return "No active projects", nil }),
		projects.GetTable().Key("recent").
			EmptyState(func(_ *filament.Context, state *schemas.EmptyState) (filament.Component, error) {
				return state.Footer("Create a project."), nil
			}),
	))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.heading", "No active projects").
		AssertProp("page.schema.0.schema.0.schema.0.props.description", nil).
		AssertProp("page.schema.1.schema.0.schema.0.props.heading", "No projects").
		AssertProp("page.schema.1.schema.0.schema.0.props.description", nil).
		AssertProp("page.schema.1.schema.0.schema.0.schema.0.key", "recent.emptyState.footer")
}

func TestResourceTablesKeyNamedListsAndNameThePluralModelLabelInTheirEmptyState(t *testing.T) {
	projects := filament.NewResource[project]().PluralModelLabel("initiatives").
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		Lists(map[string]*filament.RecordList{
			"open":   filament.NewRecordList().Where("status", "open"),
			"closed": filament.NewRecordList().Where("status", "closed"),
		})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		projects.GetTable(),
		projects.GetTableForList("open"),
		projects.GetTableForList("closed"),
		projects.GetTableForList("open").Key("mine"),
	))))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.key", "projects").
		AssertProp("page.schema.1.key", "projects:open").
		AssertProp("page.schema.2.key", "projects:closed").
		AssertProp("page.schema.3.key", "mine").
		AssertProp("page.schema.1.schema.0.schema.0.props.heading", "No initiatives")
	for _, row := range []project{{ID: 1, Name: "Oak", Status: "open"}, {ID: 2, Name: "Ash", Status: "closed"}, {ID: 3, Name: "Elm", Status: "closed"}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	for component, total := range map[string]int{"projects": 3, "projects:open": 1, "projects:closed": 2} {
		client.PostJSON(methodsURL, call(component, "getRecords", map[string]any{}, nil)).AssertOK().AssertJSONPath("result.total", total)
	}
}

func TestTableEmptyStateReplacementsSkipTheDefaultHeadingAndEarlierSettings(t *testing.T) {
	table := func(key string) *tables.Table {
		return tables.NewTable().Key(key).Columns(tables.NewTextColumn("name")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }).
			EmptyStateHeading(func(*filament.Context) (string, error) {
				return "", errors.New("unused heading evaluated")
			})
	}
	client := newPage(t,
		table("fixed").EmptyState(func(*filament.Context, *schemas.EmptyState) (filament.Component, error) {
			return nil, errors.New("replaced callback evaluated")
		}).EmptyState(schemas.NewText("No projects yet.")),
		table("dynamic").EmptyState(schemas.NewText("Old")).EmptyState(func(*filament.Context, *schemas.EmptyState) (filament.Component, error) {
			return schemas.NewText("No matches."), nil
		}),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.content", "No projects yet.").
		AssertProp("page.schema.1.schema.0.schema.0.props.content", "No matches.")
}

func TestTableReadsRefreshTheEmptyStateFromTheDraftAndKeepItsModalFormIndependent(t *testing.T) {
	var loads, headings int
	create := actions.NewAction("create").Schema([]filament.Component{forms.NewTextInput("name")}).
		Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil }))
	table := tables.NewTable().Key("projects").StatePath("projects").Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			loads++

			return nil, nil
		}).
		EmptyStateHeading(func(ctx *filament.Context) (string, error) {
			headings++

			return "No matches for " + ctx.String("team"), nil
		}).
		EmptyState(func(ctx *filament.Context, state *schemas.EmptyState) (filament.Component, error) {
			return state.Description(ctx.String("team")).Footer([]filament.Component{create}), nil
		})
	client := newPage(t, forms.NewForm("edit").Schema([]filament.Component{forms.NewTextInput("team").Default("Oak"), table}))
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.1.props.emptyState").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.heading", "No matches for Oak").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.description", "Oak")
	draft := map[string]any{"team": "Ash"}
	client.PostJSON(methodsURL, call("edit.projects", "getRecords", map[string]any{}, draft)).AssertOK().
		AssertJSONPath("result.emptyState.0.type", "slot").AssertJSONPath("result.emptyState.0.key", "edit.projects.emptyState").
		AssertJSONPath("result.emptyState.0.props.slot", "emptyState").
		AssertJSONPath("result.emptyState.0.schema.0.props.heading", "No matches for Ash").
		AssertJSONPath("result.emptyState.0.schema.0.props.description", "Ash").
		AssertJSONPath("result.emptyState.0.schema.0.schema.0.schema.0.key", "edit.projects.emptyState.footer.create")
	client.PostJSON(methodsURL, call("edit.projects.emptyState.footer.create", "prepareSurface", map[string]any{"surface": "modal"}, draft)).
		AssertOK().AssertJSONPath("result.schema.0.schema.0.key", "form.name")
	if loads != 2 || headings != 2 {
		t.Fatalf("got %d record loads and %d heading calls, want two each", loads, headings)
	}
}

func TestTableEmptyStatesRejectFieldsAndInlineFormsInsideASurroundingForm(t *testing.T) {
	table := func() *tables.Table {
		return tables.NewTable().Columns(tables.NewTextColumn("name")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: 1}}, nil
			})
	}
	inner := forms.NewForm("create").Schema(filament.NewSchema(forms.NewTextInput("name")))
	newPage(t, table().EmptyState(inner)).Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.key", "table.emptyState.create.name")
	for _, test := range []struct {
		name      string
		component filament.Component
		problem   string
	}{
		{"field", forms.NewTextInput("note").Hidden(true), "empty state cannot contain fields"},
		{"form", inner, "a form cannot be nested"},
	} {
		t.Run(test.name, func(t *testing.T) {
			section := schemas.NewSection("Details").Schema(filament.NewSchema(test.component))
			fixed := forms.NewForm("edit").Schema(filament.NewSchema(table().EmptyState(section)))
			page := filament.NewPage("edit").Content(filament.NewSchema(fixed))
			if err := startupError(filament.NewPanel("admin").Pages(page)); err == nil || !strings.Contains(err.Error(), test.problem) {
				t.Fatalf("got %v, want a startup error containing %q", err, test.problem)
			}
			dynamic := table().EmptyState(func(_ *filament.Context, state *schemas.EmptyState) (filament.Component, error) {
				return state.Footer([]filament.Component{section}), nil
			})
			newPage(t, forms.NewForm("edit").Schema(filament.NewSchema(dynamic))).Get(editPage).AssertInternalServerError()
		})
	}
}

type projectBudgetFilter struct{ *filters.TextFilter }

func (f *projectBudgetFilter) ResolveValue(ctx context.Context, value any) (any, error) {
	if value == "free" {
		return int64(0), nil
	}

	return f.TextFilter.ResolveValue(ctx, value)
}

func TestTableQueriesValidateNumericFiltersAfterCustomConversions(t *testing.T) {
	client := newPage(t, tables.NewTable().Query[project](model.Query[project]()).
		Columns(tables.NewTextColumn("budget"), tables.NewTextColumn("active")).
		Filters([]filament.ListFilter{
			&projectBudgetFilter{filters.NewTextFilter("cost").Attribute("budget")},
			filters.NewTextFilter("active"),
		}))
	if err := model.Create(client.Context(), &project{ID: 1, Budget: 0, Active: true}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &project{ID: 2, Budget: 1 << 32}); err != nil {
		t.Fatal(err)
	}
	for _, value := range []any{"abc", "1.5", "9223372036854775808", 1.5, 1e20, true, false} {
		client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{"cost": value}}, nil)).
			AssertUnprocessable().AssertInvalid("arguments.filters.cost")
	}
	for _, value := range []any{"free", "0", 0, int64(1 << 32)} {
		client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{"cost": value}}, nil)).
			AssertOK().AssertJSONPath("result.total", 1)
	}
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{"active": true}}, nil)).
		AssertOK().AssertJSONPath("result.total", 1)
}

func TestTableQueriesDistinguishZeroFromFloatingPointUnderflow(t *testing.T) {
	type review struct {
		ID     int64
		Rating float32
	}
	client := newPage(t, tables.NewTable().Query[review](model.Query[review]()).
		Columns(tables.NewTextColumn("rating")).Filters([]filament.ListFilter{filters.NewTextFilter("rating")}))
	ctx := client.Context()
	if err := schema.Create(ctx, "reviews", func(columns *schema.Blueprint) {
		columns.Temporary()
		columns.ID()
		columns.Float("rating")
	}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, &review{ID: 1}); err != nil {
		t.Fatal(err)
	}
	for _, value := range []string{"1e-100", "1e50"} {
		client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]string{"rating": value}}, nil)).
			AssertUnprocessable().AssertInvalid("arguments.filters.rating")
	}
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]string{"rating": "0.0e-100"}}, nil)).
		AssertOK().AssertJSONPath("result.total", 1)
}

type projectNameFilter struct{ *filters.TextFilter }

func (f *projectNameFilter) Clone() filament.ListFilter {
	return &projectNameFilter{new(*f.TextFilter)}
}

func (f *projectNameFilter) ResolveValue(_ context.Context, value any) (any, error) {
	if value != "oak" {
		return nil, filament.InvalidSelection("filters." + f.Name())
	}

	return "Oak", nil
}

type projectStageFilter struct{ *filters.SelectFilter }

func (f *projectStageFilter) Clone() filament.ListFilter {
	return &projectStageFilter{new(*f.SelectFilter)}
}

func (f *projectStageFilter) ResolveValue(ctx context.Context, value any) (any, error) {
	if value == "closed" {
		return nil, filament.InvalidSelection("filters." + f.Name())
	}

	return f.SelectFilter.ResolveValue(ctx, value)
}

func TestTableFilterControlsPreserveCustomComparisonsAndShareSelectChoices(t *testing.T) {
	loads := 0
	stage := filters.NewSelectFilter("stage").Attribute("status").Options(func(context.Context) ([]forms.SelectOption, error) {
		loads++

		return []forms.SelectOption{forms.NewSelectOption("open", "In progress"), forms.NewSelectOption("closed", "Finished")}, nil
	})
	projects := filament.NewResource[project]().Table(tables.NewTable().
		Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status")).
		Filters([]filament.ListFilter{&projectNameFilter{filters.NewTextFilter("name")}, &projectStageFilter{stage}}).
		RecordURL("/projects")).
		List(filament.NewRecordList().Filters(func(_ context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error) {
			return append(inherited, filters.NewTextFilter("project").Attribute("name")), nil
		}))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		projects.GetTable(),
	))))
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Status: "open"}); err != nil {
		t.Fatal(err)
	}
	arguments := map[string]any{"key": "1", "filters": map[string]any{"name": "oak", "stage": "open"}}
	client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil)).AssertOK().
		AssertJSONPath("result.records.0.key", "1").AssertJSONPath("result.filters.1.props.options.0.label", "In progress").
		AssertJSONPath("result.filters.2.props.name", "project")
	client.PostJSON(methodsURL, call("projects", "openRecord", arguments, nil)).AssertOK().AssertJSONPath("result", "/projects")
	if loads != 2 {
		t.Fatalf("got %d option loads, want one per read", loads)
	}
	for _, invalid := range []map[string]any{{"name": "Oak"}, {"stage": "closed"}} {
		arguments["filters"] = invalid
		for _, method := range []string{"getRecords", "openRecord"} {
			client.PostJSON(methodsURL, call("projects", method, arguments, nil)).AssertStatus(422)
		}
	}
}

func TestTableFilterAmendmentsRejectClonesThatLoseTheCustomFilterType(t *testing.T) {
	ctx := newClient(t).Context()
	for _, filter := range []filament.ListFilter{
		&struct{ *filters.TextFilter }{filters.NewTextFilter("name")},
		&struct{ *filters.SelectFilter }{filters.NewSelectFilter("status")},
	} {
		projects := filament.NewResource[project]().Table(tables.NewTable().
			Columns(tables.NewTextColumn(filter.Name())).Filters([]filament.ListFilter{filter})).
			List(filament.NewRecordList().Filters(func(_ context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error) {
				t.Fatal("passed a clone of the wrong type to the amendment")

				return inherited, nil
			}))
		_, err := projects.Paginate(ctx)
		if _, invalid := errors.AsType[filament.InvalidSelection](err); err == nil || invalid || !strings.Contains(err.Error(), "Clone") {
			t.Fatalf("got %v, want a Clone configuration error for %T", err, filter)
		}
	}
}

func TestTableTextColumnsDisplayNativeTimesAndPassThemUnchangedToFormatStateUsing(t *testing.T) {
	published := time.Date(2026, 3, 4, 5, 6, 7, 0, time.FixedZone("EET", 2*60*60))
	client := newPage(t, tables.NewTable().Columns(
		tables.NewTextColumn("published_at"),
		tables.NewTextColumn("expires_at").State(published.AddDate(0, 1, 0)),
		tables.NewTextColumn("day").State(published).FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
			return state.(time.Time).Format("2 Jan"), nil
		}),
		tables.NewTextColumn("timestamp").State("2026-03-04T05:06:07+02:00"),
	).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{{Key: "p7", Attributes: map[string]any{"published_at": published}}}, nil
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "2026-03-04 05:06:07").
		AssertProp("page.schema.0.props.records.0.cells.1.props.state", "2026-04-04 05:06:07").
		AssertProp("page.schema.0.props.records.0.cells.2.props.state", "4 Mar").
		AssertProp("page.schema.0.props.records.0.cells.3.props.state", "2026-03-04T05:06:07+02:00")
}

func TestTableTextColumnCallbacksReadTheRowForDefaultsPlaceholdersAndDescriptions(t *testing.T) {
	owner := func(ctx *filament.Context) string { return fmt.Sprint(ctx.ColumnRecord().Attributes["owner"]) }
	client := newPage(t, tables.NewTable().Columns(
		tables.NewTextColumn("name").Default(func(_ *filament.Context, record filament.Record) (any, error) {
			return "Draft " + fmt.Sprint(record.Key), nil
		}).Description(func(ctx *filament.Context) (string, error) { return "By " + owner(ctx), nil }),
		tables.NewTextColumn("notes").Placeholder(func(ctx *filament.Context) (string, error) { return "Ask " + owner(ctx), nil }).
			Description("Never sent for a blank cell"),
		tables.NewTextColumn("tags").Separator(",").Placeholder("No tags"),
		newStatusColumn("status").Default("open").Placeholder("Never sent for a filled cell"),
		tables.NewTextColumn("due_at").DateTimeTooltip().Tooltip(" "),
	).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{{Key: "p7", Attributes: map[string]any{"name": "", "owner": "Ada", "notes": nil, "tags": " , ", "due_at": "2026-03-04"}}}, nil
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.records.0.cells.0.props", map[string]any{"state": "Draft p7", "descriptionBelow": "By Ada"}).
		AssertProp("page.schema.0.props.records.0.cells.1.props", map[string]any{"state": nil, "placeholder": "Ask Ada"}).
		AssertProp("page.schema.0.props.records.0.cells.2.props", map[string]any{"state": nil, "placeholder": "No tags"}).
		AssertProp("page.schema.0.props.records.0.cells.3.props", map[string]any{"state": "open"}).
		AssertProp("page.schema.0.props.records.0.cells.4.props", map[string]any{"state": "2026-03-04"})
}

func TestTableTextColumnDescriptionsReadAResourceAttributeTheColumnRequires(t *testing.T) {
	table := tables.NewTable().Query[project](model.Query[project]()).Columns(
		tables.NewTextColumn("name").Requires("status").Description(func(ctx *filament.Context) (string, error) {
			return fmt.Sprint(ctx.ColumnRecord().Attributes["status"]), nil
		}),
	)
	client := newPage(t, table)
	if err := model.Create(client.Context(), &project{ID: 7, Name: "Travel", Status: "closed"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONPath("result.records.0.cells.0.props", map[string]any{"state": "Travel", "descriptionBelow": "closed"})
}

func TestTableQueriesStyleARowFromTheAttributeOfAHiddenColumn(t *testing.T) {
	table := tables.NewTable().Query[project](model.Query[project]()).
		Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status").Hidden(true)).
		DefaultSort("name").
		RecordColor(func(_ *filament.Context, record filament.Record) (filament.Color, error) {
			if record.Attributes["status"] == "overdue" {
				return filament.ColorDanger, nil
			}

			return "", nil
		})
	client := newPage(t, table)
	for _, record := range []*project{{ID: 1, Name: "Oak", Status: "overdue"}, {ID: 2, Name: "Ash", Status: "open"}} {
		if err := model.Create(client.Context(), record); err != nil {
			t.Fatal(err)
		}
	}

	records := client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().AssertDontSee("overdue").JSON[struct {
		Result struct {
			Records []map[string]any `json:"records"`
		} `json:"result"`
	}]().Result.Records
	colors := map[string]any{}
	for _, record := range records {
		if color, ok := record["color"]; ok {
			colors[fmt.Sprint(record["key"])] = color
		}
	}
	if diff := gocmp.Diff(map[string]any{"1": "danger"}, colors); diff != "" {
		t.Errorf("row colors (-want +got):\n%s", diff)
	}
}

type referenceColumn struct {
	filament.ColumnBase[*referenceColumn]
}

var _ filament.Column = (*referenceColumn)(nil)

func (c *referenceColumn) Props(_ *filament.Context, state any) (map[string]any, error) {
	return map[string]any{"native": state == uint64(9007199254740993)}, nil
}

func TestTableColumnPropsReceiveTheFormattedNativeValueBeforeWireConversion(t *testing.T) {
	column := &referenceColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "reference-column", "reference")
	client := newPage(t, tables.NewTable().Columns(column.FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
		return state.(uint64) + 1, nil
	})).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{{Key: "p7", Attributes: map[string]any{"reference": uint64(9007199254740992)}}}, nil
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.cells.0.props.native", true).
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "9007199254740993")
}

func TestTableIconColumnsShowEnumIconsAndTheCheckOrCrossOnlyForBoolValues(t *testing.T) {
	const status shipmentAttribute = "status"
	client := newPage(t, tables.NewTable().Query[project](model.Query[project]()).Columns(
		tables.NewIconColumnFromAttribute(status),
		tables.NewIconColumn("active"),
		tables.NewIconColumn("budget"),
	))
	for _, row := range []project{{ID: 1, Active: true, Status: "sent", Budget: 1}, {ID: 2, Status: "pending"}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	none := map[string]any{"items": []any{}}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.records.0.cells.0.props", map[string]any{"items": []any{
			map[string]any{"state": "Shipped", "icon": filament.HeroiconTruck, "color": "success"},
		}}).
		AssertProp("page.schema.0.props.records.0.cells.1.props", map[string]any{"items": []any{map[string]any{"state": true, "boolean": true}}}).
		AssertProp("page.schema.0.props.records.0.cells.2.props", none).
		AssertProp("page.schema.0.props.records.1.cells.0.props", none).
		AssertProp("page.schema.0.props.records.1.cells.1.props", map[string]any{"items": []any{map[string]any{"state": false, "boolean": true}}}).
		AssertProp("page.schema.0.props.records.1.cells.2.props", none)
}

func TestTableOpeningSkipsUnusedControlsButStillEnforcesTheMountedSorts(t *testing.T) {
	loads := 0
	projects := filament.NewResource[project]().Table(tables.NewTable().
		Columns(tables.NewTextColumn("name").Sortable(true), tables.NewTextColumn("status").Sortable(true)).
		Filters([]filament.ListFilter{filters.NewSelectFilter("status").Options(func(context.Context) ([]forms.SelectOption, error) {
			loads++

			return []forms.SelectOption{forms.NewSelectOption("open", "Open")}, nil
		})}).RecordURL("/projects"))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		projects.GetTable().Columns(tables.NewTextColumn("name").Sortable(true), tables.NewTextColumn("status").Sortable(false)),
	))))
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Status: "open"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call("projects", "openRecord", map[string]any{"key": "1", "sort": "name"}, nil)).AssertOK()
	client.PostJSON(methodsURL, call("projects", "openRecord", map[string]any{"key": "1", "sort": "status"}, nil)).AssertStatus(422)
	if loads != 0 {
		t.Fatalf("got %d option loads, want none when opening an unfiltered record", loads)
	}
}

func TestTableOpeningRequiresCurrentPageMembershipWithoutCheckingTheRecord(t *testing.T) {
	opened := 0
	projects := filament.NewResource[project]().
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"), newStatusColumn("status")).Paginated(1).
			RecordURL(func(_ *filament.Context, row filament.Record) (string, error) {
				opened++

				return fmt.Sprintf("/projects/%d/%s/%d", row.Key, row.Attributes["name"], len(row.Attributes)), nil
			})).
		AuthorizeRecordUsing(func(_ context.Context, row *project) error { return auth.Allow(row.Status == "open") }).
		Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true).Only("name")})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		projects.GetTableForList("active").Key("current").Columns(tables.NewTextColumn("name"), tables.NewTextColumn("budget")),
	))))
	for _, row := range []project{{ID: 1, Status: "open"}, {ID: 2, Status: "closed", Active: true}, {ID: 3, Name: "Oak", Active: true, Status: "open"}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.key", "2").
		AssertProp("page.schema.0.props.columns", []map[string]any{{"name": "name", "label": "Name", "sortable": false}})
	client.PostJSON(methodsURL, call("current", "getRecords", map[string]any{"page": 3}, nil)).
		AssertOK().AssertJSONPath("result.page", 2).AssertJSONPath("result.records.0.key", "3")
	for _, arguments := range []map[string]any{{"key": "1", "list": "", "resource": "other"}, {"key": "3"}, {"key": "03", "page": 2}, {"key": "3", "page": 3}} {
		client.PostJSON(methodsURL, call("current", "openRecord", arguments, nil)).AssertNotFound()
	}
	client.PostJSON(methodsURL, call("current", "openRecord", map[string]any{"key": "2"}, nil)).
		AssertOK().AssertJSONPath("result", "/projects/2//1")
	client.PostJSON(methodsURL, call("current", "openRecord", map[string]any{"key": "3", "page": 2}, nil)).
		AssertOK().AssertJSONPath("result", "/projects/3/Oak/1")
	if opened != 2 {
		t.Fatalf("got %d URL callbacks, want two", opened)
	}
}

func TestResourceTablesReadThroughTheResourceRegisteredOnThePanel(t *testing.T) {
	definition := func() *filament.Resource[project] {
		return filament.NewResource[project]().Table(tables.NewTable().Columns(tables.NewTextColumn("name")).RecordURL("/projects"))
	}
	registered := definition().ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
		return query.WhereEq("organization_id", 7)
	})
	client := newClient(t, filament.NewPanel("admin").Resources(registered).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		definition().GetTable(),
	))))
	for _, row := range []project{{ID: 1, Name: "Oak", OrganizationID: 7}, {ID: 2, Name: "Elm", OrganizationID: 9}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.total", 1).
		AssertProp("page.schema.0.props.records.0.key", "1")
	client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{}, nil)).AssertOK().AssertJSONPath("result.total", 1)
	client.PostJSON(methodsURL, call("projects", "openRecord", map[string]any{"key": "2"}, nil)).AssertNotFound()
	client.PostJSON(methodsURL, call("projects", "openRecord", map[string]any{"key": "1"}, nil)).AssertOK().AssertJSONPath("result", "/projects")
}

func TestResourceTablesApplyTheRegisteredListsConditions(t *testing.T) {
	definition := func(list *filament.RecordList) *filament.Resource[project] {
		return filament.NewResource[project]().Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
			Lists(map[string]*filament.RecordList{"mine": list})
	}
	registered := definition(filament.NewRecordList().Where("organization_id", 7))
	client := newClient(t, filament.NewPanel("admin").Resources(registered).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		definition(filament.NewRecordList()).GetTableForList("mine"),
	))))
	for _, row := range []project{{ID: 1, Name: "Oak", OrganizationID: 7}, {ID: 2, Name: "Elm", OrganizationID: 9}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.total", 1).
		AssertProp("page.schema.0.props.records.0.key", "1")
}

func TestResourceTablesFailWithoutAMatchingRegisteredResource(t *testing.T) {
	type brief struct {
		ID   int64
		Name string
	}
	other := filament.NewResource[brief]().Slug("projects").Table(tables.NewTable().Columns(tables.NewTextColumn("name")))
	for _, panel := range []*filament.Panel{
		filament.NewPanel("admin"),
		filament.NewPanel("admin").Resources(filament.NewResource[project]()),
	} {
		newClient(t, panel.Pages(filament.NewPage("edit").Content(filament.NewSchema(other.GetTable())))).
			Get(editPage).AssertInternalServerError()
	}
}

func TestResourceTablesAreCopiesThatAPageMayChange(t *testing.T) {
	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", 7)
		}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).EmptyStateHeading("No projects").RecordURL("/projects"))
	changed := projects.GetTable().Key("changed").
		Query[project](model.Query[project]().WhereEq("organization_id", 9)).
		Filters([]filament.ListFilter{filters.NewTextFilter("name")}).
		DefaultSort("name").
		DefaultSortDirection(db.Desc).
		Paginated(5).
		EmptyStateHeading("Nothing here").
		WithoutRecordURL()
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		projects.GetTable(), changed,
	))))
	for _, row := range []project{{ID: 1, Name: "Oak", OrganizationID: 7}, {ID: 2, Name: "Elm", OrganizationID: 9}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.records.0.key", "1").AssertProp("page.schema.0.props.hasRecordUrl", true).
		AssertProp("page.schema.0.props.paginationPageOptions", []int{5, 10, 25, 50}).AssertProp("page.schema.0.props.filters", []any{}).
		AssertProp("page.schema.0.schema.0.schema.0.props.heading", "No projects").
		AssertProp("page.schema.1.props.records.0.key", "2").AssertProp("page.schema.1.props.hasRecordUrl", false).
		AssertProp("page.schema.1.props.paginationPageOptions", []int{5}).AssertProp("page.schema.1.props.filters.0.props.name", "name").
		AssertProp("page.schema.1.schema.0.schema.0.props.heading", "Nothing here")
}

func TestTableRejectsACellActionNamedLikeARecordActionOfTheSameRow(t *testing.T) {
	table := tables.NewTable().
		Columns(tables.NewTextColumn("status").Action(actions.NewAction("edit"))).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }).
		RecordActions(actions.NewAction("edit"))

	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("overview").Content(filament.NewSchema(table))))

	if want := `more than one component has the key "table.recordActions-*.edit"`; err == nil || !strings.Contains(err.Error(), want) {
		t.Fatalf("got %v, want an error containing %q", err, want)
	}
}

func TestEditableColumnsKeepTheirOwnClickWithoutCellTargets(t *testing.T) {
	if _, ok := reflect.TypeFor[*tables.TextColumn]().MethodByName("Action"); !ok {
		t.Fatal("got a text column without Action, want one")
	}
	if _, ok := reflect.TypeFor[*tables.CheckboxColumn]().MethodByName("Action"); ok {
		t.Fatal("got a checkbox column with Action, want none")
	}
}

func TestTableResolvesColumnLayoutSettingsOncePerTableWithoutARecord(t *testing.T) {
	calls := 0
	forTable := func(ctx *filament.Context) bool {
		calls++
		if ctx.ColumnRecord().Key != nil {
			t.Error("got a record in a table-wide column setting, want none")
		}

		return ctx.Table().GetKey() == "table"
	}
	table := tables.NewTable().Columns(
		tables.NewTextColumn("total").
			Alignment(func(ctx *filament.Context) (filament.Alignment, error) {
				if forTable(ctx) {
					return filament.AlignmentEnd, nil
				}

				return filament.AlignmentStart, nil
			}).
			VerticalAlignment(func(ctx *filament.Context) (filament.VerticalAlignment, error) {
				forTable(ctx)

				return filament.VerticalAlignmentEnd, nil
			}).
			Width(func(ctx *filament.Context) (int, error) { forTable(ctx); return 80, nil }).
			Grow(true).
			HeaderTooltip(func(ctx *filament.Context) (string, error) { forTable(ctx); return "About total", nil }),
		tables.NewTextColumn("status").AlignCenter().AlignStart().VerticallyAlignEnd().VerticallyAlignCenter().
			Width(120).Width("").
			Grow(func(ctx *filament.Context) (bool, error) { return forTable(ctx), nil }),
		tables.NewColumnGroup("Amounts", tables.NewTextColumn("tax").AlignEnd().AlignStart()).
			Label(func(ctx *filament.Context) (string, error) { forTable(ctx); return "1 amounts", nil }).
			Alignment(func(ctx *filament.Context) (filament.Alignment, error) {
				if forTable(ctx) {
					return filament.AlignmentEnd, nil
				}

				return filament.AlignmentStart, nil
			}),
	).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{
			{Key: "a", Attributes: map[string]any{"total": 5, "status": "paid", "tax": 1}},
			{Key: "b", Attributes: map[string]any{"total": 7, "status": "open", "tax": 2}},
		}, nil
	})

	newPage(t, table).PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONPath("result.columns", []map[string]any{
			{"name": "total", "label": "Total", "sortable": false, "alignment": "end", "verticalAlignment": "end", "width": "80px", "headerTooltip": "About total"},
			{"name": "status", "label": "Status", "sortable": false, "grow": true},
			{"name": "tax", "label": "Tax", "sortable": false, "group": 0},
		}).
		AssertJSONPath("result.columnGroups", []map[string]any{{"label": "1 amounts", "alignment": "end"}})

	if calls != 7 {
		t.Errorf("got %d table-wide column callbacks, want 7", calls)
	}
}

func TestTableListsTheColumnsOfAGroupWithoutItsHeadingInAColumnsLayout(t *testing.T) {
	table := tables.NewTable().Columns(
		tables.NewStack(tables.NewTextColumn("number")),
		tables.NewColumnGroup("Amounts", tables.NewTextColumn("total").AlignEnd()),
	).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{{Key: "a", Attributes: map[string]any{"number": "A-1", "total": 5}}}, nil
	})

	newPage(t, table).PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONPath("result.columns.1", map[string]any{"name": "total", "label": "Total", "sortable": false}).
		AssertJSONMissingPath("result.columnGroups").
		AssertJSONPath("result.records.0.layout.1", map[string]any{"name": "total"})
}
