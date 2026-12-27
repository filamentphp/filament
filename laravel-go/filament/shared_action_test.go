package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"net/url"
	"os"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

type projectUser struct {
	ID, OrganizationID int64
	Editor             bool
}

func (p projectUser) AuthIdentifier() string {
	return strconv.FormatInt(p.ID, 10)
}

func (projectUser) AuthPassword() string {
	return ""
}

func (projectUser) AuthRememberToken() string {
	return ""
}

type renameInput struct {
	Name string `json:"name"`
}

func renameProject(ctx context.Context, record *project, input renameInput) (*project, error) {
	if err := auth.Allow(auth.User[projectUser](ctx).Editor); err != nil {
		return nil, err
	}
	name := strings.TrimSpace(input.Name)
	if strings.EqualFold(name, "admin") {
		var invalid validation.Errors
		invalid.Add("name", "Choose another name.")

		return nil, &web.InputError{Fields: invalid}
	}
	record.Name = name

	return record, model.Save(ctx, record)
}

func scopedProjects() *filament.Resource[project] {
	return filament.NewResource[project]().
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", auth.User[projectUser](ctx).OrganizationID)
		}).
		List(filament.NewRecordList().Where("id", 99)).
		AuthorizeRecordUsing(func(context.Context, *project) error { return auth.Allow(false) })
}

type sharedActionCase struct {
	Name, Reserved, Error, Input, Saved string
	DefaultLimit, QuickLimit            int
}

func sharedActionExample(t *testing.T) sharedActionCase {
	t.Helper()
	fixture, err := os.ReadFile("../../conformance/shared-actions.json")
	if err != nil {
		t.Fatal(err)
	}
	var example sharedActionCase
	if err := json.Unmarshal(fixture, &example); err != nil {
		t.Fatal(err)
	}

	return example
}

func TestSharedActionRunsAgainstAFreshScopedModelIndependentlyOfReadsAndUI(t *testing.T) {
	example := sharedActionExample(t)
	fail := func(*filament.Context) error { panic("UI hook ran") }
	rename := actions.NewAction("rename").Before(fail).After(fail).AuthorizeUsing(fail).DatabaseTransaction(true).
		Schema(func(*filament.Context) ([]filament.Component, error) { panic("UI schema ran") }).
		Handler(func(ctx context.Context, record *project, input renameInput) (*project, error) {
			if db.InTransaction(ctx) {
				t.Error("Run opened a UI transaction")
			}

			return renameProject(ctx, record, input)
		})
	currentName := actions.NewAction("currentName").RecordHandler(func(_ context.Context, record *project) (string, error) {
		return record.Name, nil
	})
	projects := scopedProjects().Actions(rename, currentName)
	client := newClient(t, filament.NewPanel("studio").Pages().Resources(projects))
	client.Get("/studio/projects/rename").AssertNotFound()
	if _, err := rename.Run(client.Context(), projects, 42, renameInput{}); !errors.Is(err, auth.ErrUnauthenticated) {
		t.Fatalf("got %v, want an unauthenticated error", err)
	}
	ctx := auth.WithUser(client.Context(), &projectUser{ID: 10, OrganizationID: 7, Editor: true})
	if err := model.Create(ctx, &project{ID: 42, OrganizationID: 7, Name: "Original"}); err != nil {
		t.Fatal(err)
	}
	if record, err := projects.Find(ctx, 42); err != nil || record != nil {
		t.Fatalf("got %+v, %v, want a denied detail read", record, err)
	}
	if page, err := projects.Paginate(ctx); err != nil || recordTotal(t, page) != 0 {
		t.Fatalf("got %+v, %v, want an empty list", page, err)
	}
	projects.AuthorizeResourceUsing(func(context.Context) error { panic("read policy ran") })
	saved, err := rename.Run(ctx, projects, "42", renameInput{Name: example.Input})
	if err != nil || saved.ID != 42 || saved.Name != example.Saved || saved.OrganizationID != 7 {
		t.Fatalf("got %+v, %v, want the saved project", saved, err)
	}
	if name, err := currentName.Run(ctx, projects, 42); err != nil || name != example.Saved {
		t.Fatalf("got %q, %v, want %q", name, err, example.Saved)
	}
	viewer := auth.WithUser(ctx, &projectUser{ID: 11, OrganizationID: 7})
	_, err = rename.Run(viewer, projects, 42, renameInput{Name: "Rejected"})
	if _, denied := errors.AsType[*auth.Denial](err); !denied {
		t.Fatalf("got %v, want the application denial", err)
	}
	if _, err := db.Table("projects").WhereEq("id", 42).Update(ctx, db.Values{"organization_id": 8}); err != nil {
		t.Fatal(err)
	}
	_, err = rename.Run(ctx, projects, 42, renameInput{Name: "Moved"})
	if _, missing := errors.AsType[*db.NotFoundError](err); !missing {
		t.Fatalf("got %v, want a scoped lookup miss", err)
	}
	if fresh, err := model.Find[project](ctx, 42); err != nil || fresh.Name != example.Saved || fresh.OrganizationID != 8 {
		t.Fatalf("got %+v, %v, want only the authorized write", fresh, err)
	}
}

func TestSharedActionPlacementsValidateIndependentlyAndKeepTheModelOffTheWire(t *testing.T) {
	example := sharedActionExample(t)
	modal := schemas.NewModal().Heading("Rename project")
	rename := actions.NewAction("rename").
		Schema([]filament.Component{forms.NewTextInput("name").Required(true).MaxLength(80)}).
		Modal(modal).
		Handler(renameProject)
	projects := scopedProjects().Actions(rename)
	modal.Heading("Changed after registration")
	panel := filament.NewPanel("studio").Resources(projects)
	resource, err := panel.Resource("projects")
	if err != nil {
		t.Fatal(err)
	}
	subject := filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) {
		return &project{ID: 42, Name: "Stale"}, nil
	})
	normal, err := actions.Lookup(resource, example.Name)
	if err != nil {
		t.Fatal(err)
	}
	quick, err := actions.Lookup(projects, example.Name)
	if err != nil {
		t.Fatal(err)
	}
	quick.Link().Modal(schemas.NewModal().Heading("Quick rename")).
		Schema([]filament.Component{forms.NewTextInput("name").Required(true).MaxLength(40)})
	client := newClient(t, panel.Pages(
		filament.NewPage("projects").Content([]filament.Component{normal.Subject(subject)}),
		filament.NewPage("quick").Content(filament.NewSchema(quick).Subject(subject)),
	))
	editor := client.ActingAs(&projectUser{ID: 10, OrganizationID: 7, Editor: true})
	ctx := editor.Context()
	if err := model.Create(ctx, &project{ID: 42, OrganizationID: 7, Name: "Original"}); err != nil {
		t.Fatal(err)
	}
	submit := func(name string) map[string]any {
		return call(example.Name, "applySurface", map[string]any{
			"surface": "modal", "key": "modal", "mount": map[string]any{"key": 99},
			"request": call("form", "submit", map[string]any{}, map[string]any{"name": name}),
		}, nil)
	}
	client.PostJSON("/studio/projects", submit("Guest")).AssertUnauthorized()
	for _, test := range []struct {
		url, trigger, heading string
		limit                 int
	}{
		{"/studio/projects", "button", "Rename project", example.DefaultLimit},
		{"/studio/quick", "link", "Quick rename", example.QuickLimit},
	} {
		editor.Get(test.url).AssertOK().AssertProp("page.schema.0.props.trigger", test.trigger).
			AssertProp("page.schema.0.surfaces.modal.props.heading", test.heading)
		name := strings.Repeat("x", test.limit)
		editor.PostJSON(test.url, call(example.Name, "action", map[string]any{"name": name}, nil)).AssertNotFound()
		editor.PostJSON(test.url, submit(name+"x")).AssertOK().AssertJSONStructure(map[string]any{"result": map[string]any{"errors": []any{"name"}}})
		editor.PostJSON(test.url, submit(name)).AssertOK().AssertJSONPath("result.result", nil)
		editor.PostJSON(test.url, submit(example.Reserved)).AssertOK().AssertJSONPath("result.errors.name", example.Error)
		if fresh, err := model.Find[project](ctx, 42); err != nil || fresh.Name != name || fresh.OrganizationID != 7 {
			t.Fatalf("got %+v, %v, want the %d-character name on the scoped model", fresh, err, test.limit)
		}
	}
	if _, err := rename.Run(ctx, projects, 42, renameInput{Name: "Import"}); err != nil {
		t.Fatal(err)
	}
	client.ActingAs(&projectUser{ID: 11, OrganizationID: 7}).PostJSON("/studio/projects", submit("Viewer")).AssertForbidden()
	if _, err := db.Table("projects").WhereEq("id", 42).Update(ctx, db.Values{"organization_id": 8}); err != nil {
		t.Fatal(err)
	}
	editor.PostJSON("/studio/projects", submit("Moved")).AssertNotFound()
	client.AssertDatabaseHas("projects", db.Values{"id": 42, "name": "Import", "organization_id": 8})
}

func TestSharedActionUsesTheSignedInUserToAuthorizeChangesToAnotherUser(t *testing.T) {
	suspend := actions.NewAction("suspend").RecordHandler(func(ctx context.Context, target *panelUser) (bool, error) {
		if err := auth.Allow(auth.User[panelUser](ctx).Membership == "editor"); err != nil {
			return false, err
		}
		target.Membership = "suspended"

		return true, model.Save(ctx, target)
	})
	users := filament.NewResource[panelUser]().Actions(suspend)
	action, err := actions.Lookup(users, "suspend")
	if err != nil {
		t.Fatal(err)
	}
	target := panelUser{Name: "Sam", Email: "sam@example.com", Membership: "editor"}
	action.Subject(filament.NewSubject[panelUser]().ResolveUsing(func(*filament.Context) (*panelUser, error) {
		return &target, nil
	}))
	panel := loginPanel("staff").CanAccessPanel(true).Registration().Resources(users).
		Pages(filament.NewPage("users").Content([]filament.Component{action}))
	client := newClient(t, panel).WithoutRedirects()
	if err := model.Create(client.Context(), &target); err != nil {
		t.Fatal(err)
	}
	client.Post("/staff/register", url.Values{
		"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"example password"},
	}).AssertAuthenticated()
	request := call("suspend", "action", nil, nil)
	client.PostJSON("/staff/users", request).AssertForbidden()
	client.AssertDatabaseHas("panel_users", db.Values{"id": target.ID, "membership": "editor"})

	if _, err := db.Table("panel_users").WhereEq("email", "asha@example.com").Update(client.Context(), db.Values{"membership": "editor"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON("/staff/users", request).AssertOK()
	client.AssertDatabaseHas("panel_users", db.Values{"id": target.ID, "membership": "suspended"})
	client.AssertDatabaseHas("panel_users", db.Values{"email": "asha@example.com", "membership": "editor"})
}

func TestSharedActionsWithoutRecordsUseTheCallerAndRequireTheExactRegistration(t *testing.T) {
	ctx := auth.WithUser(t.Context(), &projectUser{ID: 10, OrganizationID: 7})
	sync := actions.NewAction("sync").ContextHandler(func(ctx context.Context) (int64, error) {
		return auth.User[projectUser](ctx).OrganizationID, nil
	})
	other := actions.NewAction("sync").InputHandler(func(ctx context.Context, offset int64) (int64, error) {
		return auth.User[projectUser](ctx).OrganizationID + offset, nil
	})
	panel := filament.NewPanel("studio").Actions(sync)
	projects := scopedProjects().Actions(other)
	if tenant, err := other.Run(ctx, projects, 2); err != nil || tenant != 9 {
		t.Fatalf("got %d, %v, want tenant plus offset 9", tenant, err)
	}
	if _, err := other.Run(ctx, panel, 2); err == nil {
		t.Fatal("accepted a different handler under the same name")
	}
	placement, err := actions.Lookup(projects, "sync")
	if err != nil {
		t.Fatal(err)
	}
	for _, configure := range []func(){
		func() { panel.Actions(sync, other) },
		func() { panel.Actions(actions.NewAction(" ")) },
		func() { panel.Actions(actions.NewAction("rename").Handler(renameProject)) },
		func() { panel.Actions(placement) },
	} {
		func() {
			defer func() {
				if recover() == nil {
					t.Error("accepted an invalid action registration")
				}
			}()
			configure()
		}()
	}
	if tenant, err := sync.Run(ctx, panel); err != nil || tenant != 7 {
		t.Fatalf("got %d, %v, want tenant 7", tenant, err)
	}
	panel.Actions(other)
	if _, err := sync.Run(ctx, panel); err == nil {
		t.Fatal("ran a stale handle")
	}
	projects.Actions(sync)
	if tenant, err := sync.Run(ctx, projects); err != nil || tenant != 7 {
		t.Fatalf("got %d, %v, want tenant 7 on the resource", tenant, err)
	}
	if _, err := actions.Lookup(panel.Actions(), "sync"); err == nil {
		t.Fatal("found a cleared action")
	}
}

func TestSharedActionBindingsNeverUseOpeningArgumentsAsSubmittedInput(t *testing.T) {
	var received []map[string]string
	syncCatalogue := func(_ context.Context, input map[string]string) (int, error) {
		received = append(received, input)

		return len(received), nil
	}
	direct := actions.NewAction("direct").InputHandler(syncCatalogue)
	form := actions.NewAction("sync").
		FillForm(func(*filament.Context) (any, error) { panic("inherited fill ran") }).
		Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
		InputHandler(syncCatalogue)
	registered := []filament.RegisteredAction{direct, form}
	panel := filament.NewPanel("admin").Actions(registered...)
	type wrappedPanel struct{ *filament.Panel }
	lookup := func(name string) *actions.Action {
		action, err := actions.Lookup(wrappedPanel{panel}, name)
		if err != nil {
			t.Fatal(err)
		}

		return action
	}
	custom := lookup("direct").Key("custom").Action(filament.NewWriteMethod(func(ctx *filament.Context, args map[string]string) (any, error) {
		count, err := direct.Run(ctx, panel, map[string]string{"name": strings.TrimSpace(args["title"])})
		if err == nil && count > 0 {
			ctx.PartialSuccess("More to sync.")
		}

		return nil, err
	}))
	calls := 0
	button := lookup("direct").Before(func(*filament.Context) error {
		calls++

		return nil
	})
	other := filament.NewPanel("other").Pages(filament.NewPage("edit").Content([]filament.Component{button}))
	client := newClient(t, other, panel.Pages(filament.NewPage("edit").Content([]filament.Component{
		button, lookup("sync").WithoutSchema().WithoutFillForm(), custom,
		lookup("sync").Key("form").WithoutFillForm(),
	}))).ActingAs(&projectUser{ID: 10})
	client.PostJSON("/other/edit", call("direct", "action", nil, nil)).AssertNotFound()
	client.PostJSON(methodsURL, call("form", "action", map[string]any{"name": "Ignored"}, nil)).AssertNotFound()
	for _, key := range []string{"direct", "sync", "custom"} {
		response := client.PostJSON(methodsURL, call(key, "action", map[string]any{"title": " Imported "}, nil)).AssertOK().AssertJSONPath("result", nil)
		if key == "custom" {
			response.AssertJSONPath("outcome", "partialSuccess").AssertJSONPath("message", "More to sync.")
		}
	}
	panel.Actions()
	client.PostJSON(methodsURL, call("direct", "action", nil, nil)).AssertNotFound()
	if calls != 1 {
		t.Fatalf("got %d calls to Before, want 1", calls)
	}
	assertJSONEqual(t, received, []map[string]string{{}, {}, {"name": "Imported"}})
}
