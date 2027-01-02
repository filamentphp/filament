package filament_test

import (
	"context"
	"errors"
	"fmt"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

func TestIndependentActionsRunWithoutPublishingAResourceOrAction(t *testing.T) {
	client := newClient(t).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	schema := filament.NewSchema(forms.NewTextInput("name").Required(true))
	create := actions.NewCreateAction().Schema(schema)
	member, err := create.RunRecord[linkMember](ctx, map[string]any{"name": "Ada", "allowed": true})
	if err != nil || member.Name != "Ada" || member.Allowed {
		t.Fatalf("got %+v, %v, want only the declared name", member, err)
	}
	edit := actions.NewEditAction().Record[linkMember](func(*filament.Context) (*linkMember, error) { return member, nil }).Schema(schema)
	if _, err := edit.RunRecord[linkMember](ctx, map[string]any{"name": "Grace"}); err != nil {
		t.Fatal(err)
	}
	fresh, err := actions.NewViewAction().Record[linkMember](member).RunRecord[linkMember](ctx)
	if err != nil || fresh.Name != "Grace" {
		t.Fatalf("got %+v, %v, want the updated member", fresh, err)
	}
	denial := auth.Deny("Read only")
	remove := actions.NewDeleteAction().Record[linkMember](member).AuthorizeUsing(func(*filament.Context) error { return denial })
	if _, err := remove.RunRecord[linkMember](ctx); !errors.Is(err, denial) {
		t.Fatalf("got %v, want the action denial", err)
	}
	client.AssertDatabaseCount("link_members", 1)
	if _, err := actions.NewDeleteAction().Record[linkMember](member).RunRecord[linkMember](ctx); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseCount("link_members", 0)
}

func TestIndependentActionsRecheckMembershipAndAuthorizeEachLink(t *testing.T) {
	client := newClient(t).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	team := &linkTeam{ID: 7}
	if err := model.Create(ctx, team); err != nil {
		t.Fatal(err)
	}
	schema := filament.NewSchema(forms.NewTextInput("name"))
	resolutions := 0
	owner := func(*filament.Context) (*linkTeam, error) {
		resolutions++

		return team, nil
	}
	member, err := actions.NewCreateAction().Relationship[linkTeam]("Reports", owner).Schema(schema).
		RunRecord[linkMember](ctx, map[string]any{"name": "Ada"})
	if err != nil || member.TeamID == nil || *member.TeamID != team.ID {
		t.Fatalf("got %+v, %v, want a new team member", member, err)
	}
	if resolutions != 1 {
		t.Fatalf("got %d owner resolutions, want one", resolutions)
	}
	if _, err := actions.NewEditAction().Record[linkMember](member).Relationship[linkTeam]("Reports", team).Schema(schema).
		RunRecord[linkMember](ctx, map[string]any{"name": "Grace"}); err != nil {
		t.Fatal(err)
	}
	remove := actions.NewDeleteAction().Record[linkMember](member).Relationship[linkTeam]("Reports", team)
	if err := model.Update(ctx, member, db.Values{"team_id": 12}); err != nil {
		t.Fatal(err)
	}
	_, err = remove.RunRecord[linkMember](ctx)
	assertStatus(t, err, 404)
	client.AssertDatabaseHas("link_members", db.Values{"name": "Grace", "team_id": 12})
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").Record(owner).AuthorizeOptionUsing(canLinkMember)
	input := map[string]any{"recordId": fmt.Sprint(member.ID)}
	if _, err := attach.RunRecord[linkTeam](ctx, input); err == nil {
		t.Fatal("attached a denied member")
	}
	if err := model.Update(ctx, member, db.Values{"allowed": true}); err != nil {
		t.Fatal(err)
	}
	if _, err := attach.RunRecord[linkTeam](ctx, input); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseCount("team_links", 1)
	detach := actions.NewDetachAction().Relationship[linkTeam, linkMember]("Members", "name").Record(team).AuthorizeOptionUsing(canLinkMember)
	if _, err := detach.RunRecord[linkTeam](ctx, input); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseCount("team_links", 0).AssertDatabaseCount("link_members", 1)
}

func TestIndependentRelatedActionsRequireASelectedChildEvenOnASelfLinkedPage(t *testing.T) {
	member := &linkMember{ID: 1, Name: "Ada"}
	implicit := actions.NewDeleteAction().Key("implicit").Relationship[linkMember]("Peers", member)
	selected := actions.NewDeleteAction().Key("selected").Relationship[linkMember]("Peers", member).Record[linkMember](member)
	members := filament.NewResource[linkMember]().Slug("members").Form(filament.NewSchema(forms.NewTextInput("name"))).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).RecordActions(implicit)).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/"),
			"edit":  filament.NewEditRecord("/{record}/edit").HeaderActions(implicit, selected),
		})
	client := newClient(t, filament.NewPanel("admin").Resources(members)).ActingAs(&projectUser{ID: 1})
	if err := model.Create(client.Context(), member); err != nil {
		t.Fatal(err)
	}
	if err := model.AttachTo(client.Context(), member, "peers", member.ID); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/members/1/edit"
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.hidden", true).AssertProp("page.headerActions.1.props.surface", "modal")
	client.PostJSON(path, call("headerActions.implicit", "action", nil, nil)).AssertOK().AssertJSONPath("outcome", "failure")
	client.AssertDatabaseCount("link_members", 1)
	client.PostJSON("/admin/members", call("members", "getRecords", nil, nil)).AssertOK().AssertJSONPath("result.records.0.recordActions.0.props.surface", "modal")
}

func TestIndependentRelatedCreatesOnlyLinkTheRecordInsertedByUsing(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin")).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	team := &linkTeam{ID: 7}
	if err := model.Create(ctx, team); err != nil {
		t.Fatal(err)
	}
	existing := &linkMember{ID: 42, Name: "Existing"}
	if err := model.Create(ctx, existing); err != nil {
		t.Fatal(err)
	}
	create := actions.NewCreateAction().Relationship[linkTeam]("Members", team).
		Schema(filament.NewSchema(forms.NewTextInput("name"))).
		Using(func(ctx *filament.Context, member *linkMember) error {
			if err := model.Create(ctx, member); err != nil {
				return err
			}
			if member.Name == "Substitute" {
				*member = *existing
			}

			return nil
		})
	member, err := create.RunRecord[linkMember](ctx, map[string]any{"name": "Ada"})
	if err != nil || member.Name != "Ada" {
		t.Fatalf("got %+v, %v, want the new member", member, err)
	}
	if _, err := create.RunRecord[linkMember](ctx, map[string]any{"name": "Substitute"}); !errors.Is(err, filament.ErrActionFailed) {
		t.Fatalf("got %v, want a rejected substitution", err)
	}
	client.AssertDatabaseCount("link_members", 2).AssertDatabaseCount("team_links", 1)
	if linked, err := model.Related[linkMember](team, "members").Sole(ctx); err != nil || linked.ID != member.ID {
		t.Fatalf("got %+v, %v, want only the newly inserted member", linked, err)
	}
}

func TestIndependentRecordActionsUseTheTableQueryAndCurrentAccess(t *testing.T) {
	edit := actions.NewEditAction().Schema(filament.NewSchema(forms.NewTextInput("name"))).AuthorizeUsing(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		if err != nil {
			return err
		}

		return auth.Allow(record.Status == "draft")
	})
	table := tables.NewTable().Query[project](model.Query[project]().WhereEq("organization_id", 7)).
		Columns(tables.NewTextColumn("name")).RecordActions(edit).RecordAction("edit")
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	record := &project{ID: 1, Name: "Atlas", Status: "draft", OrganizationID: 7}
	if err := model.Create(client.Context(), record); err != nil {
		t.Fatal(err)
	}
	const key = "table.recordActions-31.edit"
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().AssertJSONPath("result.records.0.recordAction", key)
	open := call(key, "prepareSurface", map[string]any{"surface": "modal"}, nil)
	open["table"] = map[string]any{"component": "table", "key": "1"}
	baseline := editActionBaseline(t, client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Atlas"))
	save := saveEditAction(key, baseline, map[string]any{"name": "Revised"})
	save["table"] = open["table"]
	client.PostJSON(methodsURL, save).AssertOK().AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("projects", db.Values{"name": "Revised"})
	for _, change := range []db.Values{{"status": "closed"}, {"status": "draft", "organization_id": 8}} {
		if err := model.Update(client.Context(), record, change); err != nil {
			t.Fatal(err)
		}
		client.PostJSON(methodsURL, open).AssertNotFound()
	}
}

func TestIndependentRowEditsRecheckTheQueryWithTheTableOwnerUnderLock(t *testing.T) {
	team := &linkTeam{ID: 7}
	owner := filament.NewSubject[linkTeam]().ResolveUsing(func(*filament.Context) (*linkTeam, error) { return team, nil })
	denyLocked := false
	table := tables.NewTable().Subject(owner).Query[linkMember](func(ctx *filament.Context) (*model.Builder[linkMember], error) {
		current, err := ctx.Subject[linkTeam]()
		if err != nil {
			return nil, err
		}
		if current == nil {
			return nil, errors.New("missing table owner")
		}
		query := model.Query[linkMember]().WhereEq("team_id", current.ID)
		if denyLocked && db.InTransaction(ctx) {
			query = query.WhereEq("allowed", true)
		}

		return query, nil
	}).Columns(tables.NewTextColumn("name")).RecordActions(actions.NewEditAction().Schema(filament.NewSchema(forms.NewTextInput("name")))).RecordAction("edit")
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	if err := model.Create(client.Context(), &linkMember{ID: 1, Name: "Ada", TeamID: &team.ID}); err != nil {
		t.Fatal(err)
	}
	const key = "table.recordActions-31.edit"
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().AssertJSONPath("result.records.0.recordAction", key)
	open := call(key, "prepareSurface", map[string]any{"surface": "modal"}, nil)
	open["table"] = map[string]any{"component": "table", "key": "1"}
	baseline := editActionBaseline(t, client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Ada"))
	save := saveEditAction(key, baseline, map[string]any{"name": "Grace"})
	save["table"] = open["table"]
	denyLocked = true
	client.PostJSON(methodsURL, save).AssertNotFound()
	client.AssertDatabaseHas("link_members", db.Values{"id": 1, "name": "Ada"})
	denyLocked = false
	client.PostJSON(methodsURL, save).AssertOK().AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("link_members", db.Values{"id": 1, "name": "Grace"})
}

func TestTableRowsOverrideExplicitRecordsOnIndependentAndRegisteredActions(t *testing.T) {
	schema := filament.NewSchema(forms.NewTextInput("name"))
	projects := filament.NewResource[project]().Form(schema).Actions(actions.NewEditAction())
	edit, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	other := &project{ID: 2, Name: "Other", Active: true}
	table := tables.NewTable().Query[project](model.Query[project]().WhereEq("active", true)).Columns(tables.NewTextColumn("name")).RecordActions(
		edit.Record[project](other), actions.NewEditAction().Key("local").Record[project](other).Schema(schema),
	)
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(
		filament.NewPage("edit").Content(filament.NewSchema(table)),
	)).ActingAs(&projectUser{ID: 7})
	for _, record := range []*project{{ID: 1, Name: "Selected", Active: true}, other} {
		if err := model.Create(client.Context(), record); err != nil {
			t.Fatal(err)
		}
	}
	var requests []map[string]any
	for _, name := range []string{"local", "edit"} {
		open := call("table.recordActions-31."+name, "prepareSurface", map[string]any{"surface": "modal"}, nil)
		open["table"] = map[string]any{"component": "table", "key": "1"}
		client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Selected")
		requests = append(requests, open)
	}
	if _, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), db.Values{"active": false}); err != nil {
		t.Fatal(err)
	}
	for _, open := range requests {
		client.PostJSON(methodsURL, open).AssertNotFound()
	}
}

func TestIndependentPageFormsReuseNoRegistryAndLinkToOtherPages(t *testing.T) {
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).RecordActions(actions.NewEditAction())).
		Actions(actions.NewCreateAction().Key("duplicate"))
	duplicate, err := actions.Lookup(projects, "duplicate")
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{
		"index":  filament.NewListRecords("/").HeaderActions(actions.NewCreateAction(), duplicate),
		"create": filament.NewCreateRecord("/new"),
		"view":   filament.NewResourcePage("/{record}").HeaderActions(actions.NewEditAction(), actions.NewDeleteAction()),
		"edit": filament.NewEditRecord("/{record}/edit").HeaderActions(actions.NewViewAction(), actions.NewCreateAction().URL("/custom"),
			actions.NewDeleteAction().SuccessRedirectURL("/archive")),
	})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 1})
	const index = "/app/projects"
	const create = index + "/new"
	page := client.Get(index).AssertOK()
	root := page.Request.Root()
	page.AssertProp("page.headerActions.0.props.url", root+create).AssertPropMissing("page.headerActions.0.props.surface").
		AssertProp("page.headerActions.1.props.surface", "modal")
	request := call("create", "submit", nil, map[string]any{"name": "Atlas"})
	client.PostJSON(create, call("create", "submit", map[string]any{"requestId": "new-project"}, map[string]any{"name": "Atlas"})).AssertStatus(409)
	created := client.PostJSON(create, request).AssertOK()
	// Other databases don't reset their key sequences between tests.
	record, err := model.Query[project]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	view := fmt.Sprintf("%s/%d", index, record.ID)
	edit := view + "/edit"
	created.AssertJSONPath("actionSuccess.redirectUrl", root+edit)
	client.AssertDatabaseCount("projects", 1)
	client.PostJSON(index, call("projects", "getRecords", nil, nil)).AssertOK().AssertJSONPath("result.records.0.recordActions.0.props.url", root+edit)
	client.Get(view).AssertOK().AssertProp("page.headerActions.0.props.url", root+edit).
		AssertPropMissing("page.headerActions.0.props.surface").AssertProp("page.headerActions.1.props.successRedirectUrl", index)
	baseline := client.Get(edit).AssertOK().AssertProp("page.headerActions.0.props.url", root+view).
		AssertProp("page.headerActions.1.props.url", "/custom").AssertProp("page.headerActions.2.props.successRedirectUrl", "/archive").
		Prop[string]("page.schema.0.props.editBaseline")
	save := call("edit", "submit", nil, map[string]any{"name": "Revised"})
	save["editBaseline"] = baseline
	client.PostJSON(edit, save).AssertOK().AssertJSONPath("submitted.state.name", "Revised")
	for _, name := range []string{"create", "edit"} {
		if _, err := actions.Lookup(projects, name); err == nil {
			t.Fatalf("published page action %q", name)
		}
	}
	projects.AuthorizeCreateUsing(func(context.Context) error { return auth.Allow(false) }).
		AuthorizeEditUsing(func(context.Context, *project) error { return auth.Allow(false) })
	client.PostJSON(create, request).AssertForbidden()
	client.GetJSON(edit).AssertForbidden()
}

func TestIndependentActionsOnlyLinkToAccessibleResourcePages(t *testing.T) {
	pageAllowed, actionAllowed := false, true
	access := func(*filament.Context) error { return auth.Allow(pageAllowed) }
	create := actions.NewCreateAction().AuthorizeUsing(func(*filament.Context) error { return auth.Allow(actionAllowed) })
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name"))).
		Pages(map[string]*filament.Page{
			"summary": filament.NewResourcePage("/{record}/summary").HeaderActions(
				create, actions.NewEditAction(), actions.NewViewAction(), actions.NewCreateAction().Key("custom").URL("/custom"),
			),
			"create": filament.NewCreateRecord("/new").AuthorizeAccess(access),
			"edit":   filament.NewEditRecord("/{record}/edit").AuthorizeAccess(access),
			"view":   filament.NewViewRecord("/{record}").AuthorizeAccess(access),
		})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas"}); err != nil {
		t.Fatal(err)
	}
	const path = "/app/projects/1/summary"
	page := client.Get(path).AssertOK().AssertProp("page.headerActions.3.props.url", "/custom")
	for index := range 3 {
		key := fmt.Sprintf("page.headerActions.%d", index)
		page.AssertProp(key+".hidden", true).AssertPropMissing(key + ".props.url")
	}
	pageAllowed, actionAllowed = true, false
	root := page.Request.Root() + "/app/projects"
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.hidden", true).
		AssertProp("page.headerActions.1.props.url", root+"/1/edit").AssertProp("page.headerActions.2.props.url", root+"/1")
	actionAllowed = true
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.props.url", root+"/new")
}

func TestIndependentListPageHeaderModalsReloadTheCurrentListOnlyAfterSaving(t *testing.T) {
	record := &project{ID: 1}
	create := actions.NewCreateAction()
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name"))).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).HeaderActions(create).RecordActions(actions.NewEditAction())).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").HeaderActions(create, actions.NewEditAction().Record[project](record),
				actions.NewCreateAction().Key("stay").WithoutSuccessRedirectURL(), actions.NewCreateAction().Key("custom").SuccessRedirectURL("/done")),
		})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 1})
	const path = "/app/projects?tab=active&search=New%20York"
	page := client.Get(path).AssertOK()
	current := page.Request.Root() + path
	for _, test := range []struct {
		key, redirect string
		another       bool
	}{
		{"headerActions.create", current, false},
		{"headerActions.create", "", true},
		{"headerActions.stay", "", false},
		{"headerActions.custom", "/done", false},
		{"projects.headerActions.create", "", false},
	} {
		request := call("form", "submit", map[string]any{"another": test.another}, map[string]any{"name": "New York"})
		response := client.PostJSON(path, call(test.key, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)).AssertOK().
			AssertJSONPath("result.completion.close", true)
		if test.redirect != "" {
			response.AssertJSONPath("result.actionSuccess.redirectUrl", test.redirect)
		} else {
			response.AssertJSONMissingPath("result.actionSuccess.redirectUrl")
		}
	}
	// Other databases don't reset their key sequences between tests.
	first, err := model.Query[project]().OrderBy("id").First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	record.ID = first.ID
	key := fmt.Sprint(first.ID)
	const header = "headerActions.edit"
	baseline := editActionBaseline(t, client.PostJSON(path, call(header, "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK())
	client.PostJSON(path, saveEditAction(header, baseline, map[string]any{"name": "Updated"})).AssertOK().AssertJSONPath("result.actionSuccess.redirectUrl", current)
	row := fmt.Sprintf("projects.recordActions-%x.edit", key)
	open := call(row, "prepareSurface", map[string]any{"surface": "modal"}, nil)
	open["table"] = map[string]any{"component": "projects", "key": key}
	baseline = editActionBaseline(t, client.PostJSON(path, open).AssertOK())
	save := saveEditAction(row, baseline, map[string]any{"name": "Revised"})
	save["table"] = open["table"]
	client.PostJSON(path, save).AssertOK().AssertJSONPath("result.completion.close", true).AssertJSONMissingPath("result.actionSuccess.redirectUrl")
	client.AssertDatabaseHas("projects", db.Values{"id": first.ID, "name": "Revised"})
}

func TestIndependentActionsKeepExplicitRecordsAndRedirectOnlyForThePageHeaderRecord(t *testing.T) {
	other := &project{ID: 2, Name: "Other"}
	resolve := func(*filament.Context) (*project, error) { return other, nil }
	projects := filament.NewResource[project]().Pages(map[string]*filament.Page{
		"view": filament.NewResourcePage("/{record}").
			HeaderActions(actions.NewDeleteAction().Record[project](resolve)).
			Content(filament.NewSchema(actions.NewDeleteAction(), actions.NewEditAction().Record[project](other).
				Schema(filament.NewSchema(forms.NewTextInput("name"))).GetForm())),
	})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 1})
	for _, record := range []*project{{ID: 1, Name: "Page"}, other} {
		if err := model.Create(client.Context(), record); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/app/projects/1"
	client.Get(path).AssertOK().AssertPropMissing("page.headerActions.0.props.successRedirectUrl").
		AssertPropMissing("page.schema.0.props.successRedirectUrl").AssertProp("page.schema.1.props.state.name", "Other")
	projects.AuthorizeDeleteUsing(func(context.Context, *project) error { return auth.Allow(false) })
	client.PostJSON(path, call("headerActions.delete", "action", nil, nil)).AssertNotFound()
	client.AssertDatabaseCount("projects", 2)
	projects.AuthorizeDeleteUsing(func(_ context.Context, record *project) error { return auth.Allow(record.ID == other.ID) })
	client.PostJSON(path, call("headerActions.delete", "action", nil, nil)).AssertOK()
	client.AssertDatabaseCount("projects", 1).AssertDatabaseHas("projects", db.Values{"id": 1})
}
