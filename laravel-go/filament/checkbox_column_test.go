package filament_test

import (
	"context"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

type projectActive struct {
	requireRecord bool
}

func inactiveProject(id int64, name string) db.Values {
	return db.Values{"id": id, "organization_id": 1, "name": name, "status": "open", "budget": 0, "active": false}
}

func (a projectActive) Attribute() *filament.Attribute {
	return filament.NewAttribute("active").Label("Project activation").Rules([]validation.Rule{rule.Accepted}).
		AuthorizeView(func(ctx *filament.Context) error {
			record, err := ctx.Subject[project]()
			if err != nil {
				return err
			}
			if record == nil {
				return auth.Allow(!a.requireRecord)
			}

			return auth.Allow(record.Status != "private")
		}).AuthorizeUpdate(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		if err != nil {
			return err
		}

		return auth.Allow(record.Status != "locked")
	})
}

func TestCheckboxColumnsCheckTheFreshResourceAndAttributeBeforeSavingAndRefreshOnlyTheEditedRow(t *testing.T) {
	var events [][2]bool
	track := func(ctx *filament.Context, state bool) error {
		record, err := ctx.Subject[project]()
		if err != nil {
			return err
		}
		events = append(events, [2]bool{record.Active, state})

		return nil
	}
	column := tables.NewCheckboxColumnFromAttribute(projectActive{}).
		Authorize(func(ctx *filament.Context) error {
			record, err := ctx.Subject[project]()
			if err != nil || record.Status != "archived" {
				return err
			}

			return auth.DenyAsNotFound()
		}).
		Rules(func(ctx *filament.Context) ([]validation.Rule, error) {
			record, err := ctx.Subject[project]()
			if err != nil || record.Status != "draft" {
				return nil, err
			}

			return []validation.Rule{rule.Declined}, nil
		}).
		ValidationAttribute("activation").ValidationMessages(map[string]string{"declined": "Finish the draft before :attribute."}).
		BeforeStateUpdated(track).AfterStateUpdated(track)
	var rendered []any
	summary := tables.NewTextColumn("summary").Requires("name").State(func(_ *filament.Context, record filament.Record) (any, error) {
		rendered = append(rendered, record.Key)

		return record.Attributes["name"], nil
	})
	inspect := actions.NewAction("inspect").URL("/inspect").Disabled(func(ctx *filament.Context) (bool, error) {
		record, err := ctx.Subject[project]()

		return err == nil && !record.Active, err
	})
	projects := filament.NewResource[project]().
		AuthorizeRecordUsing(func(_ context.Context, record *project) error { return auth.Allow(record.Status != "hidden") }).
		AuthorizeEditUsing(func(_ context.Context, record *project) error { return auth.Allow(record.Status != "closed") }).
		Table(tables.NewTable().Columns(summary, column).RecordActions(inspect).RecordAction("inspect"))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(
		filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())),
	))
	if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel"), inactiveProject(8, "Rent")); err != nil {
		t.Fatal(err)
	}
	read := call("projects", "getRecords", nil, nil)
	save := func(input any) map[string]any {
		return call("projects", "updateTableColumnState", map[string]any{"key": "7", "column": "active", "input": input, "name": "Changed"}, nil)
	}
	status := func(value string) {
		t.Helper()
		if _, err := db.Table("projects").WhereEq("id", 7).Update(client.Context(), db.Values{"status": value}); err != nil {
			t.Fatal(err)
		}
	}
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.columns.1.label", "Project activation").
		AssertJSONPath("result.records.0.cells.1.props.disabled", false).AssertJSONMissingPath("result.records.0.recordAction")
	for _, value := range []string{"private", "hidden"} {
		status(value)
		client.PostJSON(methodsURL, save(true)).AssertNotFound()
		client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.records.0.cells.1.type", "checkbox-column").
			AssertJSONPath("result.records.0.cells.1.hidden", true).AssertJSONMissingPath("result.records.0.cells.1.props.state")
		assertTableFailure(t, client, editPage, "no displayed state", func(page *filamenttest.TestPage) {
			page.AssertTableColumnVisible("active").AssertTableColumnStateNotSet("active", true, 7)
		})
	}
	for _, value := range []string{"locked", "closed"} {
		status(value)
		client.PostJSON(methodsURL, save(true)).AssertForbidden()
		client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.records.0.cells.1.props.disabled", true)
	}
	status("archived")
	client.PostJSON(methodsURL, save(true)).AssertNotFound()
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.records.0.cells.1.props.disabled", true)
	status("draft")
	client.PostJSON(methodsURL, save(true)).AssertUnprocessable().AssertJSONPath("errors.active.0", "Finish the draft before activation.")
	status("open")
	client.PostJSON(methodsURL, save(false)).AssertUnprocessable().AssertInvalid("active")
	client.PostJSON(methodsURL, save("invalid")).AssertUnprocessable().AssertInvalid("active")
	client.AssertDatabaseHas("projects", db.Values{"id": 7, "active": false})
	rendered = nil
	client.PostJSON(methodsURL, save(true)).AssertOK().AssertJSONPath("result.columns", []string{"summary", "active"}).
		AssertJSONPath("result.record.cells.0.props.state", "Travel").
		AssertJSONPath("result.record.cells.1.props.state", true).AssertJSONPath("result.record.recordAction", "projects.recordActions-37.inspect")
	client.AssertDatabaseHas("projects", db.Values{"id": 7, "active": true, "name": "Travel"})
	client.AssertDatabaseHas("projects", db.Values{"id": 8, "active": false})
	if diff := gocmp.Diff([][2]bool{{false, true}, {true, true}}, events); diff != "" {
		t.Fatalf("hook values (-want +got):\n%s", diff)
	}
	if diff := gocmp.Diff([]any{int64(7)}, rendered); diff != "" {
		t.Fatalf("refreshed rows (-want +got):\n%s", diff)
	}
}

func TestCheckboxColumnsRespectAppliedVisibilityAndOrderWhenEditing(t *testing.T) {
	for _, test := range []struct {
		name    string
		persist bool
	}{
		{"session", true},
		{"columnState", false},
	} {
		t.Run(test.name, func(t *testing.T) {
			table := tables.NewTable().Query[project](model.Query[project]()).ReorderableColumns(true).PersistColumnsInSession(test.persist).Columns(
				// A visible calculation can read the binding even when its checkbox is hidden.
				tables.NewTextColumn("summary").Requires("name").State(func(_ *filament.Context, record filament.Record) (any, error) {
					if record.Attributes["active"] == true {
						return "Active", nil
					}

					return record.Attributes["name"], nil
				}),
				tables.NewTextColumn("status").Toggleable(true).Requires(func(*filament.Context) ([]string, error) {
					t.Error("a hidden column resolved its inputs")

					return nil, nil
				}),
				tables.NewCheckboxColumn("active").Toggleable(true),
			)
			client := newPage(t, table).ActingAs(&panelUser{ID: 1})
			if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel")); err != nil {
				t.Fatal(err)
			}
			preferences := func(visible bool) map[string]any {
				return map[string]any{"reordered": true, "columns": []map[string]any{{"name": "active", "visible": visible}, {"name": "status", "visible": false}}}
			}
			hidden, shown := preferences(false), preferences(true)
			save := func(columnState, mutation map[string]any) map[string]any {
				if test.persist {
					columnState = mutation // The session takes precedence over browser state.
				}

				return call("table", "updateTableColumnState", map[string]any{
					"key": "7", "column": "active", "input": true, "columnState": columnState, "columnManager": mutation,
				}, nil)
			}
			client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"columnManager": hidden}, nil)).AssertOK().
				AssertJSONCount("result.columns", 1).AssertJSONCount("result.records.0.cells", 1)
			client.PostJSON(methodsURL, save(hidden, shown)).AssertNotFound()
			client.AssertDatabaseHas("projects", db.Values{"id": 7, "active": false})

			client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"columnManager": shown}, nil)).AssertOK().
				AssertJSONPath("result.columns.0.name", "active").AssertJSONPath("result.records.0.cells.0.props.state", false).
				AssertJSONPath("result.columns.1.name", "summary").AssertJSONPath("result.records.0.cells.1.props.state", "Travel")
			client.PostJSON(methodsURL, save(shown, hidden)).AssertOK().AssertJSONPath("result.columns", []string{"active", "summary"}).
				AssertJSONCount("result.record.cells", 2).AssertJSONPath("result.record.cells.0.props.state", true).
				AssertJSONPath("result.record.cells.1.props.state", "Active")
			client.AssertDatabaseHas("projects", db.Values{"id": 7, "active": true})
		})
	}
}

func TestCheckboxColumnsWithComputedStateCheckAttributeVisibilityWithAndWithoutARecord(t *testing.T) {
	for _, test := range []struct {
		name          string
		requireRecord bool
		status        string
	}{
		{"hidden column", true, "open"},
		{"hidden cell", false, "private"},
	} {
		t.Run(test.name, func(t *testing.T) {
			unexpected := func(*filament.Context, bool) error {
				t.Error("a hidden checkbox ran an update hook")

				return nil
			}
			column := tables.NewCheckboxColumnFromAttribute(projectActive{requireRecord: test.requireRecord}).
				State(func(*filament.Context, filament.Record) (any, error) {
					t.Error("a hidden checkbox evaluated its state")

					return false, nil
				}).BeforeStateUpdated(unexpected).UpdateStateUsing(unexpected).AfterStateUpdated(unexpected)
			client := newPage(t, tables.NewTable().Query[project](model.Query[project]()).Columns(tables.NewTextColumn("name"), column))
			row := inactiveProject(7, "Travel")
			row["status"] = test.status
			if err := db.Table("projects").Insert(client.Context(), row); err != nil {
				t.Fatal(err)
			}
			response := client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().AssertJSONPath("result.columns.0.name", "name")
			if test.requireRecord {
				response.AssertJSONCount("result.columns", 1).AssertJSONCount("result.records.0.cells", 1)
			} else {
				response.AssertJSONPath("result.columns.1.name", "active").AssertJSONPath("result.records.0.cells.1.hidden", true).
					AssertJSONMissingPath("result.records.0.cells.1.props.state")
			}
			client.PostJSON(methodsURL, call("table", "updateTableColumnState", map[string]any{"key": "7", "column": "active", "input": true}, nil)).AssertNotFound()
		})
	}
}

func TestCheckboxColumnsCannotSortByHiddenComputedAttributes(t *testing.T) {
	column := tables.NewCheckboxColumnFromAttribute(projectActive{requireRecord: true}).State(false).Sortable([]string{"name"})
	var reviewed bool
	review := tables.NewCheckboxColumn("reviewed").State(func(*filament.Context, filament.Record) (any, error) {
		return reviewed, nil
	}).UpdateStateUsing(func(_ *filament.Context, state bool) error {
		reviewed = state

		return nil
	})
	client := newPage(t, tables.NewTable().Query[project](model.Query[project]()).
		Columns(tables.NewTextColumn("name"), column, review).DefaultSort("active"))
	if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel"), inactiveProject(8, "Rent")); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONCount("result.columns", 2).AssertJSONPath("result.records.0.key", "7").AssertJSONPath("result.records.1.key", "8")
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"sort": "active"}, nil)).
		AssertUnprocessable().AssertInvalid("arguments.sort")
	client.PostJSON(methodsURL, call("table", "updateTableColumnState", map[string]any{"key": "7", "column": "reviewed", "input": true}, nil)).
		AssertOK().AssertJSONPath("result.columns", []string{"name", "reviewed"}).AssertJSONPath("result.record.cells.1.props.state", true)
}

func TestCheckboxColumnsReportAfterHookFailuresWithoutInvitingAnotherSave(t *testing.T) {
	for _, save := range []string{"default", "custom"} {
		t.Run(save, func(t *testing.T) {
			var invalid validation.Errors
			invalid.Add("active", "Could not notify the owner.")
			failure := &web.InputError{Fields: invalid}
			column := tables.NewCheckboxColumn("active").AfterStateUpdated(func(*filament.Context, bool) error { return failure })
			if save == "custom" {
				column.UpdateStateUsing(func(ctx *filament.Context, state bool) error {
					record, err := ctx.Subject[project]()
					if err != nil {
						return err
					}

					return model.Update(ctx, record, db.Values{"active": state})
				})
			}
			client := newPage(t, tables.NewTable().Query[project](model.Query[project]()).Columns(column))
			if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel")); err != nil {
				t.Fatal(err)
			}
			client.PostJSON(methodsURL, call("table", "updateTableColumnState", map[string]any{"key": "7", "column": "active", "input": true}, nil)).
				AssertInternalServerError().AssertReported(failure).AssertJSONMissingPath("errors")
			client.AssertDatabaseHas("projects", db.Values{"id": 7, "active": true})
		})
	}
}

func TestCheckboxColumnsReportFailedReloadsAndRendersAfterSaving(t *testing.T) {
	for _, stage := range []string{"reload", "render"} {
		t.Run(stage, func(t *testing.T) {
			var invalid validation.Errors
			invalid.Add("approved", "Could not refresh the report.")
			failure := &web.InputError{Fields: invalid}
			var approved bool
			column := tables.NewCheckboxColumn("approved").UpdateStateUsing(func(_ *filament.Context, state bool) error {
				approved = state

				return nil
			}).Tooltip(func(*filament.Context) (string, error) {
				if approved && stage == "render" {
					return "", failure
				}

				return "Approve", nil
			})
			client := newPage(t, tables.NewTable().Columns(column).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				if approved && stage == "reload" {
					return nil, failure
				}

				return []filament.Record{{Key: "7", Attributes: map[string]any{"approved": approved}}}, nil
			}))
			client.PostJSON(methodsURL, call("table", "updateTableColumnState", map[string]any{"key": "7", "column": "approved", "input": true}, nil)).
				AssertInternalServerError().AssertReported(failure).AssertJSONMissingPath("errors")
			if !approved {
				t.Fatal("the checkbox was not saved before the refresh failed")
			}
		})
	}
}

func TestCheckboxColumnsRefreshEligibilityWithoutUsingTheBulkSelection(t *testing.T) {
	archive := actions.NewAction("archive").RecordHandler(func(_ context.Context, record *project) (int64, error) {
		return record.ID, nil
	})
	table := tables.NewTable().Columns(tables.NewCheckboxColumn("active")).ToolbarActions(actions.NewBulkAction(archive)).
		CheckIfRecordIsSelectableUsing(func(_ *filament.Context, record filament.Record) (bool, error) {
			return record.Attributes["active"] == false, nil
		})
	projects := filament.NewResource[project]().Table(table).Actions(archive)
	page := filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable()))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 1})
	if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel")); err != nil {
		t.Fatal(err)
	}
	result := client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"select": []string{"7"}}, nil)).AssertOK().
		AssertJSONPath("result.records.0.selectable", true).AssertJSONPath("result.records.0.selected", true).JSON[selectionResponse]().Result
	client.PostJSON(methodsURL, call("projects", "updateTableColumnState", map[string]any{
		"key": "7", "column": "active", "input": true, "selection": result.RecordSelection.Token,
	}, nil)).AssertNotFound()
	client.PostJSON(methodsURL, call("projects", "updateTableColumnState", map[string]any{
		"key": "7", "column": "active", "input": true,
	}, nil)).AssertOK().AssertJSONPath("result.record.selectable", false)
}

func TestCheckboxColumnsRemoveRecordsThatLeaveTheSelectedTabAndRejectStaleKeys(t *testing.T) {
	page := filament.NewListRecords("/").Tabs(
		filament.NewListTab("all"),
		filament.NewListTab("inactive").ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("active", false)
		}),
	)
	projects := filament.NewResource[project]().Table(tables.NewTable().Columns(tables.NewCheckboxColumn("active"))).Pages(map[string]*filament.Page{"index": page})
	client := newClient(t, filament.NewPanel("admin").Resources(projects))
	if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel")); err != nil {
		t.Fatal(err)
	}
	request := call("projects", "updateTableColumnState", map[string]any{"key": "7", "column": "active", "input": true, "tab": "inactive"}, nil)
	client.PostJSON("/admin/projects", request).AssertOK().AssertJSONPath("result", map[string]any{"record": nil})
	client.AssertDatabaseHas("projects", db.Values{"id": 7, "active": true})
	client.PostJSON("/admin/projects", request).AssertNotFound()
}

func TestCheckboxColumnsRecheckAppliedSearchesBeforeAndAfterSaving(t *testing.T) {
	active := tables.NewCheckboxColumn("active").SearchableQuery[project](func(_ context.Context, query *model.Builder[project], search string) *model.Builder[project] {
		return query.WhereEq("active", search == "active")
	}).SearchableIsIndividual(true).SearchableIsGlobal(false)
	client := newPage(t, tables.NewTable().Query[project](model.Query[project]()).Columns(tables.NewTextColumn("name").Searchable(true), active))
	if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel"), inactiveProject(8, "Rent")); err != nil {
		t.Fatal(err)
	}
	save := func(key string) map[string]any {
		return call("table", "updateTableColumnState", map[string]any{
			"key": key, "column": "active", "input": true,
			"search": "Travel", "columnSearches": map[string]string{"active": "inactive"},
		}, nil)
	}
	client.PostJSON(methodsURL, save("8")).AssertNotFound()
	client.PostJSON(methodsURL, save("7")).AssertOK().AssertJSONPath("result", map[string]any{"record": nil})
	client.PostJSON(methodsURL, save("7")).AssertNotFound()
	client.AssertDatabaseHas("projects", db.Values{"id": 7, "active": true})
	client.AssertDatabaseHas("projects", db.Values{"id": 8, "active": false})
}

func TestCheckboxColumnsValidateAndSaveOnlyRecordsStillInTheStandaloneQuery(t *testing.T) {
	client := newPage(t, tables.NewTable().Query[project](model.Query[project]().WhereEq("active", false)).
		Columns(tables.NewCheckboxColumn("active")))
	if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel")); err != nil {
		t.Fatal(err)
	}
	save := func(value any) map[string]any {
		return call("table", "updateTableColumnState", map[string]any{"key": "7", "column": "active", "input": value}, nil)
	}
	client.PostJSON(methodsURL, save("invalid")).AssertUnprocessable().AssertInvalid("active")
	client.PostJSON(methodsURL, save(true)).AssertOK().AssertJSONPath("result.record", nil)
	client.PostJSON(methodsURL, save(false)).AssertNotFound()
	client.AssertDatabaseHas("projects", db.Values{"id": 7, "active": true})
}

func TestCheckboxColumnsRequireCustomSavesForDerivedAndRelatedValuesAndDoNotRunAfterOnFailure(t *testing.T) {
	var saved bool
	var hints int
	refuse := func(*filament.Context, bool) error {
		var invalid validation.Errors
		invalid.Add("reviewed", "Missing receipt.")

		return &web.InputError{Fields: invalid}
	}
	column := tables.NewCheckboxColumn("reviewed").Requires("status").
		State(func(_ *filament.Context, record filament.Record) (any, error) {
			return record.Attributes["status"], nil
		}).
		FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
			if state == "open" {
				return "0", nil
			}

			return "1", nil
		}).
		Disabled(true).Disabled(false).Authorize(false).WithoutAuthorize().
		Authorize(func(ctx *filament.Context) error { return auth.Allow(ctx.ColumnState() == false) }).
		UpdateStateUsing(refuse).
		AfterStateUpdated(func(*filament.Context, bool) error { saved = true; return nil }).
		Tooltip(func(ctx *filament.Context) (string, error) {
			hints++
			if ctx.ColumnState() == false {
				return "Review", nil
			}

			return "Undo", nil
		}).ExtraAttributes(map[string]string{"class": "check"}).MergeExtraAttributes(map[string]string{"class": "review"}).
		ExtraInputAttributes(map[string]string{"data-test": "checkbox"}).MergeExtraInputAttributes(map[string]string{"data-test": "review"})
	client := newPage(t, tables.NewTable().Query[project](model.Query[project]()).Columns(
		column,
		tables.NewCheckboxColumn("active").State(true).UpdateStateUsing(refuse).WithoutUpdateStateUsing(),
		tables.NewCheckboxColumn("owner.active"),
		tables.NewCheckboxColumn("id"),
	))
	if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel")); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONPath("result.records.0.cells.0.props.disabled", false).
		AssertJSONPath("result.records.0.cells.0.props.tooltip", "Review").
		AssertJSONPath("result.records.0.cells.0.props.extraAttributes.class", "check review").
		AssertJSONPath("result.records.0.cells.0.props.extraInputAttributes.data-test", "review").
		AssertJSONPath("result.records.0.cells.1.props.disabled", true).
		AssertJSONPath("result.records.0.cells.2.props.disabled", true).
		AssertJSONPath("result.records.0.cells.3.props.disabled", true)
	save := func(name string) map[string]any {
		return call("table", "updateTableColumnState", map[string]any{"key": "7", "column": name, "input": true}, nil)
	}
	for _, name := range []string{"active", "owner.active", "id"} {
		client.PostJSON(methodsURL, save(name)).AssertForbidden()
	}
	client.PostJSON(methodsURL, save("reviewed")).AssertUnprocessable().AssertJSONPath("errors.reviewed.0", "Missing receipt.")
	if _, err := db.Table("projects").WhereEq("id", 7).Update(client.Context(), db.Values{"status": "closed"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, save("reviewed")).AssertForbidden()
	if hints != 1 {
		t.Fatalf("got %d tooltip calls, want only the initial render", hints)
	}
	if saved {
		t.Fatal("a failed save ran the after hook")
	}
}

func TestCheckboxColumnsInDisabledFormsCannotBeEdited(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewCheckboxColumn("active").UpdateStateUsing(func(*filament.Context, bool) error {
		t.Fatal("a disabled form allowed a column update")

		return nil
	})).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{{Key: "7", Attributes: map[string]any{"active": false}}}, nil
	})
	client := newPage(t, forms.NewForm("edit").Disabled(true).Schema(filament.NewSchema(table)))
	read := call("edit.table", "getRecords", nil, nil)
	read["form"] = "edit"
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.records.0.cells.0.props.disabled", true)
	save := call("edit.table", "updateTableColumnState", map[string]any{"key": "7", "column": "active", "input": true}, nil)
	save["form"] = "edit"
	client.PostJSON(methodsURL, save).AssertForbidden()
}

type tenantApproval struct {
	ID, OrganizationID int64
	Active             bool
	Organization       *organization `model:"belongs_to"`
}

func (tenantApproval) TableName() string { return "projects" }

func TestCheckboxColumnsRespectThePanelsWriteScopeEvenWhenAResourceSharesItsReads(t *testing.T) {
	var reviewed []int64
	custom := tables.NewCheckboxColumn("reviewed").State(false).UpdateStateUsing(func(ctx *filament.Context, _ bool) error {
		record, err := ctx.Subject[tenantApproval]()
		if err != nil {
			return err
		}
		reviewed = append(reviewed, record.ID)

		return nil
	})
	projects := filament.NewResource[tenantApproval]().Slug("projects").Table(tables.NewTable().Columns(tables.NewCheckboxColumn("active")))
	catalogue := filament.NewResource[tenantApproval]().Slug("catalogue").ScopeToTenant(false).
		Table(tables.NewTable().Columns(tables.NewCheckboxColumn("active"), custom))
	shared := filament.NewResource[project]().Slug("shared").ScopeToTenant(false).Table(tables.NewTable().Columns(tables.NewCheckboxColumn("active")))
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Resources(projects, catalogue, shared).Pages(filament.NewPage("projects").Content(filament.NewSchema(projects.GetTable(), catalogue.GetTable(), shared.GetTable())))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	tenants := seedTenants(t, client)
	for _, row := range tenants.Projects {
		if err := db.Table("projects").Insert(client.Context(), db.Values{
			"id": row["id"], "organization_id": row["organization_id"], "name": "Travel", "status": "open", "budget": 0, "active": false,
		}); err != nil {
			t.Fatal(err)
		}
	}
	save := func(table, name string, value bool) map[string]any {
		return call(table, "updateTableColumnState", map[string]any{"key": "12", "column": name, "input": value}, nil)
	}
	read := call("catalogue", "getRecords", nil, nil)
	north := client.Get("/app/north/projects").AssertOK().Prop[string]("page.methodsUrl")
	south := client.Get("/app/south/projects").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(north, read).AssertOK().AssertJSONPath("result.records.1.key", "12").
		AssertJSONPath("result.records.1.cells.0.props.disabled", true).AssertJSONPath("result.records.1.cells.1.props.disabled", true)
	client.PostJSON(north, save("projects", "active", true)).AssertNotFound()
	client.PostJSON(north, save("catalogue", "active", true)).AssertNotFound()
	client.PostJSON(north, save("catalogue", "reviewed", true)).AssertNotFound()
	client.AssertDatabaseHas("projects", db.Values{"id": 12, "active": false})
	client.PostJSON(south, read).AssertOK().AssertJSONPath("result.records.1.cells.0.props.disabled", false)
	client.PostJSON(south, save("catalogue", "reviewed", true)).AssertOK()
	client.PostJSON(south, save("catalogue", "active", true)).AssertOK().AssertJSONPath("result.record.cells.0.props.state", true)
	client.PostJSON(north, save("shared", "active", false)).AssertOK().AssertJSONPath("result.record.cells.0.props.disabled", false)
	client.AssertDatabaseHas("projects", db.Values{"id": 12, "active": false})
	if diff := gocmp.Diff([]int64{12}, reviewed); diff != "" {
		t.Fatalf("custom saves (-want +got):\n%s", diff)
	}
}
