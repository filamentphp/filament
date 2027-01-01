package feature_test

import (
	"fmt"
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
	panel := app.Panel(workspaces, workspace.Countries())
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
	admin := client.Create(factories.User.State(factories.Admin))
	client.Create(factories.Organization.For(admin, "user"))
	north := client.Create(factories.Organization.For(admin, "user"))

	filamenttest.Page(t, client.ActingAs(&admin), "/workspace/"+north.Slug+"/projects").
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

func TestProjectPagesManageTasksOnlyUnderAProjectInTheCurrentWorkspace(t *testing.T) {
	client := tests.New(t)
	admin := client.Create(factories.User.State(factories.Admin))
	north := client.Create(factories.Organization.For(admin, "user"))
	east := client.Create(factories.Organization)
	launch := models.Project{Name: "Launch", Owner: admin.AuthIdentifier(), OrganizationID: &north.ID}
	other := models.Project{Name: "Elsewhere", Owner: admin.AuthIdentifier(), OrganizationID: &east.ID}
	for _, project := range []*models.Project{&launch, &other} {
		if err := model.Create(client.Context(), project); err != nil {
			t.Fatal(err)
		}
	}
	draft := models.Task{ProjectID: other.ID, Name: "Draft"}
	if err := model.Create(client.Context(), &draft); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&admin)
	projectPath := fmt.Sprintf("/workspace/%s/projects/%d", north.Slug, launch.ID)

	page := filamenttest.Page(t, member, projectPath+"/edit").AssertOK()
	page.AssertActionExists("tasks", func(props map[string]any) bool {
		return props["url"] == page.Response.Request.Root()+projectPath+"/tasks"
	})
	filamenttest.Page(t, member, projectPath+"/tasks/create").
		FillForm(map[string]any{"name": "Publish"}).
		SubmitForm().
		AssertHasNoFormErrors()
	client.AssertDatabaseHas("tasks", db.Values{"project_id": launch.ID, "name": "Publish"})
	publish, err := db.Table("tasks").WhereEq("project_id", launch.ID).Value[int64](client.Context(), "id")
	if err != nil {
		t.Fatal(err)
	}

	list := filamenttest.Page(t, member, projectPath+"/tasks").AssertOK()
	list.AssertActionExists("createTask", func(props map[string]any) bool {
		return props["url"] == list.Response.Request.Root()+projectPath+"/tasks/create"
	})

	// The task pages lead back to the project's tasks page, which lists them.
	member.Get(fmt.Sprintf("%s/tasks/%d/edit", projectPath, publish)).AssertOK().
		AssertProp("page.title", "Edit Publish - Launch").
		AssertProp("page.breadcrumbs.1.label", "Launch").
		AssertProp("page.breadcrumbs.1.url", projectPath).
		AssertProp("page.breadcrumbs.2.label", "Tasks").
		AssertProp("page.breadcrumbs.2.url", projectPath+"/tasks")

	// The wrong project, a missing project and a project the user can no longer reach.
	filamenttest.Page(t, member, fmt.Sprintf("%s/tasks/%d/edit", projectPath, draft.ID)).Response.AssertNotFound()
	filamenttest.Page(t, member, fmt.Sprintf("/workspace/%s/projects/%d/tasks", north.Slug, other.ID)).Response.AssertNotFound()
	filamenttest.Page(t, member, fmt.Sprintf("/workspace/%s/projects/999/tasks", north.Slug)).Response.AssertNotFound()

	if _, err := db.Table("organizations").WhereEq("id", north.ID).Update(client.Context(), db.Values{"user_id": east.UserID}); err != nil {
		t.Fatal(err)
	}
	filamenttest.Page(t, member, projectPath+"/tasks").Response.AssertNotFound()
}
