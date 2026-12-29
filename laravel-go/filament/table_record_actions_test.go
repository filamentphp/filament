package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/model"
)

func TestTableRecordActionsRecheckTheRegisteredListPageAndPoliciesAgainstTheFreshModel(t *testing.T) {
	allowed := true
	inspect := actions.NewAction("inspect").AuthorizeUsing(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		if err != nil {
			return err
		}

		return auth.Allow(record.Budget > 20)
	}).Action(filament.NewWriteMethod(func(ctx *filament.Context, arguments map[string]any) ([]any, error) {
		record, err := ctx.Subject[project]()
		if err != nil {
			return nil, err
		}

		return []any{record.Name, record.OrganizationID, arguments}, nil
	}))
	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", 7)
		}).AuthorizeResourceUsing(func(context.Context) error { return auth.Allow(allowed) }).
		AuthorizeRecordUsing(func(_ context.Context, record *project) error { return auth.Allow(record.Status != "closed") }).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name").Sortable(true).Searchable(true).SearchableIsIndividual(true), tables.NewTextColumn("status")).
			Filters([]filament.ListFilter{filters.NewTextFilter("status")}).Paginated(2).
			RecordActions(inspect).RecordAction(func(ctx *filament.Context) (string, error) {
			record, err := ctx.Subject[project]()
			if err != nil || !record.Active {
				return "", err
			}

			return "inspect", nil
		})).Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true)})
	const component = "projects:active"
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(
		filament.NewPage("edit").Content(filament.NewSchema(projects.GetTableForList("active"))),
	))
	data, err := os.ReadFile("../../conformance/reads.json")
	if err != nil {
		t.Fatal(err)
	}
	var fixture struct{ Projects []db.Values }
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("projects").Insert(client.Context(), fixture.Projects...); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call(component, "getRecords", nil, nil)).AssertOK().
		AssertJSONPath("result.records.0.recordAction", component+".recordActions-31.inspect").
		AssertJSONMissingPath("result.records.1.recordActions")
	run := func(key string, selection map[string]any) map[string]any {
		request := call(fmt.Sprintf("%s.recordActions-%x.inspect", component, key), "action", map[string]any{"key": "2"}, nil)
		request["table"] = holding(map[string]any{"component": component, "key": key}, selection)

		return request
	}
	update := func(values db.Values) {
		t.Helper()
		if _, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), values); err != nil {
			t.Fatal(err)
		}
	}
	update(db.Values{"name": "New"})
	client.PostJSON(methodsURL, run("1", nil)).AssertOK().AssertJSONPath("result", []any{"New", 7, map[string]any{"key": "2"}})
	for _, key := range []string{"2", "3", "4", "5"} {
		client.PostJSON(methodsURL, run(key, nil)).AssertNotFound()
	}
	client.PostJSON(methodsURL, run("5", map[string]any{"page": 2})).AssertOK()
	client.PostJSON(methodsURL, run("8", map[string]any{"page": 4})).AssertNotFound()
	client.PostJSON(methodsURL, run("1", map[string]any{"filters": map[string]string{"status": "closed"}})).AssertNotFound()
	for _, selection := range []map[string]any{{"search": "Oak"}, {"columnSearches": map[string]string{"name": "Oak"}}} {
		client.PostJSON(methodsURL, run("1", selection)).AssertNotFound()
		client.PostJSON(methodsURL, run("5", selection)).AssertOK()
	}
	client.PostJSON(methodsURL, run("1", map[string]any{"sort": "name", "direction": "desc"})).AssertNotFound()
	update(db.Values{"budget": 10})
	client.PostJSON(methodsURL, run("1", nil)).AssertNotFound()
	update(db.Values{"budget": 60, "active": false})
	client.PostJSON(methodsURL, run("1", nil)).AssertNotFound()
	allowed = false
	client.PostJSON(methodsURL, run("5", nil)).AssertForbidden()
}

func TestTableRecordActionsCheckTheResourceBeforeFillingAQueryRowModal(t *testing.T) {
	projects := filament.NewResource[project]().Actions(actions.NewEditAction(), actions.NewViewAction()).
		Form(filament.NewSchema(forms.NewTextInput("name"))).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", 7)
		})
	edit, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	view, err := actions.Lookup(projects, "view")
	if err != nil {
		t.Fatal(err)
	}
	table := tables.NewTable().Query[project](model.Query[project]()).Columns(tables.NewTextColumn("id")).RecordActions(edit, view)
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(
		filament.NewPage("edit").Content(filament.NewSchema(table)),
	)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", OrganizationID: 7}); err != nil {
		t.Fatal(err)
	}
	open := call("table.recordActions-31.edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	open["table"] = map[string]any{"component": "table", "key": "1"}
	client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Atlas")
	open["component"] = "table.recordActions-31.view"
	client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Atlas")
	if _, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), db.Values{"organization_id": 9}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, open).AssertNotFound()
	open["component"] = "table.recordActions-31.edit"
	client.PostJSON(methodsURL, open).AssertNotFound()
}

func TestTableRecordActionModalRechecksTheCursorAndGroupBeforeSubmitting(t *testing.T) {
	var hidden, disabled, locked bool
	var attempts int
	edit := actions.NewAction("edit").Schema([]filament.Component{forms.NewTextInput("name")}).
		Before(func(*filament.Context) error { attempts++; return nil }).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
			record, err := ctx.Subject[project]()
			if err != nil {
				return nil, err
			}

			return record.Budget, model.Update(ctx, record, db.Values{"name": data["name"]})
		}))
	group := actions.NewActionGroup("more").
		Subject(filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) { return &project{ID: 1}, nil })).
		Hidden(func(*filament.Context) (bool, error) { return hidden, nil }).
		Disabled(func(*filament.Context) (bool, error) { return disabled, nil }).Actions([]filament.Component{edit})
	table := tables.NewTable().Query[project](model.Query[project]().WhereEq("active", true)).
		Columns(tables.NewTextColumn("name")).Paginated(1).PaginationMode(filament.PaginationModeCursor).
		RecordActions(group).RecordAction("edit")
	client := newPage(t, schemas.NewSection("Projects").Disabled(func(*filament.Context) (bool, error) {
		return locked, nil
	}).Schema(filament.NewSchema(table)))
	for _, record := range []project{{ID: 1, Active: true}, {ID: 2, Active: true, Budget: 70}} {
		if err := model.Create(client.Context(), &record); err != nil {
			t.Fatal(err)
		}
	}
	first := client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().JSON[map[string]any]()
	cursor := first["result"].(map[string]any)["nextCursor"]
	const target = "table.recordActions-32.more.edit"
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"cursor": cursor}, nil)).AssertOK().
		AssertJSONPath("result.records.0.recordAction", target)
	selection := map[string]any{"component": "table", "key": "2"}
	prepare := call(target, "prepareSurface", map[string]any{"surface": "modal"}, nil)
	prepare["table"] = selection
	client.PostJSON(methodsURL, prepare).AssertNotFound()
	selection["cursor"] = cursor
	client.PostJSON(methodsURL, prepare).AssertOK()
	apply := call(target, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{"name": "Revised"})}, nil)
	apply["table"] = selection
	locked = true
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.0.props.records.0.recordAction").
		AssertProp("page.schema.0.schema.0.props.records.0.recordActions.0.schema.0.props.disabled", true)
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().AssertJSONMissingPath("result.records.0.recordAction")
	client.PostJSON(methodsURL, prepare).AssertForbidden()
	client.PostJSON(methodsURL, apply).AssertForbidden()
	locked, disabled = false, true
	client.PostJSON(methodsURL, prepare).AssertForbidden()
	client.PostJSON(methodsURL, apply).AssertForbidden()
	disabled, hidden = false, true
	client.PostJSON(methodsURL, apply).AssertNotFound()
	hidden = false
	client.PostJSON(methodsURL, apply).AssertOK().AssertJSONPath("result.result", 70)
	client.AssertDatabaseHas("projects", db.Values{"id": 2, "name": "Revised"})
	if _, err := db.Table("projects").WhereEq("id", 2).Update(client.Context(), db.Values{"active": false}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, apply).AssertNotFound()
	if attempts != 1 {
		t.Fatalf("got %d attempts, want one authorized write", attempts)
	}
}

func TestTableRecordActionsUseTheCurrentTenantForQueriesAndRegisteredDeleteActions(t *testing.T) {
	projects := filament.NewResource[tenantProject]().Slug("projects").Actions(actions.NewDeleteAction())
	remove, err := actions.Lookup(projects, "delete")
	if err != nil {
		t.Fatal(err)
	}
	projects.Table(tables.NewTable().Columns(tables.NewTextColumn("id")).RecordActions(remove).RecordAction("delete"))
	inspect := actions.NewAction("inspect").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (int64, error) {
		record, err := ctx.Subject[tenantProject]()
		if err != nil {
			return 0, err
		}

		return record.ID, nil
	}))
	query := model.Query[tenantProject]().WhereEq("id", 11).Union(model.Query[tenantProject]().WhereEq("id", 12))
	standalone := tables.NewTable().Query[tenantProject](query).Columns(tables.NewTextColumn("id")).RecordActions(inspect)
	shared := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).
		Table(tables.NewTable().Columns(tables.NewTextColumn("id")).RecordActions(inspect))
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Resources(projects, shared).Pages(filament.NewPage("projects").Content(filament.NewSchema(projects.GetTable(), standalone, shared.GetTable())))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}
	run := func(table, action string) map[string]any {
		request := call(table+".recordActions-3132."+action, "action", map[string]any{"record": 11}, nil)
		request["table"] = map[string]any{"component": table, "key": "12"}

		return request
	}
	north := client.Get("/app/north/projects").AssertOK().Prop[string]("page.methodsUrl")
	south := client.Get("/app/south/projects").AssertOK().
		AssertProp("page.schema.0.props.records.0.recordAction", "projects.recordActions-3132.delete").Prop[string]("page.methodsUrl")
	client.PostJSON(north, run("table", "inspect")).AssertNotFound()
	client.PostJSON(north, run("catalogue", "inspect")).AssertOK().AssertJSONPath("result", 12)
	client.PostJSON(south, run("table", "inspect")).AssertOK().AssertJSONPath("result", 12)
	client.PostJSON(north, run("projects", "delete")).AssertNotFound()
	client.PostJSON(south, run("projects", "delete")).AssertOK().AssertJSONMissingPath("outcome")
	client.AssertDatabaseMissing("tenant_projects", db.Values{"id": 12})
	client.AssertDatabaseCount("tenant_projects", 2)
}

func TestTableRecordActionsKeepTheTenantQueryConnectionAndEagerLoads(t *testing.T) {
	archive, err := db.Open(db.Config{URL: "sqlite::memory:"}, sqlite.Driver)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = archive.Close() })
	ctx := archive.Context(t.Context())
	if err := tenancyMigration.Run(ctx); err != nil {
		t.Fatal(err)
	}
	inspect := actions.NewAction("inspect").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
		record, err := ctx.Subject[tenantProject]()
		if err != nil || record.Organization == nil {
			return "", err
		}

		return record.Organization.Slug, nil
	}))
	projects := filament.NewResource[tenantProject]().Actions(actions.NewDeleteAction(), actions.NewViewAction().Schema(filament.NewSchema(forms.NewTextInput("id"))))
	view, err := actions.Lookup(projects, "view")
	if err != nil {
		t.Fatal(err)
	}
	remove, err := actions.Lookup(projects, "delete")
	if err != nil {
		t.Fatal(err)
	}
	query := model.Query[tenantProject]().On(archive).With("organization").WhereRaw("tenant_projects.id = 12 or tenant_projects.id = 11").
		Join("organizations as sponsors", "sponsors.id", "=", "sponsor_id")
	sponsored := filters.NewFilter("sponsored").Query[tenantProject](func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
		return query.WhereEq("sponsors.slug", "south")
	})
	table := tables.NewTable().Query[tenantProject](query).Columns(tables.NewTextColumn("id")).
		Filters([]filament.ListFilter{sponsored}).RecordActions(inspect, remove, view)
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Resources(projects).Pages(filament.NewPage("projects").Content(filament.NewSchema(table)))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects[0]); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("organizations").Insert(ctx, tenants.Organizations...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("tenant_projects").Insert(ctx, tenants.Projects...); err != nil {
		t.Fatal(err)
	}
	url := client.Get("/app/north/projects").AssertOK().AssertPropCount("page.schema.0.props.records", 1).
		AssertProp("page.schema.0.props.records.0.key", "11").Prop[string]("page.methodsUrl")
	request := call("table.recordActions-3131.delete", "action", nil, nil)
	selection := map[string]any{"component": "table", "key": "11"}
	request["table"] = selection
	client.PostJSON(url, request).AssertNotFound()
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": 11})
	open := call("table.recordActions-3131.view", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	open["table"] = selection
	client.PostJSON(url, open).AssertNotFound()
	selection["filters"] = map[string]any{"sponsored": true}
	client.PostJSON(url, call("table", "getRecords", selection, nil)).AssertOK().AssertJSONPath("result.records.0.key", "11")
	request["component"] = "table.recordActions-3131.inspect"
	client.PostJSON(url, request).AssertOK().AssertJSONPath("result", "north")
	if _, err := db.Table("tenant_projects").WhereEq("id", 11).Update(ctx, db.Values{"sponsor_id": 3}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(url, request).AssertNotFound()
}

func TestTableRecordActionsRecoverOnlyTheAuthorizedReceiptAfterDeletion(t *testing.T) {
	allowed := true
	deletions := 0
	remove := actions.NewAction("delete").Retryable(true).RecordHandler(func(ctx context.Context, record *tenantProject) (int64, error) {
		deletions++

		return record.ID, model.Delete(ctx, record)
	}).AuthorizeResultUsing(func(_ context.Context, _ *tenantProject, _ filament.ActionRequest[struct{}]) error {
		return auth.Allow(allowed)
	})
	projects := filament.NewResource[tenantProject]().Slug("projects").Actions(remove)
	button, err := actions.Lookup(projects, "delete")
	if err != nil {
		t.Fatal(err)
	}
	projects.Table(tables.NewTable().Columns(tables.NewTextColumn("id")).Paginated(1).RecordActions(button))
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Resources(projects).Pages(filament.NewPage("projects").Content(filament.NewSchema(projects.GetTable())))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}
	run := func(key, method string) map[string]any {
		request := call(fmt.Sprintf("projects.recordActions-%x.delete", key), method, map[string]any{"requestId": "remove-11"}, nil)
		request["table"] = map[string]any{"component": "projects", "key": key}

		return request
	}
	north := client.Get("/app/north/projects").AssertOK().Prop[string]("page.methodsUrl")
	south := client.Get("/app/south/projects").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(north, run("11", "action")).AssertOK()
	client.AssertDatabaseMissing("tenant_projects", db.Values{"id": 11})
	read := run("11", "actionResult")
	client.PostJSON(north, read).AssertOK().AssertJSONPath("result.id", "remove-11").AssertJSONPath("result.outcome", "success")
	client.PostJSON(north, run("11", "action")).AssertNotFound()
	client.PostJSON(north, run("13", "actionResult")).AssertNotFound()
	client.PostJSON(south, read).AssertNotFound()
	allowed = false
	client.PostJSON(north, read).AssertForbidden()
	allowed = true
	other := client.ActingAs(&tenantMember{ID: 8, Memberships: []int64{1}})
	other.PostJSON(other.Get("/app/north/projects").AssertOK().Prop[string]("page.methodsUrl"), read).AssertNotFound()
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects[0]); err != nil {
		t.Fatal(err)
	}
	read["table"].(map[string]any)["page"] = 2
	client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}}).PostJSON(north, read).AssertNotFound()
	if deletions != 1 {
		t.Fatalf("got %d deletions, want one", deletions)
	}
}

func TestTableRecordActionSettingsApplyOnlyToTheirOwnPlacementsAndCanBeReset(t *testing.T) {
	var modified, targeted int
	edit := actions.NewAction("edit").Button().URL("/edit")
	group := actions.NewActionGroup("more").Actions([]filament.Component{actions.NewAction("view").URL("/view")})
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: "é.7", Attributes: map[string]any{"name": "Oak"}}}, nil
		}).RecordActions(actions.NewAction("old")).
		RecordActionsPosition(func(*filament.Context) (filament.RecordActionsPosition, error) {
			return filament.RecordActionsPositionAfterCells, nil
		}).RecordActionsAlignment(filament.AlignmentBetween).
		RecordActionsColumnLabel(func(*filament.Context) (filament.HTMLString, error) { return "<b>Actions</b>", nil }).
		ModifyUngroupedRecordActionsUsing(func(action *actions.Action) {
			modified++
			action.Label("Change")
		}).RecordActions(edit, group).WithoutModifyUngroupedRecordActionsUsing().
		PushRecordActions(actions.NewAction("help").URL("/help")).RecordURL("/projects").
		RecordAction(func(*filament.Context) (string, error) {
			targeted++

			return "view", nil
		})
	client := newPage(t, table, edit)
	client.Get(editPage).AssertOK().AssertProp("page.schema.1.props.label", "Edit").
		AssertProp("page.schema.0.props.recordActionsPosition", "after_cells").
		AssertProp("page.schema.0.props.recordActionsAlignment", "between").
		AssertProp("page.schema.0.props.recordActionsColumnLabel.html", "<b>Actions</b>").
		AssertProp("page.schema.0.props.records.0.recordActions.0.props.label", "Change").
		AssertProp("page.schema.0.props.records.0.recordActions.0.props.trigger", "button").
		AssertProp("page.schema.0.props.records.0.recordActions.0.props.size", "sm").
		AssertProp("page.schema.0.props.records.0.recordActions.1.schema.0.props.label", "View").
		AssertProp("page.schema.0.props.records.0.recordActions.2.props.label", "Help").
		AssertPropMissing("page.schema.0.props.records.0.recordAction")
	if modified != 1 || targeted != 0 {
		t.Fatalf("got %d customizations and %d target resolutions, want one and zero", modified, targeted)
	}
	table.WithoutRecordURL().WithoutRecordActionsPosition().WithoutRecordActionsAlignment().WithoutRecordActionsColumnLabel()
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONPath("result.records.0.recordAction", "table.recordActions-c3a92e37.more.view").
		AssertJSONPath("result.recordActionsPosition", "after_columns").
		AssertJSONMissingPath("result.recordActionsAlignment").AssertJSONMissingPath("result.recordActionsColumnLabel")
	table.WithoutRecordAction()
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().AssertJSONMissingPath("result.records.0.recordAction")
	table.RecordActions()
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONMissingPath("result.records.0.recordActions").AssertJSONMissingPath("result.recordActionsPosition")
}

func TestTableRecordActionExpressionsResolveOnlyOnTheServer(t *testing.T) {
	editing := filament.State("mode").Is("edit")
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: 1, Attributes: map[string]any{"name": "Oak"}}}, nil
		}).RecordActions(actions.NewAction("edit").URL("/edit")).
		RecordAction(filament.When(editing, "edit", "")).
		RecordActionsColumnLabel(filament.When(editing, "Edit project", "Actions")).
		RecordActionsAlignment(filament.When(editing, filament.AlignmentStart, filament.AlignmentEnd))
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewTextInput("mode"), table}))
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.1.expressions").
		AssertPropMissing("page.schema.0.schema.1.props.records.0.recordAction").
		AssertProp("page.schema.0.schema.1.props.recordActionsColumnLabel", "Actions").
		AssertProp("page.schema.0.schema.1.props.recordActionsAlignment", "end")
	client.PostJSON(methodsURL, call("form.table", "getRecords", map[string]any{}, map[string]any{"mode": "edit"})).AssertOK().
		AssertJSONPath("result.records.0.recordAction", "form.table.recordActions-31.edit").
		AssertJSONPath("result.recordActionsColumnLabel", "Edit project").
		AssertJSONPath("result.recordActionsAlignment", "start")
}

func TestTableRecordActionsKeepTargetsOnlyForGuardsTheBrowserCanUndo(t *testing.T) {
	var denied, hidden, disabled bool
	inspect := actions.NewAction("inspect").Disabled(filament.State("mode").Is("locked")).
		Hidden(func(*filament.Context) (bool, error) { return hidden, nil }).
		AuthorizeUsing(func(*filament.Context) error { return auth.Allow(!denied) }).
		Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) { return ctx.String("mode"), nil }))
	group := actions.NewActionGroup("more").Hidden(filament.State("mode").Is("hidden")).
		Disabled(func(*filament.Context) (bool, error) { return disabled, nil }).Actions(filament.NewSchema(inspect))
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: 1, Attributes: map[string]any{"name": "Oak"}}}, nil
		}).RecordActions(group).RecordAction("inspect")
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(forms.NewTextInput("mode"), table)))
	const target = "form.table.recordActions-31.more.inspect"
	for _, mode := range []string{"hidden", "locked", "enabled"} {
		draft := map[string]any{"mode": mode}
		client.PostJSON(methodsURL, call("form.table", "getRecords", nil, draft)).AssertOK().AssertJSONPath("result.records.0.recordAction", target)
		request := call(target, "action", nil, draft)
		request["form"] = "form"
		request["table"] = map[string]any{"component": "form.table", "key": "1"}
		client.PostJSON(methodsURL, request).AssertStatus(map[string]int{"hidden": 404, "locked": 403, "enabled": 200}[mode])
	}
	for _, flag := range []*bool{&denied, &hidden, &disabled} {
		*flag = true
		client.PostJSON(methodsURL, call("form.table", "getRecords", nil, map[string]any{"mode": "locked"})).AssertOK().
			AssertJSONMissingPath("result.records.0.recordAction")
		*flag = false
	}
}

func TestTableRecordActionsKeepTheirNestedStatePathAndInheritedDisabledState(t *testing.T) {
	for _, disabledForm := range []bool{true, false} {
		inspect := actions.NewAction("inspect").URL("/inspect").Label(func(ctx *filament.Context) (string, error) {
			return ctx.String("title"), nil
		})
		table := tables.NewTable().Columns(tables.NewTextColumn("name")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: "p7", Attributes: map[string]any{"name": "Oak"}}}, nil
			}).RecordActions(inspect).RecordAction("inspect")
		section := schemas.NewSection("Details").Key("details").StatePath("details").Disabled(!disabledForm).
			Schema(filament.NewSchema(forms.NewTextInput("title").Default("Inspect"), table))
		client := newPage(t, forms.NewForm("edit").Disabled(disabledForm).Schema(filament.NewSchema(section)))
		request := call("edit.details.table", "getRecords", map[string]any{}, map[string]any{"details": map[string]any{"title": "Inspect"}})
		request["form"] = "edit"
		client.PostJSON(methodsURL, request).AssertOK().
			AssertJSONPath("result.records.0.recordActions.0.props.label", "Inspect").
			AssertJSONPath("result.records.0.recordActions.0.props.disabled", true).
			AssertJSONMissingPath("result.records.0.recordAction")
	}
}

func TestTableRecordActionsRefreshTheirEnclosingOrSiblingForm(t *testing.T) {
	table := func(action *actions.Action) *filament.Table {
		return tables.NewTable().Columns(tables.NewTextColumn("name")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: "p7", Attributes: map[string]any{"name": "Oak"}}}, nil
			}).RecordActions(action)
	}
	editor := manualEditor(&manualProject{ID: "one"}).SubmitUsing(func(*filament.Context, manualProject) error { return nil }).
		Schema(filament.NewSchema(forms.NewTextInput("headline"), table(actions.NewAction("refresh").Refresh())))
	client := newPage(t, table(actions.NewAction("refresh").RefreshForm("form")), editor)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.records.0.recordActions.0.props.refreshForm.form", "form").
		AssertProp("page.schema.1.schema.1.props.records.0.recordActions.0.props.refreshForm.form", true)
}

func TestTableRecordActionsInAFormUseTheCurrentDraftAndNeverTreatArgumentsAsRowMetadata(t *testing.T) {
	var removed bool
	choose := actions.NewAction("choose").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		record, err := ctx.Subject[filament.Record]()
		if err != nil {
			return nil, err
		}
		ctx.Set("selected", record.Attributes["name"])
		removed = true

		return record.Key, filament.NewNotification().Title("Selected").Success().Send(ctx.Request())
	}))
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).RecordActions(choose).
		Records(func(ctx *filament.Context, _ filament.ListOptions) ([]filament.Record, error) {
			if removed {
				return nil, nil
			}

			return []filament.Record{{Key: 0, Attributes: map[string]any{"name": ctx.String("draft")}}}, nil
		})
	client := newPage(t, forms.NewForm("edit").Schema([]filament.Component{forms.NewTextInput("draft"), forms.NewTextInput("selected"), table}))
	selection := map[string]any{"component": "edit.table", "key": "0"}
	request := call("edit.table.recordActions-30.choose", "action", map[string]any{"table": selection}, map[string]any{"draft": "Pine"})
	request["form"] = "edit"
	client.PostJSON(methodsURL, request).AssertNotFound()
	request["table"] = map[string]any{"component": "edit.table"}
	client.PostJSON(methodsURL, request).AssertNotFound()
	request["table"] = selection
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", 0).
		AssertJSONPath("state.selected", "Pine").AssertJSONPath("notifications.0.title", "Selected")
	client.PostJSON(methodsURL, request).AssertNotFound()
}
