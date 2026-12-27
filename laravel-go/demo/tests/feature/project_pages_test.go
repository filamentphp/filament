package feature_test

import (
	"testing"

	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/database/factories"
	"app/filament/app"
	"app/filament/workspace"
	"app/models"
	"app/tests"
)

func TestProjectPagesOnlyOpenForAuthorizedMembers(t *testing.T) {
	client := tests.New(t)
	admin := client.Create(factories.User.State(factories.Admin))
	north := client.Create(factories.Organization.For(admin, "user"))
	member := client.Create(factories.User)
	client.Create(factories.Organization.For(member, "user"))
	workspaces := workspace.Panel()
	panel := app.Panel(workspaces)
	projects, err := workspaces.Resource("projects")
	if err != nil {
		t.Fatal(err)
	}
	projectURL, err := projects.URL().Tenant(&north).Build(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	templates, err := panel.Resource("project-templates")
	if err != nil {
		t.Fatal(err)
	}
	templateURL, err := templates.URL().Build(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	organizations, err := panel.Resource("organizations")
	if err != nil {
		t.Fatal(err)
	}
	organizationURL, err := organizations.URL().Build(client.Context())
	if err != nil {
		t.Fatal(err)
	}

	filamenttest.Page(t, client, templateURL).Response.AssertUnauthorized()
	filamenttest.Page(t, client.ActingAs(&member), templateURL).AssertOK()
	filamenttest.Page(t, client.ActingAs(&member), organizationURL).Response.AssertForbidden()
	filamenttest.Page(t, client.ActingAs(&member), projectURL).Response.AssertNotFound()
	filamenttest.Page(t, client.ActingAs(&admin), projectURL).AssertOK()
}

func TestProjectPagesSaveTheValidatedBriefOnlyInTheSelectedWorkspace(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin")
	admin, err := model.Query[models.User]().WhereEq("email", "admin@example.com").Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	north, err := model.Query[models.Organization]().WhereEq("slug", "north").Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}

	filamenttest.Page(t, client.ActingAs(&admin), "/workspace/north/projects").
		AssertOK().
		AssertSchemaExists("project").
		FillForm(map[string]any{"name": "Launch"}).
		SubmitForm().
		AssertHasFormErrors("brief.summary").
		AssertHasNoFormErrors("name").
		FillForm(map[string]any{"brief.summary": "Open the pier"}).
		SubmitForm().
		AssertHasNoFormErrors()
	client.AssertDatabaseCount("projects", 1).AssertDatabaseHas("projects", db.Values{"name": "Launch", "organization_id": north.ID})
	client.AssertDatabaseHas("project_briefs", db.Values{"summary": "Open the pier"})
}

func TestProjectPagesEditTheRemainingTaskAfterRemovingTheFirst(t *testing.T) {
	client := tests.AsAdmin(t)
	filamenttest.Page(t, client, "/admin/projects").
		AssertOK().
		FillForm(map[string]any{"name": "Release", "tasks.0.name": "Draft"}).
		AddRepeaterItem("tasks").
		SubmitForm().
		AssertHasFormErrors("tasks.1.name").
		RemoveRepeaterItem("tasks", 1).
		AssertHasNoFormErrors().
		AddRepeaterItem("tasks").
		FillForm(map[string]any{"tasks.1.name": "Review"}).
		SubmitForm().
		AssertHasNoFormErrors().
		RemoveRepeaterItem("tasks", 0).
		AssertSchemaStateSet(map[string]any{"tasks.0.name": "Review"}).
		FillForm(map[string]any{"tasks.0.name": "Publish"}).
		SubmitForm().
		AssertHasNoFormErrors()
	client.AssertDatabaseCount("tasks", 1).AssertDatabaseHas("tasks", db.Values{"name": "Publish"})
}

func TestProjectPagesReturnTheAdministratorToTheRequestedPageAfterLogin(t *testing.T) {
	client := tests.New(t)
	admin := client.Create(factories.User.State(factories.Admin))
	filamenttest.Page(t, client, "/admin/projects").AssertRedirect("/admin/login")
	filamenttest.Page(t, client, "/admin/login").
		FillForm(map[string]any{"email": admin.Email, "password": "incorrect"}).
		SubmitForm().
		AssertHasFormErrors("email").
		AssertSchemaStateSet(map[string]any{"email": admin.Email, "password": nil}).
		FillForm(map[string]any{"password": "password"}).
		SubmitForm().
		AssertHasNoFormErrors().
		AssertRedirect("/admin/projects").Response.AssertAuthenticatedAs(&admin)
}

func TestProjectPagesRegisterAWorkspaceAndEditOnlyItsOwnProfile(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin")
	user := client.Create(factories.User)
	member := client.ActingAs(&user)
	filamenttest.Page(t, member, "/workspace").AssertRedirect("/workspace/new")
	registration := filamenttest.Page(t, member, "/workspace/new").
		AssertFormFieldExists("name", func(props map[string]any) bool { return props["required"] == true }).
		SubmitForm().
		AssertHasFormErrors(map[string]string{"name": "The name field is required."}).
		FillForm(map[string]any{"name": "East"}).
		SubmitForm().
		AssertHasNoFormErrors()
	east, err := model.Query[models.Organization]().WhereBelongsTo(&user, "user").Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	path := "/workspace/" + east.Slug
	registration.AssertRedirect(path + "/projects/list")

	filamenttest.Page(t, member, path+"/profile").
		AssertSchemaStateSet(map[string]any{"name": "East"}).
		FillForm(map[string]any{"name": "East studio"}).
		SubmitForm().
		AssertHasNoFormErrors().
		AssertRedirect(path + "/profile")
	client.AssertDatabaseHas("organizations", db.Values{"slug": east.Slug, "name": "East studio"})
	filamenttest.Page(t, member, "/workspace/north/profile").Response.AssertNotFound()
}
