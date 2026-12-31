package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

func TestRelatedRecordActionsRequireCurrentMembershipOfTheSelectedParent(t *testing.T) {
	data, err := os.ReadFile("../../conformance/related-record-actions.json")
	if err != nil {
		t.Fatal(err)
	}
	var example struct {
		Parent, OtherParent    int64
		Create, Edit, Rejected map[string]any
		Relationships          []string
	}
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}
	for _, name := range example.Relationships {
		t.Run(name, func(t *testing.T) {
			teams := filament.NewResource[linkTeam]()
			create := actions.NewCreateAction()
			edit := actions.NewEditAction()
			remove := actions.NewDeleteAction()
			members := filament.NewResource[linkMember]().Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).
				Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
				ReadIdentifierUsing(func(_ context.Context, member *linkMember) (string, error) { return member.Name, nil }).
				Actions(create, edit, remove).
				ParentResource(teams.AsParent().Relationship(name))
			client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
			ctx := client.Context()
			if err := db.Table("link_teams").Insert(ctx, db.Values{"id": example.Parent}, db.Values{"id": example.OtherParent}); err != nil {
				t.Fatal(err)
			}
			team := &linkTeam{ID: example.Parent}
			bound := create.ForParent(team.ID)
			_, err := create.RunCreate(ctx, members, example.Create)
			assertStatus(t, err, 404)
			member, err := bound.RunCreate(ctx, members, example.Create)
			if err != nil {
				t.Fatal(err)
			}
			if found, err := model.Related[linkMember](team, name).Sole(ctx); err != nil || found.ID != member.ID || found.Name != example.Create["name"] {
				t.Fatalf("got %+v, %v, want the newly created member", found, err)
			}
			_, err = edit.ForParent(example.OtherParent).RunEdit(ctx, members, member.ID, example.Rejected)
			assertStatus(t, err, 404)
			_, err = remove.ForParent(example.OtherParent).Run(ctx, members, member.ID)
			assertStatus(t, err, 404)
			read, err := members.Find(ctx, member.ID)
			if err != nil || read == nil || read.ReadIdentifier == "" {
				t.Fatalf("got %+v, %v, want a readable member with a version", read, err)
			}
			if _, err := edit.ForParent(team.ID).RunEditWithReadIdentifier(ctx, members, member.ID, example.Edit, read.ReadIdentifier); err != nil {
				t.Fatal(err)
			}
			if _, err := edit.ForParent(team.ID).RunEditWithReadIdentifier(ctx, members, member.ID, example.Rejected, read.ReadIdentifier); !errors.Is(err, filament.ErrStaleRecord) {
				t.Fatalf("got %v, want a stale read", err)
			}
			_, err = edit.ForParent(example.OtherParent).RunEditWithReadIdentifier(ctx, members, member.ID, example.Rejected, read.ReadIdentifier)
			assertStatus(t, err, 404)
			_, err = remove.ForParent(example.OtherParent).RunWithReadIdentifier(ctx, members, member.ID, read.ReadIdentifier)
			assertStatus(t, err, 404)
			client.AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": example.Edit["name"]})
			if name == "members" {
				if err := model.AttachTo(ctx, &linkTeam{ID: example.OtherParent}, name, member.ID); err != nil {
					t.Fatal(err)
				}
			}
			if ok, err := remove.ForParent(team.ID).Run(ctx, members, member.ID); !ok || err != nil {
				t.Fatalf("delete: %v, %v", ok, err)
			}
			client.AssertDatabaseCount("link_members", 0)
			_, err = edit.ForParent(team.ID).RunEditWithReadIdentifier(ctx, members, member.ID, example.Rejected, read.ReadIdentifier)
			assertStatus(t, err, 404)
			moved, err := bound.RunCreate(ctx, members, example.Create)
			if err != nil {
				t.Fatal(err)
			}
			if name == "members" {
				_, err = model.DetachFrom(ctx, team, name, moved.ID)
			} else {
				err = model.Update(ctx, moved, db.Values{"team_id": example.OtherParent})
			}
			if err != nil {
				t.Fatal(err)
			}
			_, err = edit.ForParent(team.ID).RunEdit(ctx, members, moved.ID, example.Rejected)
			assertStatus(t, err, 404)
			_, err = remove.ForParent(team.ID).Run(ctx, members, moved.ID)
			assertStatus(t, err, 404)
			client.AssertDatabaseHas("link_members", db.Values{"id": moved.ID, "name": example.Create["name"]})
		})
	}
}

func TestRelatedCreatesOnTheOwnerPageRequireTheChildModel(t *testing.T) {
	team := &linkTeam{ID: 7}
	create := actions.NewCreateAction().Relationship[linkTeam]("Reports", team).Schema(filament.NewSchema(forms.NewTextInput("name")))
	panel := func() *filament.Panel {
		teams := filament.NewResource[linkTeam]().Slug("teams").Pages(map[string]*filament.Page{
			"view": filament.NewResourcePage("/{record}").HeaderActions(create),
		})

		return filament.NewPanel("admin").Resources(teams)
	}
	t.Run("missing child model", func(t *testing.T) {
		defer func() {
			if err, ok := recover().(error); !ok || !strings.Contains(err.Error(), "Model[linkMember]()") {
				t.Fatalf("got %v, want the child model in the diagnostic", err)
			}
		}()
		if err := startupError(panel()); err != nil {
			t.Fatal(err)
		}
	})
	create.Model[linkMember]()
	client := newClient(t, panel()).ActingAs(&projectUser{ID: 1})
	if err := model.Create(client.Context(), team); err != nil {
		t.Fatal(err)
	}
	url := client.Get("/admin/teams/7").AssertOK().AssertProp("page.headerActions.0.props.surface", "modal").Prop[string]("page.methodsUrl")
	client.PostJSON(url, relationshipRequest("create", "applySurface", call("form", "submit", nil, map[string]any{"name": "Ada"}))).AssertOK()
	client.AssertDatabaseHas("link_members", db.Values{"name": "Ada", "team_id": 7})
}

func TestRelatedCreatesAuthorizeTheVerifiedParentBeforeSubmitting(t *testing.T) {
	team := &linkTeam{ID: 7}
	authorize := func(ctx *filament.Context) error {
		child, err := ctx.Subject[linkMember]()
		if err != nil || child != nil {
			t.Fatalf("got %+v, %v, want a new member", child, err)
		}
		owner, err := ctx.ParentSubject[linkTeam]()
		if err != nil || owner == nil || owner == team {
			t.Fatalf("got %+v, %v, want a freshly resolved team", owner, err)
		}

		return auth.Allow(owner.ID == 7)
	}
	schema := filament.NewSchema(forms.NewTextInput("name"))
	create := actions.NewCreateAction().AuthorizeUsing(authorize)
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").ParentResource(teams.AsParent().Relationship("Reports")).
		Form(schema).Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		Actions(create).API(filament.NewAPI().Create(true))
	button, err := actions.Lookup(members, "create")
	if err != nil {
		t.Fatal(err)
	}
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("staff").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
		t.Fatal(err)
	}
	data := map[string]any{"name": "Ada"}
	standalone := actions.NewCreateAction().Schema(schema).AuthorizeUsing(authorize).Relationship[linkTeam]("Reports", team)
	if _, err := standalone.RunRecord[linkMember](ctx, data); err != nil {
		t.Fatal(err)
	}
	if _, err := create.ForParent(7).RunCreate(ctx, members, data); err != nil {
		t.Fatal(err)
	}
	_, err = create.ForParent(12).RunCreate(ctx, members, data)
	assertStatus(t, err, 403)
	client.Get("/staff/teams/7").AssertOK().AssertProp("page.headerActions.0.props.surface", "modal")
	client.Get("/staff/teams/12").AssertOK().AssertProp("page.headerActions.0.hidden", true)
	const request = `{"data":{"type":"members","attributes":{"name":"Ada"}}}`
	client.Do(writeRequest("POST", "/api/staff/teams/7/members", request)).AssertCreated()
	client.Do(writeRequest("POST", "/api/staff/teams/12/members", request)).AssertForbidden()
	client.AssertDatabaseCount("link_members", 3).AssertDatabaseMissing("link_members", db.Values{"team_id": 12})
}

func TestRelatedRecordActionsCheckEachPermissionAndKeepCustomSavesInScope(t *testing.T) {
	teams := filament.NewResource[linkTeam]()
	create := actions.NewCreateAction().
		MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			return map[string]any{"name": strings.ToUpper(data["name"].(string)), "team_id": 12}, nil
		}).Using(func(ctx *filament.Context, member *linkMember) error {
		parent, err := ctx.ParentSubject[linkTeam]()
		if err != nil || parent.ID != 7 || *member.TeamID != parent.ID {
			t.Fatalf("got %+v, %+v, %v, want the authorized owner", member, parent, err)
		}

		return model.Create(ctx, member)
	})
	edit := actions.NewEditAction().Using(func(ctx *filament.Context, member *linkMember) error {
		return model.Update(ctx, member, db.Values{"team_id": 12})
	})
	change := db.Values{"team_id": 12}
	changeMember := func(ctx *filament.Context) error {
		member, err := ctx.Subject[linkMember]()
		if err != nil {
			return err
		}
		_, err = db.Table("link_members").WhereEq("id", member.ID).Update(ctx, change)

		return err
	}
	remove := actions.NewDeleteAction().Before(changeMember)
	rename := actions.NewEditAction().Key("rename").Before(changeMember)
	members := filament.NewResource[linkMember]().ParentResource(teams.AsParent().Relationship("Reports")).Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(create, edit, remove, rename)
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
		t.Fatal(err)
	}
	data := map[string]any{"name": "Ada"}
	denied := auth.Deny("Denied")
	members.AuthorizeCreateUsing(func(context.Context) error { return denied })
	if _, err := create.ForParent(7).RunCreate(ctx, members, data); !errors.Is(err, denied) {
		t.Fatalf("got %v, want the child create denial", err)
	}
	members.AuthorizeCreateUsing(func(context.Context) error { return nil })
	member, err := create.ForParent(7).RunCreate(ctx, members, data)
	if err != nil || member.Name != "ADA" || *member.TeamID != 7 {
		t.Fatalf("got %+v, %v, want the trusted foreign key and mutated name", member, err)
	}
	_, err = edit.ForParent(7).RunEdit(ctx, members, member.ID, data)
	assertStatus(t, err, 404)
	_, err = remove.ForParent(7).Run(ctx, members, member.ID)
	assertStatus(t, err, 404)
	change = db.Values{"name": "Bea"}
	check := func(_ context.Context, member *linkMember) error {
		if member.Name == "Bea" {
			return denied
		}

		return nil
	}
	members.AuthorizeEditUsing(check).AuthorizeDeleteUsing(check)
	if _, err := rename.ForParent(7).RunEdit(ctx, members, member.ID, data); !errors.Is(err, denied) {
		t.Fatalf("got %v, want the edit denial after Before", err)
	}
	if _, err := remove.ForParent(7).Run(ctx, members, member.ID); !errors.Is(err, denied) {
		t.Fatalf("got %v, want the delete denial after Before", err)
	}
	client.AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": "ADA"})
	members.AuthorizeEditUsing(func(context.Context, *linkMember) error { return denied }).AuthorizeDeleteUsing(func(context.Context, *linkMember) error { return denied })
	if _, err := edit.ForParent(7).RunEdit(ctx, members, member.ID, data); !errors.Is(err, denied) {
		t.Fatalf("got %v, want the child edit denial", err)
	}
	if _, err := remove.ForParent(7).Run(ctx, members, member.ID); !errors.Is(err, denied) {
		t.Fatalf("got %v, want the child delete denial", err)
	}
	teams.AuthorizeRecordUsing(func(context.Context, *linkTeam) error { return denied })
	if _, err := create.ForParent(7).RunCreate(ctx, members, data); !errors.Is(err, denied) {
		t.Fatalf("got %v, want the parent view denial", err)
	}
	client.AssertDatabaseCount("link_members", 1).AssertDatabaseHas("link_members", db.Values{"id": member.ID, "team_id": 7, "name": "ADA"})
}

func TestRelatedRecordActionsRollBackUnmatchedLinksAndRejectedInserts(t *testing.T) {
	teams := filament.NewResource[linkTeam]()
	create := actions.NewCreateAction().Using(func(ctx *filament.Context, member *linkMember) error {
		if member.Name == "Existing" {
			member.ID = 42
			return nil
		}
		return model.Create(ctx, member)
	}).After(func(ctx *filament.Context) error {
		parent, err := ctx.ParentSubject[linkTeam]()
		if err != nil {
			return err
		}
		if found, err := model.Related[linkMember](parent, "members").Sole(ctx); err != nil || found.Name != "Ada" {
			t.Fatalf("got %+v, %v, want a link before After", found, err)
		}

		return filament.ErrActionFailed
	})
	scoped := actions.NewCreateAction().Key("editor")
	members := filament.NewResource[linkMember]().ParentResource(teams.AsParent().Relationship("Members")).Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(create)
	editors := filament.NewResource[linkMember]().ParentResource(teams.AsParent().Relationship("Editors")).Slug("editors").Form(members.GetForm()).Actions(scoped)
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members, editors)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := model.Create(ctx, &linkTeam{ID: 7}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, &linkMember{ID: 42, Name: "Existing"}); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"Ada", "Existing"} {
		if _, err := create.ForParent(7).RunCreate(ctx, members, map[string]any{"name": name}); !errors.Is(err, filament.ErrActionFailed) {
			t.Fatalf("got %v, want a rejected create", err)
		}
	}
	_, err := scoped.ForParent(7).RunCreate(ctx, editors, map[string]any{"name": "Ada"})
	assertStatus(t, err, 404)
	client.AssertDatabaseCount("link_members", 1).AssertDatabaseCount("team_links", 0)
}

func TestRelatedRecordActionsKeepThePageOwnerSeparateFromTheEditorAndRejectMoves(t *testing.T) {
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().ParentResource(teams.AsParent().Relationship("Reports")).Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).Actions(
		actions.NewCreateAction(),
		actions.NewEditAction(),
		actions.NewDeleteAction(),
	)
	create, err := actions.Lookup(members, "create")
	if err != nil {
		t.Fatal(err)
	}
	edit, err := actions.Lookup(members, "edit")
	if err != nil {
		t.Fatal(err)
	}
	remove, err := actions.Lookup(members, "delete")
	if err != nil {
		t.Fatal(err)
	}
	subject := filament.NewSubject[linkMember]().ResolveUsing(func(*filament.Context) (*linkMember, error) { return &linkMember{ID: 7, Name: "Stale"}, nil })
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(create, edit.Subject(subject)).Content(filament.NewSchema(remove).Subject(subject))})
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := model.Create(ctx, &linkTeam{ID: 7}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, &linkMember{ID: 7, TeamID: new(int64(7)), Name: "Ada"}); err != nil {
		t.Fatal(err)
	}
	url := client.Get("/admin/teams/7").AssertOK().AssertPropMissing("page.schema.0.props.successRedirectUrl").Prop[string]("page.methodsUrl")
	client.PostJSON(url, relationshipRequest("create", "applySurface", call("form", "submit", map[string]any{"another": true}, map[string]any{"name": "Grace"}))).AssertOK().AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("link_members", db.Values{"name": "Grace", "team_id": 7})
	open := relationshipRequest("edit", "prepareSurface", nil)
	baseline := editActionBaseline(t, client.PostJSON(url, open).AssertJSONPath("result.schema.0.props.state.name", "Ada"))
	if _, err := db.Table("link_members").WhereEq("id", 7).Update(ctx, db.Values{"team_id": 12}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(url, saveEditAction("headerActions.edit", baseline, map[string]any{"name": "Bea"})).AssertNotFound()
	client.PostJSON(url, call("delete", "action", nil, nil)).AssertNotFound()
	client.AssertDatabaseHas("link_members", db.Values{"id": 7, "name": "Ada"})
}

func TestRelatedRecordActionsKeepOneLinkAndScopeApprovalsToTheParent(t *testing.T) {
	teams := filament.NewResource[linkTeam]()
	create := actions.NewCreateAction().Using(func(ctx *filament.Context, member *linkMember) error {
		parent, err := ctx.ParentSubject[linkTeam]()
		if err != nil {
			return err
		}

		return model.CreateRelated(ctx, parent, member, "members")
	})
	remove := actions.NewDeleteAction().RequiresApproval(filament.NewApproval().
		AuthorizeRequestUsing(func(context.Context, *linkMember, filament.ApprovalTarget) error { return nil }).
		AuthorizeDecisionUsing(func(context.Context, *linkMember, filament.ApprovalTarget) error { return nil }))
	members := filament.NewResource[linkMember]().ParentResource(teams.AsParent().Relationship("Members")).Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(create, remove)
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
		t.Fatal(err)
	}
	member, err := create.ForParent(7).RunCreate(ctx, members, map[string]any{"name": "Ada"})
	if err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseCount("team_links", 1)
	_, err = remove.ForParent(12).RequestApproval(ctx, members, member.ID)
	assertStatus(t, err, 404)
	request, err := remove.ForParent(7).RequestApproval(ctx, members, member.ID)
	if err != nil {
		t.Fatal(err)
	}
	if err := model.AttachTo(ctx, &linkTeam{ID: 12}, "members", member.ID); err != nil {
		t.Fatal(err)
	}
	_, err = remove.ForParent(12).FindApproval(members, request.ID).Decision(ctx)
	assertStatus(t, err, 404)
	if _, err := model.DetachFrom(ctx, &linkTeam{ID: 7}, "members", member.ID); err != nil {
		t.Fatal(err)
	}
	_, err = request.Decision(ctx)
	assertStatus(t, err, 404)
	if err := model.AttachTo(ctx, &linkTeam{ID: 7}, "members", member.ID); err != nil {
		t.Fatal(err)
	}
	if err := request.Approve(auth.WithUser(ctx, &projectUser{ID: 2})); err != nil {
		t.Fatal(err)
	}
	if _, err := remove.ForParent(12).RunWithApproval(ctx, members, member.ID, request); err == nil {
		t.Fatal("another parent used this approval")
	}
	if ok, err := remove.ForParent(7).RunWithApproval(ctx, members, member.ID, request); !ok || err != nil {
		t.Fatalf("delete: %v, %v", ok, err)
	}
}

func TestRelatedRecordActionsScopeCreateRetriesToParentAndTenant(t *testing.T) {
	teams := filament.NewResource[linkTeam]().Slug("teams").ScopeToTenant(false)
	members := filament.NewResource[linkMember]().ParentResource(teams.AsParent().Relationship("Members")).ScopeToTenant(false).Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(actions.NewCreateAction(), actions.NewEditAction(), actions.NewDeleteAction())
	form, err := members.GetCreateFormContentComponent()
	if err != nil {
		t.Fatal(err)
	}
	edit, err := actions.Lookup(members, "edit")
	if err != nil {
		t.Fatal(err)
	}
	remove, err := actions.Lookup(members, "delete")
	if err != nil {
		t.Fatal(err)
	}
	child := filament.NewSubject[linkMember]().ResolveUsing(func(*filament.Context) (*linkMember, error) { return &linkMember{ID: 7}, nil })
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(edit.Subject(child), remove.Subject(child)).Content(filament.NewSchema(form))})
	client := newClient(t, filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[linkMember]().Resources(teams, members)).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
		t.Fatal(err)
	}
	if err := model.CreateRelated(ctx, &linkTeam{ID: 7}, &linkMember{ID: 7, TeamID: new(int64(1)), Name: "Ada"}, "members"); err != nil {
		t.Fatal(err)
	}
	open := relationshipRequest("edit", "prepareSurface", nil)
	north := client.Get("/app/1/teams/7").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(north, open).AssertJSONPath("result.schema.0.props.state.name", "Ada")
	for _, path := range []string{"/app/2/teams/7", "/app/2/teams/12"} {
		url := client.Get(path).AssertOK().Prop[string]("page.methodsUrl")
		client.PostJSON(url, call("headerActions.delete", "action", nil, nil)).AssertNotFound()
		client.PostJSON(url, open).AssertNotFound()
		request := call("create", "submit", map[string]any{"requestId": "new-member"}, map[string]any{"name": "Bea"})
		client.PostJSON(url, request).AssertOK()
		client.PostJSON(url, request).AssertOK()
	}
	client.AssertDatabaseCount("link_members", 3).AssertDatabaseCount("team_links", 3).AssertDatabaseHas("link_members", db.Values{"name": "Bea", "team_id": 2})
}
