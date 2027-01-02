package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"os"
	"slices"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/ai"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/webtest"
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
	// The nested resource reads only the team's members, so the moved member is unavailable to delete.
	client.PostJSON(url, call("delete", "action", nil, nil)).AssertOK().AssertJSONPath("outcome", "failure")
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
	members := filament.NewResource[linkMember]().ParentResource(teams.AsParent().Relationship("Members")).ScopeToTenant(false).Form(filament.NewSchema(forms.NewTextInput("name"))).
		Actions(actions.NewCreateAction().Retryable(true).AuthorizeResultUsing(func(context.Context, *linkMember, filament.ActionRequest[map[string]any]) error { return nil }), actions.NewEditAction(), actions.NewDeleteAction())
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
		deletion := client.PostJSON(url, call("headerActions.delete", "action", nil, nil))
		if path == "/app/2/teams/12" {
			// Team 12's nested members exclude team 7's member, so it's unavailable to delete.
			deletion.AssertOK().AssertJSONPath("outcome", "failure")
		} else {
			deletion.AssertNotFound()
		}
		client.PostJSON(url, open).AssertNotFound()
		request := call("create", "submit", map[string]any{"requestId": "new-member"}, map[string]any{"name": "Bea"})
		client.PostJSON(url, request).AssertOK()
		client.PostJSON(url, request).AssertOK()
	}
	client.AssertDatabaseCount("link_members", 3).AssertDatabaseCount("team_links", 3).AssertDatabaseHas("link_members", db.Values{"name": "Bea", "team_id": 2})
}

type teamRole struct{}

func (teamRole) Attribute() *filament.Attribute {
	return filament.NewAttribute("role").Rules([]validation.Rule{rule.Required, rule.String}).
		Options([]filament.SelectOption{filament.NewSelectOption("manager", "Manager"), filament.NewSelectOption("contributor", "Contributor")}).
		AuthorizeView(func(ctx *filament.Context) error { return auth.Allow(auth.ID(ctx) != "2") }).
		AuthorizeUpdate(func(ctx *filament.Context) error {
			team, err := ctx.Subject[linkTeam]()
			if err != nil {
				return err
			}
			if auth.ID(ctx) == "3" && team != nil && team.ID == 7 {
				return auth.Deny("Role locked.")
			}

			return nil
		})
}

type relatedPivotCase struct {
	Parent, OtherParent int64
	Pivot               struct {
		Create, Edit map[string]any
		Invalid      []map[string]any
		Read         struct {
			Links []struct {
				Parent int64
				Pivot  map[string]any
			}
			HiddenFrom int64
		}
	}
}

func relatedPivotExample(t *testing.T) relatedPivotCase {
	t.Helper()
	data, err := os.ReadFile("../../conformance/related-record-actions.json")
	if err != nil {
		t.Fatal(err)
	}
	var example relatedPivotCase
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}

	return example
}

func pivotInput(name string, values map[string]any) map[string]any {
	input := map[string]any{"name": name}
	for key, value := range values {
		input["pivot."+key] = value
	}

	return input
}

func pivotMembers(t *testing.T, schema bool) (*filament.Resource[linkTeam], *filament.Resource[linkMember]) {
	t.Helper()
	create := actions.NewCreateAction().AllowPivotAttributes(teamRole{})
	edit := actions.NewEditAction().AllowPivotAttributes(teamRole{})
	if schema {
		create.Schema(filament.NewSchema(forms.NewTextInput("name").Required(true), forms.NewSelectFromPivotAttribute(teamRole{})))
		edit.Schema(filament.NewSchema(forms.NewTextInput("name").Required(true), forms.NewSelectFromPivotAttribute(teamRole{})))
	}
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").ParentResource(teams.AsParent().Relationship("Memberships")).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		Actions(create, edit)

	return teams, members
}

func pivotHeaderActions(t *testing.T, teams *filament.Resource[linkTeam], members *filament.Resource[linkMember], member *linkMember) {
	t.Helper()
	create, err := actions.Lookup(members, "create")
	if err != nil {
		t.Fatal(err)
	}
	edit, err := actions.Lookup(members, "edit")
	if err != nil {
		t.Fatal(err)
	}
	subject := filament.NewSubject[linkMember]().ResolveUsing(func(*filament.Context) (*linkMember, error) { return member, nil })
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(create, edit.Subject(subject))})
}

func teamRoles(ctx context.Context, t *testing.T) []db.Values {
	t.Helper()
	rows, err := db.Table("team_links").OrderBy("id").Select("team_id", "member_id", "role").Get[struct {
		TeamID, MemberID int64
		Role             *string
	}](ctx)
	if err != nil {
		t.Fatal(err)
	}
	values := make([]db.Values, len(rows))
	for index, row := range rows {
		values[index] = db.Values{"team_id": row.TeamID, "member_id": row.MemberID, "role": row.Role}
	}

	return values
}

func TestRelatedRecordActionsKeepAMembersRoleSeparateOnEachTeamWhenCreatingAndEditing(t *testing.T) {
	example := relatedPivotExample(t)
	teams, members := pivotMembers(t, true)
	member := &linkMember{ID: 1, Name: "Ada"}
	pivotHeaderActions(t, teams, members, member)
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": example.Parent}, db.Values{"id": example.OtherParent}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, member); err != nil {
		t.Fatal(err)
	}
	if err := model.AttachWith(ctx, &linkTeam{ID: example.OtherParent}, map[int64]db.Values{member.ID: example.Pivot.Create}, "memberships"); err != nil {
		t.Fatal(err)
	}

	url := client.Get(fmt.Sprintf("/admin/teams/%d", example.OtherParent)).AssertOK().Prop[string]("page.methodsUrl")
	open := client.PostJSON(url, relationshipRequest("edit", "prepareSurface", nil)).AssertOK().
		AssertJSONPath("result.schema.0.props.state", map[string]any{"name": "Ada", "pivot.role": example.Pivot.Create["role"]})
	client.PostJSON(url, saveEditAction("headerActions.edit", editActionBaseline(t, open), pivotInput("Bea", example.Pivot.Edit))).
		AssertOK().AssertJSONPath("result.completion.close", true)

	url = client.Get(fmt.Sprintf("/admin/teams/%d", example.Parent)).AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(url, relationshipRequest("create", "applySurface", call("form", "submit", nil, pivotInput("Cy", example.Pivot.Create)))).
		AssertOK().AssertJSONPath("result.completion.close", true)
	create, err := actions.Lookup(members, "create")
	if err != nil {
		t.Fatal(err)
	}
	created, err := create.ForParent(example.OtherParent).RunCreate(ctx, members, pivotInput("Dee", example.Pivot.Edit))
	if err != nil {
		t.Fatal(err)
	}
	cy, err := model.Query[linkMember]().WhereEq("name", "Cy").Sole(ctx)
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, teamRoles(ctx, t), []db.Values{
		{"team_id": example.OtherParent, "member_id": member.ID, "role": example.Pivot.Edit["role"]},
		{"team_id": example.Parent, "member_id": cy.ID, "role": example.Pivot.Create["role"]},
		{"team_id": example.OtherParent, "member_id": created.ID, "role": example.Pivot.Edit["role"]},
	})
	client.AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": "Bea"})
}

type skillLanguages struct{}

func (skillLanguages) Attribute() *filament.Attribute {
	return filament.NewAttribute("languages").Options([][2]string{{"php", "PHP"}, {"go", "Go"}, {"rust", "Rust"}})
}

func TestRelatedRecordActionsCreateAndEditAListOfLanguagesOnEachLinkWithACheckboxList(t *testing.T) {
	schema := func() *filament.Schema {
		return filament.NewSchema(forms.NewTextInput("name").Required(true), forms.NewCheckboxListFromPivotAttribute(skillLanguages{}))
	}
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").ParentResource(teams.AsParent().Relationship("Developers")).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		Actions(
			actions.NewCreateAction().AllowPivotAttributes(skillLanguages{}).Schema(schema()),
			actions.NewEditAction().AllowPivotAttributes(skillLanguages{}).Schema(schema()),
		)
	member := &linkMember{ID: 1, Name: "Ada"}
	pivotHeaderActions(t, teams, members, member)
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, member); err != nil {
		t.Fatal(err)
	}
	if err := model.AttachWith(ctx, &linkTeam{ID: 7}, map[int64]db.Values{member.ID: {"languages": db.NewJSON([]string{"rust"})}}, "developers"); err != nil {
		t.Fatal(err)
	}

	url := client.Get("/admin/teams/7").AssertOK().Prop[string]("page.methodsUrl")
	open := client.PostJSON(url, relationshipRequest("edit", "prepareSurface", nil)).AssertOK().
		AssertJSONPath("result.schema.0.props.state", map[string]any{"name": "Ada", "pivot.languages": []any{"rust"}}).
		AssertJSONPath("result.schema.0.schema.1.props.options", []any{
			map[string]any{"value": "php", "label": "PHP"},
			map[string]any{"value": "go", "label": "Go"},
			map[string]any{"value": "rust", "label": "Rust"},
		})
	client.PostJSON(url, saveEditAction("headerActions.edit", editActionBaseline(t, open), pivotInput("Ada", map[string]any{"languages": []string{"go", "php"}}))).
		AssertOK().AssertJSONPath("result.completion.close", true)
	client.PostJSON(url, relationshipRequest("create", "applySurface", call("form", "submit", nil, pivotInput("Cy", map[string]any{"languages": []string{"php", "go"}})))).
		AssertOK().AssertJSONPath("result.completion.close", true)
	invalid := pivotErrors(t, client.PostJSON(url, relationshipRequest("create", "applySurface", call("form", "submit", nil, pivotInput("Dee", map[string]any{"languages": []string{"cobol"}})))))
	assertJSONEqual(t, invalid, map[string]any{"pivot.languages": "The selected languages is invalid."})

	cy, err := model.Query[linkMember]().WhereEq("name", "Cy").Sole(ctx)
	if err != nil {
		t.Fatal(err)
	}
	rows, err := db.Table("team_links").OrderBy("id").Select("member_id", "languages").Get[struct {
		MemberID  int64
		Languages string
	}](ctx)
	if err != nil {
		t.Fatal(err)
	}
	stored := make([]string, len(rows))
	for index, row := range rows {
		stored[index] = fmt.Sprintf("%d: %s", row.MemberID, row.Languages)
	}
	assertJSONEqual(t, stored, []string{fmt.Sprintf(`%d: ["go","php"]`, member.ID), fmt.Sprintf(`%d: ["php","go"]`, cy.ID)})
	client.AssertDatabaseMissing("link_members", db.Values{"name": "Dee"})
}

func pivotErrors(t *testing.T, response *webtest.Response) map[string]any {
	t.Helper()

	return response.AssertOK().JSON[struct {
		Result struct {
			Errors map[string]any `json:"errors"`
		} `json:"result"`
	}]().Result.Errors
}

func TestRelatedRecordActionsRejectAnInvalidRoleWithoutSavingTheMemberOrItsLink(t *testing.T) {
	example := relatedPivotExample(t)
	teams, members := pivotMembers(t, false)
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
		t.Fatal(err)
	}
	member := &linkMember{ID: 1, Name: "Ada"}
	if err := model.Create(ctx, member); err != nil {
		t.Fatal(err)
	}
	if err := model.AttachWith(ctx, &linkTeam{ID: 7}, map[int64]db.Values{member.ID: {"role": "manager"}}, "memberships"); err != nil {
		t.Fatal(err)
	}
	create, err := actions.Lookup(members, "create")
	if err != nil {
		t.Fatal(err)
	}
	edit, err := actions.Lookup(members, "edit")
	if err != nil {
		t.Fatal(err)
	}
	for _, values := range example.Pivot.Invalid {
		input := pivotInput("Bea", values)
		_, err := create.ForParent(7).RunCreate(ctx, members, input)
		assertStatus(t, err, 422)
		_, err = edit.ForParent(7).RunEdit(ctx, members, member.ID, input)
		assertStatus(t, err, 422)
	}
	failing := actions.NewEditAction().Relationship[linkTeam]("Memberships", &linkTeam{ID: 7}).Record[linkMember](member).
		Schema(filament.NewSchema(forms.NewTextInput("name"))).
		AllowPivotAttributes(teamRole{}).
		After(func(*filament.Context) error { return filament.ErrActionFailed })
	if _, err := failing.RunRecord[linkMember](ctx, pivotInput("Bea", map[string]any{"role": "contributor"})); !errors.Is(err, filament.ErrActionFailed) {
		t.Fatalf("got %v, want the After failure", err)
	}
	client.AssertDatabaseCount("link_members", 1).AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": "Ada"}).
		AssertDatabaseCount("team_links", 1).AssertDatabaseHas("team_links", db.Values{"member_id": member.ID, "role": "manager"})
}

func TestRelatedRecordActionsHideOrLockTheRoleForACallerWhoMayNotSeeOrChangeIt(t *testing.T) {
	for name, user := range map[string]int64{"cannot view": 2, "cannot update": 3} {
		t.Run(name, func(t *testing.T) {
			teams, members := pivotMembers(t, true)
			member := &linkMember{ID: 1, Name: "Ada"}
			pivotHeaderActions(t, teams, members, member)
			client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: user})
			ctx := client.Context()
			if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
				t.Fatal(err)
			}
			if err := model.Create(ctx, member); err != nil {
				t.Fatal(err)
			}
			if err := model.AttachWith(ctx, &linkTeam{ID: 7}, map[int64]db.Values{member.ID: {"role": "manager"}}, "memberships"); err != nil {
				t.Fatal(err)
			}
			flag, state := "props.disabled", map[string]any{"name": "Ada", "pivot.role": "manager"}
			if user == 2 {
				flag, state = "hidden", map[string]any{"name": "Ada"}
			}
			url := client.Get("/admin/teams/7").AssertOK().Prop[string]("page.methodsUrl")
			client.PostJSON(url, relationshipRequest("create", "prepareSurface", nil)).AssertOK().AssertJSONPath("result.schema.0.schema.1."+flag, true)
			submitCreate := func(state map[string]any) *webtest.Response {
				return client.PostJSON(url, relationshipRequest("create", "applySurface", call("form", "submit", nil, state)))
			}
			if errors := pivotErrors(t, submitCreate(pivotInput("Bea", map[string]any{"role": "contributor"}))); errors["pivot.role"] == nil {
				t.Fatalf("got %v, want a rejected role on create", errors)
			}
			open := client.PostJSON(url, relationshipRequest("edit", "prepareSurface", nil)).AssertOK().
				AssertJSONPath("result.schema.0.schema.1."+flag, true).AssertJSONPath("result.schema.0.props.state", state)
			baseline := editActionBaseline(t, open)
			if errors := pivotErrors(t, client.PostJSON(url, saveEditAction("headerActions.edit", baseline, pivotInput("Bea", map[string]any{"role": "contributor"})))); errors["pivot.role"] == nil {
				t.Fatalf("got %v, want a rejected role on edit", errors)
			}
			client.AssertDatabaseCount("link_members", 1).AssertDatabaseHas("link_members", db.Values{"name": "Ada"}).
				AssertDatabaseCount("team_links", 1).AssertDatabaseHas("team_links", db.Values{"role": "manager"})
			edit, err := actions.Lookup(members, "edit")
			if err != nil {
				t.Fatal(err)
			}
			_, err = edit.ForParent(7).RunEdit(ctx, members, member.ID, pivotInput("Bea", map[string]any{"role": "contributor"}))
			assertStatus(t, err, 422)

			echo := map[string]any{"name": "Cy"}
			if user == 3 {
				echo["pivot.role"] = "manager"
			}
			client.PostJSON(url, saveEditAction("headerActions.edit", baseline, echo)).AssertOK().AssertJSONPath("result.completion.close", true)
			submitCreate(map[string]any{"name": "Dee"}).AssertOK().AssertJSONPath("result.completion.close", true)
			client.AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": "Cy"})
			roles := teamRoles(ctx, t)
			if len(roles) != 2 || *roles[0]["role"].(*string) != "manager" || roles[1]["role"].(*string) != nil {
				t.Fatalf("got %v, want the kept role and a new link without one", roles)
			}
		})
	}
}

func TestRelatedRecordActionsWriteRolesThroughThePivotMetaOfTheNestedAPI(t *testing.T) {
	example := relatedPivotExample(t)
	teams, members := pivotMembers(t, false)
	members.API(filament.NewAPI().Create(true).Update(true))
	client := newClient(t, filament.NewPanel("staff").Resources(members, teams)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
		t.Fatal(err)
	}
	write := func(method, path string, data map[string]any) *webtest.Response {
		data["type"] = "members"
		body, err := json.Marshal(map[string]any{"data": data})
		if err != nil {
			t.Fatal(err)
		}

		return client.Do(writeRequest(method, "/api/staff/teams/"+path, string(body)))
	}
	firstKey := func(values map[string]any) string {
		for key := range values {
			return key
		}

		return ""
	}
	for _, values := range example.Pivot.Invalid {
		write("POST", "7/members", map[string]any{"attributes": map[string]any{"name": "Ada"}, "meta": map[string]any{"pivot": values}}).
			AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/data/meta/pivot/"+firstKey(values))
	}
	write("POST", "7/members", map[string]any{"attributes": map[string]any{"name": "Ada", "pivot": example.Pivot.Create}}).
		AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/data/attributes/pivot")
	write("POST", "7/members", map[string]any{"attributes": map[string]any{"name": "Ada", "role": example.Pivot.Create["role"]}}).
		AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/data/attributes/role")
	write("POST", "7/members", map[string]any{"attributes": map[string]any{"name": "Ada"}, "meta": map[string]any{"pivot": example.Pivot.Create, "role": "manager"}}).
		AssertStatus(400)
	client.AssertDatabaseCount("link_members", 0)

	write("POST", "7/members", map[string]any{"attributes": map[string]any{"name": "Ada"}, "meta": map[string]any{"pivot": example.Pivot.Create}}).AssertCreated()
	member, err := model.Related[linkMember](&linkTeam{ID: 7}, "memberships").Sole(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if err := model.AttachWith(ctx, &linkTeam{ID: 12}, map[int64]db.Values{member.ID: example.Pivot.Create}, "memberships"); err != nil {
		t.Fatal(err)
	}
	id := fmt.Sprint(member.ID)
	for _, values := range example.Pivot.Invalid {
		write("PATCH", "12/members/"+id, map[string]any{"id": id, "attributes": map[string]any{"name": "Bea"}, "meta": map[string]any{"pivot": values}}).
			AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/data/meta/pivot/"+firstKey(values))
	}
	client.AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": "Ada"})
	write("PATCH", "12/members/"+id, map[string]any{"id": id, "attributes": map[string]any{"name": "Bea"}, "meta": map[string]any{"pivot": example.Pivot.Edit}}).AssertOK()
	write("PATCH", "7/members/"+id, map[string]any{"id": id, "attributes": map[string]any{"name": "Cy"}}).AssertOK()

	client = client.ActingAs(&projectUser{ID: 3})
	write("PATCH", "7/members/"+id, map[string]any{"id": id, "attributes": map[string]any{"name": "Dee"}, "meta": map[string]any{"pivot": example.Pivot.Edit}}).
		AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/data/meta/pivot/role").AssertJSONPath("errors.0.detail", "Role locked.")
	client.AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": "Cy"}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 7, "member_id": member.ID, "role": example.Pivot.Create["role"]}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 12, "member_id": member.ID, "role": example.Pivot.Edit["role"]})
}

func TestRelatedRecordActionsReadEachTeamsRoleForAMemberThroughThePivotMetaOfTheNestedAPI(t *testing.T) {
	read := relatedPivotExample(t).Pivot.Read
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").
		ParentResource(teams.AsParent().Relationship("Memberships").AllowPivotAttributes(teamRole{})).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		API(filament.NewAPI())
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(members, teams)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_members").Insert(ctx, db.Values{"id": 1, "name": "Ada", "allowed": true, "active": true}, db.Values{"id": 2, "name": "Bea", "allowed": true, "active": true}); err != nil {
		t.Fatal(err)
	}
	for _, link := range read.Links {
		if err := db.Table("link_teams").Insert(ctx, db.Values{"id": link.Parent}); err != nil {
			t.Fatal(err)
		}
		if err := db.Table("team_links").Insert(ctx, db.Values{"team_id": link.Parent, "member_id": 1, "role": link.Pivot["role"]}); err != nil {
			t.Fatal(err)
		}
	}
	// A later link to the same team doesn't replace the first link's role.
	if err := db.Table("team_links").Insert(ctx, db.Values{"team_id": read.Links[0].Parent, "member_id": 1, "role": "viewer"}); err != nil {
		t.Fatal(err)
	}
	get := func(client *laraveltest.Client, path string) *webtest.Response {
		return client.WithHeader("Accept", apiMediaType).Get("/api/staff/teams/" + path).AssertOK()
	}
	for _, link := range read.Links {
		parent := fmt.Sprint(link.Parent)
		get(client, parent+"/members").AssertJSONPath("data.0.id", "1").AssertJSONMissingPath("data.1").AssertJSONPath("data.0.meta.pivot", link.Pivot)
		get(client, parent+"/members/1?fields[members]=").AssertJSONPath("data.attributes", map[string]any{}).AssertJSONPath("data.meta.pivot", link.Pivot)
	}

	schema := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()["paths"].(map[string]any)["/api/staff/teams/{link_team}/members"].(map[string]any)["get"].(map[string]any)["responses"].(map[string]any)["200"].(map[string]any)["content"].(map[string]any)[apiMediaType].(map[string]any)["schema"].(map[string]any)
	pivot := schema["properties"].(map[string]any)["data"].(map[string]any)["items"].(map[string]any)["properties"].(map[string]any)["meta"].(map[string]any)["properties"].(map[string]any)["pivot"].(map[string]any)
	if enum := pivot["properties"].(map[string]any)["role"].(map[string]any)["enum"].([]any); pivot["additionalProperties"] != false || !slices.Contains(enum, any("manager")) || !slices.Contains(enum, any("contributor")) {
		t.Fatalf("got %v, want the role's schema in meta.pivot", pivot)
	}

	hidden := client.ActingAs(&projectUser{ID: read.HiddenFrom})
	for _, link := range read.Links {
		parent := fmt.Sprint(link.Parent)
		get(hidden, parent+"/members").AssertJSONPath("data.0.id", "1").AssertJSONMissingPath("data.0.meta.pivot")
		get(hidden, parent+"/members/1").AssertJSONMissingPath("data.meta.pivot")
	}
}

func TestRelatedRecordActionsReadARoleOnlyFromLinksThatTheRelationshipsScopeKeeps(t *testing.T) {
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").
		ParentResource(teams.AsParent().Relationship("Leads").AllowPivotAttributes(teamRole{})).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		API(filament.NewAPI())
	client := newClient(t, filament.NewPanel("staff").Resources(members, teams)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 12}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("link_members").Insert(ctx, db.Values{"id": 1, "name": "Ada", "allowed": true, "active": true}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("team_links").Insert(ctx, db.Values{"team_id": 12, "member_id": 1, "role": "viewer"}, db.Values{"team_id": 12, "member_id": 1, "role": "manager"}); err != nil {
		t.Fatal(err)
	}

	client.WithHeader("Accept", apiMediaType).Get("/api/staff/teams/12/members/1").AssertOK().AssertJSONPath("data.meta.pivot", map[string]any{"role": "manager"})
}

func TestRelatedRecordActionsReturnTheSavedLinksRoleFromNestedAPIWrites(t *testing.T) {
	pivot := relatedPivotExample(t).Pivot
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").
		ParentResource(teams.AsParent().Relationship("Memberships").AllowPivotAttributes(teamRole{})).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		Actions(actions.NewCreateAction().AllowPivotAttributes(teamRole{}), actions.NewEditAction().AllowPivotAttributes(teamRole{})).
		API(filament.NewAPI().Create(true).Update(true))
	client := newClient(t, filament.NewPanel("staff").Resources(members, teams)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
		t.Fatal(err)
	}
	write := func(method, path string, data map[string]any) *webtest.Response {
		data["type"] = "members"
		body, err := json.Marshal(map[string]any{"data": data})
		if err != nil {
			t.Fatal(err)
		}

		return client.Do(writeRequest(method, "/api/staff/teams/"+path, string(body)))
	}

	write("POST", "7/members", map[string]any{"attributes": map[string]any{"name": "Ada"}, "meta": map[string]any{"pivot": pivot.Create}}).
		AssertCreated().AssertJSONPath("data.meta.pivot", pivot.Create)
	member, err := model.Related[linkMember](&linkTeam{ID: 7}, "memberships").Sole(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if err := model.AttachWith(ctx, &linkTeam{ID: 12}, map[int64]db.Values{member.ID: pivot.Create}, "memberships"); err != nil {
		t.Fatal(err)
	}
	id := fmt.Sprint(member.ID)
	write("PATCH", "12/members/"+id, map[string]any{"id": id, "attributes": map[string]any{"name": "Bea"}, "meta": map[string]any{"pivot": pivot.Edit}}).
		AssertOK().AssertJSONPath("data.meta.pivot", pivot.Edit)
}

func TestRelatedRecordActionsReadEachTeamsRoleForAMemberThroughNestedAgentToolsAsTheNestedAPIDoes(t *testing.T) {
	read := relatedPivotExample(t).Pivot.Read
	var denied int64
	teams := filament.NewResource[linkTeam]().Slug("teams").
		AuthorizeRecordUsing(func(_ context.Context, team *linkTeam) error {
			if team.ID == denied {
				return auth.Deny("Team locked.")
			}

			return nil
		})
	members := filament.NewResource[linkMember]().Slug("members").
		ParentResource(teams.AsParent().Relationship("Memberships").AllowPivotAttributes(teamRole{})).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		API(filament.NewAPI())
	client := newClient(t, filament.NewPanel("staff").Resources(members, teams)).ActingAs(&projectUser{ID: 1})
	ctx := auth.WithUser(client.Context(), &projectUser{ID: 1})
	if err := db.Table("link_members").Insert(ctx, db.Values{"id": 1, "name": "Ada", "allowed": true, "active": true}, db.Values{"id": 2, "name": "Bea", "allowed": true, "active": true}); err != nil {
		t.Fatal(err)
	}
	for _, link := range read.Links {
		if err := db.Table("link_teams").Insert(ctx, db.Values{"id": link.Parent}); err != nil {
			t.Fatal(err)
		}
		if err := db.Table("team_links").Insert(ctx, db.Values{"team_id": link.Parent, "member_id": 1, "role": link.Pivot["role"]}); err != nil {
			t.Fatal(err)
		}
	}
	tools, err := agents.NewResourceTools().Resource("members", "read", "list").Tools(ctx, "staff")
	if err != nil {
		t.Fatal(err)
	}
	runner := newToolRunner(client)
	call := func(name string, arguments map[string]any) map[string]any {
		t.Helper()
		output, rejected := runner.run(ctx, t, tools, name, arguments)
		if rejected {
			t.Fatalf("%s: the SDK rejected %v: %v", name, arguments, output)
		}

		return output
	}
	get := func(path string) map[string]any {
		return client.WithHeader("Accept", apiMediaType).Get("/api/staff/teams/" + path).JSON[map[string]any]()
	}
	schema := func(name string) map[string]any {
		return tools[slices.IndexFunc(tools, func(tool ai.Tool) bool { return tool.Spec().Name == name })].Spec().Schema.Raw
	}

	properties := schema("members_read")["properties"].(map[string]any)
	if got := slices.Sorted(maps.Keys(properties)); !slices.Equal(got, []string{"fields", "key", "link_team"}) || !gocmp.Equal(schema("members_read")["required"], []any{"link_team", "key"}) {
		t.Errorf("got arguments %q, required %v, want the team's key first", got, schema("members_read")["required"])
	}
	if diff := gocmp.Diff(map[string]any{"type": "string", "description": "The key of the link team this link member belongs to."}, schema("members_list")["properties"].(map[string]any)["link_team"]); diff != "" {
		t.Errorf("team argument (-want +got):\n%s", diff)
	}

	// The same tools read under one team, then another, then the first again.
	for _, link := range append(slices.Clone(read.Links), read.Links[0]) {
		team := fmt.Sprint(link.Parent)
		list := call("members_list", map[string]any{"link_team": team})
		if diff := gocmp.Diff(get(team+"/members"), list); diff != "" {
			t.Errorf("team %s list (-api +tool):\n%s", team, diff)
		}
		if diff := gocmp.Diff(link.Pivot, list["data"].([]any)[0].(map[string]any)["meta"].(map[string]any)["pivot"]); diff != "" {
			t.Errorf("team %s role (-want +got):\n%s", team, diff)
		}
		if diff := gocmp.Diff(get(team+"/members/1?fields[members]="), call("members_read", map[string]any{"link_team": team, "key": "1", "fields": map[string]any{"members": []any{}}})); diff != "" {
			t.Errorf("team %s read (-api +tool):\n%s", team, diff)
		}
	}

	denied = read.Links[1].Parent
	for _, test := range []struct{ team, key, status string }{{fmt.Sprint(read.Links[0].Parent), "2", "404"}, {"99", "1", "404"}, {fmt.Sprint(denied), "1", "404"}} {
		api := get(test.team + "/members/" + test.key)
		if diff := gocmp.Diff(api, call("members_read", map[string]any{"link_team": test.team, "key": test.key})); diff != "" || toolErrorStatus(api) != test.status {
			t.Errorf("team %s member %s, got %v, want %s (-api +tool):\n%s", test.team, test.key, api, test.status, diff)
		}
	}
	if status := toolErrorStatus(call("members_read", map[string]any{"link_team": fmt.Sprint(read.Links[0].Parent) + "/", "key": "1"})); status != "404" {
		t.Errorf("got status %q for a team key that isn't one path segment, want 404", status)
	}
	// The SDK checks arguments against the schema, which requires the team's key as a string.
	for _, arguments := range []map[string]any{{}, {"link_team": 7}} {
		if output, rejected := runner.run(ctx, t, tools, "members_list", arguments); !rejected {
			t.Errorf("%v: got %v, want the SDK to reject it", arguments, output)
		}
	}
}

func TestRelatedRecordActionsCreateAndEditAMembersRoleOnOneTeamThroughNestedAgentToolsAsTheNestedAPIDoes(t *testing.T) {
	pivot := relatedPivotExample(t).Pivot
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").
		ParentResource(teams.AsParent().Relationship("Memberships").AllowPivotAttributes(teamRole{})).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		Actions(actions.NewCreateAction().AllowPivotAttributes(teamRole{}), actions.NewEditAction().AllowPivotAttributes(teamRole{})).
		API(filament.NewAPI().Create(true).Update(true))
	client := newClient(t, filament.NewPanel("staff").Resources(members, teams)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
		t.Fatal(err)
	}
	runner := newToolRunner(client)
	user := int64(1)
	tools := func() []ai.Tool {
		t.Helper()
		tools, err := agents.NewResourceTools().Resource("members", "create", "update").Tools(auth.WithUser(ctx, &projectUser{ID: user}), "staff")
		if err != nil {
			t.Fatal(err)
		}

		return tools
	}
	call := func(name string, arguments map[string]any) (map[string]any, bool) {
		t.Helper()

		return runner.run(auth.WithUser(ctx, &projectUser{ID: user}), t, tools(), name, arguments)
	}
	write := func(method, path string, data map[string]any) map[string]any {
		data["type"] = "members"
		body, err := json.Marshal(map[string]any{"data": data})
		if err != nil {
			t.Fatal(err)
		}

		return client.Do(writeRequest(method, "/api/staff/teams/"+path, string(body))).JSON[map[string]any]()
	}
	schema := func(name string) map[string]any {
		offered := tools()
		return offered[slices.IndexFunc(offered, func(tool ai.Tool) bool { return tool.Spec().Name == name })].Spec().Schema.Raw
	}
	pointer := func(output map[string]any) any {
		problems, _ := output["errors"].([]any)
		if len(problems) == 0 {
			return nil
		}
		source, _ := problems[0].(map[string]any)["source"].(map[string]any)

		return source["pointer"]
	}

	create := schema("members_create")
	properties := create["properties"].(map[string]any)
	enum, _ := properties["meta"].(map[string]any)["properties"].(map[string]any)["pivot"].(map[string]any)["properties"].(map[string]any)["role"].(map[string]any)["enum"].([]any)
	if got := slices.Sorted(maps.Keys(properties)); !slices.Equal(got, []string{"attributes", "link_team", "meta"}) || !gocmp.Equal(create["required"], []any{"link_team", "attributes"}) ||
		!slices.Contains(enum, any("manager")) || !slices.Contains(enum, any("contributor")) {
		t.Errorf("got create arguments %q, required %v, roles %v", got, create["required"], enum)
	}
	if got := slices.Sorted(maps.Keys(schema("members_update")["properties"].(map[string]any))); !slices.Equal(got, []string{"attributes", "key", "link_team", "meta"}) {
		t.Errorf("got update arguments %q", got)
	}

	for _, values := range pivot.Invalid {
		output, rejected := call("members_create", map[string]any{"link_team": "7", "attributes": map[string]any{"name": "Ada"}, "meta": map[string]any{"pivot": values}})
		api := write("POST", "7/members", map[string]any{"attributes": map[string]any{"name": "Ada"}, "meta": map[string]any{"pivot": values}})
		if rejected {
			// The SDK checks the role against its options in the schema.
			t.Logf("%v: the SDK rejected the role before the tool ran", values)
			if toolErrorStatus(api) != "422" {
				t.Errorf("%v: got %v from the API, want it rejected too", values, api)
			}
		} else if diff := gocmp.Diff(api, output); diff != "" {
			t.Errorf("%v (-api +tool):\n%s", values, diff)
		}
	}
	if output, _ := call("members_create", map[string]any{"link_team": "7", "attributes": map[string]any{"name": "Ada", "pivot": pivot.Create}}); pointer(output) != "/data/attributes/pivot" {
		t.Errorf("got %v, want the pivot attribute refused", output)
	}
	for _, meta := range []map[string]any{{"pivot": "manager"}, {"pivot": []any{"manager"}}, {"pivot": pivot.Create, "role": "manager"}} {
		if output, rejected := call("members_create", map[string]any{"link_team": "7", "attributes": map[string]any{"name": "Ada"}, "meta": meta}); !rejected && toolErrorStatus(output) != "400" {
			t.Errorf("%v: got %v, want a bad request", meta, output)
		}
	}
	if output, rejected := call("members_create", map[string]any{"attributes": map[string]any{"name": "Ada"}, "meta": map[string]any{"pivot": pivot.Create}}); !rejected && toolErrorStatus(output) != "404" {
		t.Errorf("got %v without a team, want it not found", output)
	}
	client.AssertDatabaseCount("link_members", 0)

	created, _ := call("members_create", map[string]any{"link_team": "7", "attributes": map[string]any{"name": "Ada"}, "meta": map[string]any{"pivot": pivot.Create}})
	member, err := model.Related[linkMember](&linkTeam{ID: 7}, "memberships").Sole(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if created["meta"].(map[string]any)["outcome"] != "success" || !gocmp.Equal(created["data"].(map[string]any)["meta"].(map[string]any)["pivot"], pivot.Create) {
		t.Errorf("got %v, want the created member with its role", created)
	}
	if err := model.AttachWith(ctx, &linkTeam{ID: 12}, map[int64]db.Values{member.ID: pivot.Create}, "memberships"); err != nil {
		t.Fatal(err)
	}
	id := fmt.Sprint(member.ID)
	update := func(team string, meta map[string]any, name string) map[string]any {
		arguments := map[string]any{"link_team": team, "key": id, "attributes": map[string]any{"name": name}}
		if meta != nil {
			arguments["meta"] = meta
		}

		return arguments
	}
	if edited, _ := call("members_update", update("12", map[string]any{"pivot": pivot.Edit}, "Bea")); !gocmp.Equal(edited["data"].(map[string]any)["meta"].(map[string]any)["pivot"], pivot.Edit) {
		t.Errorf("got %v, want the edited role", edited)
	}
	if edited, _ := call("members_update", update("7", nil, "Cy")); edited["meta"].(map[string]any)["outcome"] != "success" {
		t.Errorf("got %v, want the member renamed", edited)
	}
	client.AssertDatabaseHas("team_links", db.Values{"team_id": 7, "member_id": member.ID, "role": pivot.Create["role"]}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 12, "member_id": member.ID, "role": pivot.Edit["role"]})

	if err := db.Table("link_members").Insert(ctx, db.Values{"id": 99, "name": "Dee", "allowed": true, "active": true}); err != nil {
		t.Fatal(err)
	}
	outsider, _ := call("members_update", map[string]any{"link_team": "12", "key": "99", "attributes": map[string]any{"name": "Bea"}})
	if diff := gocmp.Diff(write("PATCH", "12/members/99", map[string]any{"id": "99", "attributes": map[string]any{"name": "Bea"}}), outsider); diff != "" {
		t.Errorf("another team's member (-api +tool):\n%s", diff)
	}

	user, client = 3, client.ActingAs(&projectUser{ID: 3})
	locked, _ := call("members_update", update("7", map[string]any{"pivot": pivot.Edit}, "Dee"))
	if diff := gocmp.Diff(write("PATCH", "7/members/"+id, map[string]any{"id": id, "attributes": map[string]any{"name": "Dee"}, "meta": map[string]any{"pivot": pivot.Edit}}), locked); diff != "" {
		t.Errorf("locked role (-api +tool):\n%s", diff)
	}
	if problems, _ := locked["errors"].([]any); len(problems) == 0 || problems[0].(map[string]any)["detail"] != "Role locked." || pointer(locked) != "/data/meta/pivot/role" {
		t.Errorf("got %v, want the locked role refused", locked)
	}

	teams.AuthorizeRecordUsing(func(_ context.Context, team *linkTeam) error { return auth.Allow(team.ID != 12) })
	if denied, _ := call("members_update", update("12", map[string]any{"pivot": pivot.Create}, "Dee")); toolErrorStatus(denied) != "403" {
		t.Errorf("got %v, want the team denied", denied)
	}
	client.AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": "Cy"}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 7, "member_id": member.ID, "role": pivot.Create["role"]}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 12, "member_id": member.ID, "role": pivot.Edit["role"]})
}

func TestRelatedRecordActionsRefuseAnAgentToolWriteWhoseActionBelongsToAParentTheToolHasNoArgumentFor(t *testing.T) {
	// A registered action can't name its own parent, so no tool runs one.
	defer func() {
		if recovered := recover(); !strings.Contains(fmt.Sprint(recovered), "configure a registered action's parent on its child resource") {
			t.Fatalf("got %v, want the action refused", recovered)
		}
	}()
	filament.NewResource[linkMember]().Slug("members").Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		Actions(actions.NewCreateAction().Relationship[linkTeam]("Reports", &linkTeam{ID: 7}))
}

func TestRelatedRecordActionsRefuseAParentArgumentThatAnotherAgentToolArgumentAlreadyUses(t *testing.T) {
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").
		ParentResource(teams.AsParent().Relationship("Members").InverseRelationship("Page")).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")})
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	_, err := agents.NewResourceTools().Resource("members", "read").Tools(auth.WithUser(client.Context(), &projectUser{ID: 1}), "admin")
	if err == nil || !strings.Contains(err.Error(), `the agent tools on resource "members" can't take the parent argument "page"`) {
		t.Fatalf("got %v, want the parent argument refused", err)
	}
}

func TestNestedPivotAttributesRequireDeclaredColumnsOfAManyToManyRelationship(t *testing.T) {
	register := func(relationship string, attributes ...filament.HasAttribute) error {
		teams := filament.NewResource[linkTeam]().Slug("teams")
		members := filament.NewResource[linkMember]().Slug("members").
			ParentResource(teams.AsParent().Relationship(relationship).AllowPivotAttributes(teamRole{}).AllowPivotAttributes(attributes...))

		return startupError(filament.NewPanel("staff").Resources(teams, members))
	}
	for relationship, message := range map[string]string{
		"Reports": "pivot attributes require a many-to-many relationship",
		"Members": "pivot attributes require a many-to-many relationship whose join model declares them",
	} {
		if err := register(relationship, teamRole{}); err == nil || !strings.Contains(err.Error(), message) {
			t.Fatalf("got %v for %s, want %q", err, relationship, message)
		}
	}
	func() {
		defer func() {
			if recovered := recover(); recovered == nil || !strings.Contains(fmt.Sprint(recovered), `distinct non-key columns, got "role"`) {
				t.Fatalf("got %v, want the duplicate attribute rejected", recovered)
			}
		}()
		filament.NewResource[linkTeam]().AsParent().AllowPivotAttributes(teamRole{}, teamRole{})
	}()

	teams := filament.NewResource[linkTeam]().Slug("teams")
	notes := filament.NewResourceFromSource(filament.NewDataSource().Name("notes").
		Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) { return nil, nil })).
		ParentResource(teams.AsParent().AllowPivotAttributes(teamRole{}))
	if err := startupError(filament.NewPanel("notes").Resources(teams, notes)); err == nil || !strings.Contains(err.Error(), "pivot attributes require a many-to-many relationship") {
		t.Fatalf("got %v, want a data source child's pivot attributes refused", err)
	}

	// Calling it without attributes removes them.
	if err := register("Reports"); err != nil {
		t.Fatal(err)
	}
}

func TestRelatedRecordActionsOnlyWritePivotValuesThatTheActionAllowsOnAManyToManyRelationship(t *testing.T) {
	teams := filament.NewResource[linkTeam]().Slug("teams")
	create := actions.NewCreateAction()
	members := filament.NewResource[linkMember]().Slug("members").ParentResource(teams.AsParent().Relationship("Memberships")).
		Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(create)
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := model.Create(ctx, &linkTeam{ID: 7}); err != nil {
		t.Fatal(err)
	}
	_, err := create.ForParent(7).RunCreate(ctx, members, pivotInput("Ada", map[string]any{"role": "manager"}))
	assertStatus(t, err, 422)

	// A field never grants a write by itself.
	field := actions.NewCreateAction().Relationship[linkTeam]("Memberships", &linkTeam{ID: 7}).
		Schema(filament.NewSchema(forms.NewTextInput("name"), forms.NewSelectFromPivotAttribute(teamRole{})))
	if _, err := field.RunRecord[linkMember](ctx, pivotInput("Ada", map[string]any{"role": "manager"})); err == nil || !strings.Contains(err.Error(), "AllowPivotAttributes") {
		t.Fatalf("got %v, want the field's attribute to be allowed on the action", err)
	}
	for relationship, message := range map[string]string{"Reports": "many-to-many", "Members": "join model"} {
		standalone := actions.NewCreateAction().Relationship[linkTeam](relationship, &linkTeam{ID: 7}).
			Schema(filament.NewSchema(forms.NewTextInput("name"))).
			AllowPivotAttributes(teamRole{})
		if _, err := standalone.RunRecord[linkMember](ctx, map[string]any{"name": "Ada"}); err == nil || !strings.Contains(err.Error(), message) {
			t.Fatalf("got %v for %s, want %q", err, relationship, message)
		}
	}
	client.AssertDatabaseCount("link_members", 0).AssertDatabaseCount("team_links", 0)
}

type teamRoleWithLead struct{}

func (teamRoleWithLead) Attribute() *filament.Attribute {
	return filament.NewAttribute("role").Rules([]validation.Rule{rule.Required, rule.String}).
		Options([]filament.SelectOption{filament.NewSelectOption("manager", "Manager"), filament.NewSelectOption("contributor", "Contributor"), filament.NewSelectOption("lead", "Lead")})
}

func TestRelatedRecordActionsCompareTheRoleWithTheLinkWhenAnotherEditSavedFirst(t *testing.T) {
	edit := actions.NewEditAction().AllowPivotAttributes(teamRoleWithLead{}).
		Schema(filament.NewSchema(forms.NewTextInput("name").Required(true), forms.NewSelectFromPivotAttribute(teamRoleWithLead{})))
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").ParentResource(teams.AsParent().Relationship("Memberships")).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).Actions(edit)
	member := &linkMember{ID: 1, Name: "Ada"}
	registered, err := actions.Lookup(members, "edit")
	if err != nil {
		t.Fatal(err)
	}
	subject := filament.NewSubject[linkMember]().ResolveUsing(func(*filament.Context) (*linkMember, error) { return member, nil })
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(registered.Subject(subject))})
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, member); err != nil {
		t.Fatal(err)
	}
	if err := model.AttachWith(ctx, &linkTeam{ID: 7}, map[int64]db.Values{member.ID: {"role": "manager"}}, "memberships"); err != nil {
		t.Fatal(err)
	}
	url := client.Get("/admin/teams/7").AssertOK().Prop[string]("page.methodsUrl")
	open := func() string {
		return editActionBaseline(t, client.PostJSON(url, relationshipRequest("edit", "prepareSurface", nil)))
	}
	save := func(baseline string, state map[string]any) *webtest.Response {
		return client.PostJSON(url, saveEditAction("headerActions.edit", baseline, state)).AssertOK()
	}

	// As with the member's name, a role the draft didn't change keeps the saved one.
	stale := open()
	save(open(), map[string]any{"name": "Ada", "pivot.role": "contributor"}).AssertJSONPath("result.completion.close", true)
	save(stale, map[string]any{"name": "Bea", "pivot.role": "manager"}).AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": "Bea"}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 7, "member_id": member.ID, "role": "contributor"})

	// A different change to the same role conflicts, and nothing is written.
	stale = open()
	save(open(), map[string]any{"name": "Bea", "pivot.role": "manager"}).AssertJSONPath("result.completion.close", true)
	save(stale, map[string]any{"name": "Cy", "pivot.role": "lead"}).
		AssertJSONPath("result.conflict.fields.0.path", "pivot.role").AssertJSONMissingPath("result.conflict.fields.1").
		AssertJSONMissingPath("result.completion")
	client.AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": "Bea"}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 7, "member_id": member.ID, "role": "manager"})
}

func TestPivotFieldsFailUnlessTheirCreateOrEditActionAllowsTheAttribute(t *testing.T) {
	// A pivot field outside a related create or edit action is a configuration error.
	newPage(t, forms.NewForm("form").Schema(filament.NewSchema(forms.NewToggleFromPivotAttribute(teamRole{})))).
		Get(editPage).AssertServerError()

	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Memberships", "name").AuthorizeOptionUsing(canLinkMember).
		AllowPivotAttributes(teamRole{})
	attach.Schema(filament.NewSchema(attach.GetRecordSelect(), forms.NewSelectFromPivotAttribute(teamRole{})))
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(attach)
	edit := actions.NewEditAction().Schema(filament.NewSchema(forms.NewTextInput("name"), forms.NewSelectFromPivotAttribute(teamRole{})))
	members := filament.NewResource[linkMember]().Slug("members").ParentResource(teams.AsParent().Relationship("Memberships")).
		Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(edit)
	member := &linkMember{ID: 1, Name: "Ada", Allowed: true}
	registered, err := actions.Lookup(members, "edit")
	if err != nil {
		t.Fatal(err)
	}
	subject := filament.NewSubject[linkMember]().ResolveUsing(func(*filament.Context) (*linkMember, error) { return member, nil })
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(registered.Subject(subject))})
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := model.Create(ctx, &linkTeam{ID: 7}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, member); err != nil {
		t.Fatal(err)
	}
	if err := model.AttachWith(ctx, &linkTeam{ID: 7}, map[int64]db.Values{member.ID: {"role": "manager"}}, "memberships"); err != nil {
		t.Fatal(err)
	}
	// Opening an edit form whose action doesn't allow the attribute fails rather than hiding the field.
	url := client.Get("/admin/teams/7").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(url, relationshipRequest("edit", "prepareSurface", nil)).AssertServerError()
	// Attaching takes pivot values beside the record select, never from a pivot field.
	if err := model.Create(ctx, &linkMember{ID: 2, Name: "Bea", Allowed: true}); err != nil {
		t.Fatal(err)
	}
	if _, err := attach.RunRelationship(ctx, teams, 7, map[string]any{"recordId": "2", "role": "manager"}); err == nil || !strings.Contains(err.Error(), "AllowPivotAttributes") {
		t.Fatalf("got %v, want the attach form's pivot field rejected", err)
	}
	client.AssertDatabaseCount("team_links", 1)
}

type teamEditor struct{}

func (teamEditor) Attribute() *filament.Attribute { return filament.NewAttribute("editor") }

func TestRelatedRecordActionsFillAndSaveAToggleBuiltFromAPivotAttribute(t *testing.T) {
	edit := actions.NewEditAction().AllowPivotAttributes(teamEditor{}).
		Schema(filament.NewSchema(forms.NewToggleFromPivotAttribute(teamEditor{})))
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").ParentResource(teams.AsParent().Relationship("Memberships")).
		Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(edit)
	member := &linkMember{ID: 1, Name: "Ada"}
	registered, err := actions.Lookup(members, "edit")
	if err != nil {
		t.Fatal(err)
	}
	subject := filament.NewSubject[linkMember]().ResolveUsing(func(*filament.Context) (*linkMember, error) { return member, nil })
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(registered.Subject(subject))})
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, member); err != nil {
		t.Fatal(err)
	}
	if err := model.AttachWith(ctx, &linkTeam{ID: 7}, map[int64]db.Values{member.ID: {"editor": false}}, "memberships"); err != nil {
		t.Fatal(err)
	}
	url := client.Get("/admin/teams/7").AssertOK().Prop[string]("page.methodsUrl")
	open := client.PostJSON(url, relationshipRequest("edit", "prepareSurface", nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.0.props.label", "Editor").
		AssertJSONPath("result.schema.0.props.state", map[string]any{"pivot.editor": false})
	client.PostJSON(url, saveEditAction("headerActions.edit", editActionBaseline(t, open), map[string]any{"pivot.editor": true})).
		AssertOK().AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("team_links", db.Values{"team_id": 7, "member_id": member.ID, "editor": true}).
		AssertDatabaseHas("link_members", db.Values{"id": member.ID, "name": "Ada"})
}

func TestRelatedRecordActionsCreateAMemberWithTheDefaultRoleThatALockedFieldEchoes(t *testing.T) {
	create := actions.NewCreateAction().AllowPivotAttributes(teamRole{}).
		Schema(filament.NewSchema(forms.NewTextInput("name").Required(true), forms.NewSelectFromPivotAttribute(teamRole{}).Default("contributor")))
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").ParentResource(teams.AsParent().Relationship("Memberships")).
		Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(create)
	registered, err := actions.Lookup(members, "create")
	if err != nil {
		t.Fatal(err)
	}
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(registered)})
	// The caller may view the role on team 7 but not change it.
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 3})
	if err := db.Table("link_teams").Insert(client.Context(), db.Values{"id": 7}); err != nil {
		t.Fatal(err)
	}
	url := client.Get("/admin/teams/7").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(url, relationshipRequest("create", "prepareSurface", nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.1.props.disabled", true).
		AssertJSONPath("result.schema.0.props.state", map[string]any{"name": "", "pivot.role": "contributor"})
	client.PostJSON(url, relationshipRequest("create", "applySurface", call("form", "submit", nil, pivotInput("Ada", map[string]any{"role": "contributor"})))).
		AssertOK().AssertJSONMissingPath("result.errors").AssertJSONPath("result.completion.close", true)
	// As when attaching, a caller who can't assign the role adds the member without one.
	client.AssertDatabaseHas("link_members", db.Values{"name": "Ada"})
	if roles := teamRoles(client.Context(), t); len(roles) != 1 || roles[0]["role"].(*string) != nil {
		t.Fatalf("got %v, want a link without a role", roles)
	}
}

func TestRelatedRecordActionsOnlyRestoreDirectPivotValuesThatHaveNoField(t *testing.T) {
	hidden := func() *filament.Schema {
		return filament.NewSchema(forms.NewTextInput("name"), forms.NewToggleFromPivotAttribute(teamEditor{}).Hidden(true))
	}
	teams := filament.NewResource[linkTeam]().Slug("teams")
	members := filament.NewResource[linkMember]().Slug("members").ParentResource(teams.AsParent().Relationship("Memberships")).
		Form(filament.NewSchema(forms.NewTextInput("name"))).
		Actions(actions.NewCreateAction().AllowPivotAttributes(teamEditor{}).Schema(hidden()), actions.NewEditAction().AllowPivotAttributes(teamEditor{}).Schema(hidden()))
	client := newClient(t, filament.NewPanel("admin").Resources(teams, members)).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 7}); err != nil {
		t.Fatal(err)
	}
	create, err := actions.Lookup(members, "create")
	if err != nil {
		t.Fatal(err)
	}
	edit, err := actions.Lookup(members, "edit")
	if err != nil {
		t.Fatal(err)
	}
	// A hidden field drops its value on a direct run, as it does for the member's own attributes.
	created, err := create.ForParent(7).RunCreate(ctx, members, pivotInput("Ada", map[string]any{"editor": true}))
	if err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("team_links", db.Values{"member_id": created.ID, "editor": false})
	if _, err := edit.ForParent(7).RunEdit(ctx, members, created.ID, pivotInput("Bea", map[string]any{"editor": true})); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("link_members", db.Values{"id": created.ID, "name": "Bea"}).
		AssertDatabaseCount("team_links", 1).AssertDatabaseHas("team_links", db.Values{"member_id": created.ID, "editor": false})
}
