package feature_test

import (
	"fmt"
	"net/url"
	"testing"

	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func TestResourceListsShareTemplatesAndOnlyShowAdministratorsTheirOwnWorkspaces(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin")
	client.Create(factories.Organization)
	user := client.Create(factories.User)
	client.WithHeader("Accept", "application/json").Get("/app/project-templates").AssertUnauthorized()
	member := client.ActingAs(&user)
	member.Get("/app/countries").AssertOK().
		AssertProp("page.title", "Countries").
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "Brazil").
		AssertProp("page.schema.0.props.total", 6)
	member.PostJSON("/app/countries", map[string]any{
		"component": "countries", "method": "getRecords", "arguments": map[string]any{"search": "Japan"},
	}).AssertOK().AssertJSONPath("result.records.0.key", "jp").AssertJSONPath("result.total", 1)
	member.Get("/app/project-templates").AssertOK().
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "Design review").
		AssertProp("page.schema.0.props.records.1.cells.0.props.state", "Product launch").
		AssertProp("page.schema.0.props.records.2.cells.0.props.state", "Team retreat")
	member.Get("/app/organizations").AssertForbidden()
	member.PostJSON("/app/organizations", map[string]any{"component": "organizations", "method": "getRecords"}).AssertForbidden()

	client.Post("/workspace/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()
	page := client.Get("/app/organizations").AssertOK().
		AssertProp("page.title", "Workspaces").
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "north").
		AssertProp("page.schema.0.props.records.1.cells.0.props.state", "south").
		AssertProp("page.schema.0.props.total", 2)
	client.PostJSON("/app/organizations", map[string]any{
		"component": "organizations", "method": "openRecord", "arguments": map[string]any{"key": page.Prop[string]("page.schema.0.props.records.1.key")},
	}).AssertOK().AssertJSONPath("result", page.Request.Root()+"/workspace/south/projects/list")
}

func TestWorkspaceOwnersCanAttachAdministratorsWithoutGrantingTenantAccess(t *testing.T) {
	client := tests.New(t, laraveltest.Env(map[string]string{"APP_LOCALE": "ar"}))
	owner := client.Create(factories.User.State(factories.Admin))
	admin := client.Create(factories.User.State(factories.Admin))
	user := client.Create(factories.User)
	workspace := client.Create(factories.Organization.For(owner, "user"))
	page := filamenttest.Page(t, client.ActingAs(&owner), "/app/organizations").AssertOK().
		MountAction(filamenttest.NewTestAction("attach").Table(workspace))
	page.Response.AssertOK().AssertJSONPath("result.heading", "إرفاق عضو").
		AssertJSONPath("result.schema.0.schema.0.props.label", "العضو").
		AssertJSONPath("result.schema.0.schema.1.props.label", "الدور").
		AssertJSONPath("result.schema.0.schema.1.props.options.0.label", "مدير").
		AssertJSONPath("result.schema.0.schema.1.props.options.1.label", "مساهم")
	page.FillForm(map[string]any{"recordId": user.AuthIdentifier(), "role": "manager"}).
		CallMountedAction().AssertHasActionErrors("recordId").
		FillForm(map[string]any{"recordId": admin.AuthIdentifier(), "role": "owner"}).
		CallMountedAction().AssertHasActionErrors("role").
		FillForm(map[string]any{"recordId": admin.AuthIdentifier(), "role": "manager"}).
		CallMountedAction().AssertActionOutcome("success")
	client.AssertDatabaseCount("organization_user", 1).
		AssertDatabaseHas("organization_user", db.Values{"organization_id": workspace.ID, "user_id": admin.ID, "role": "manager"})
	client.ActingAs(&admin).Get("/workspace/" + workspace.Slug + "/projects").AssertNotFound()
}

func TestWorkspaceMembershipRolesStaySeparateFromWorkspaceAccess(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin")
	admin, err := model.Query[models.User]().WhereEq("email", "admin@example.com").Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	colleague, err := model.Query[models.User]().WhereEq("email", "colleague@example.com").Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	owner := client.ActingAs(&admin)
	workspaces := map[string]models.Organization{}
	for _, slug := range []string{"north", "south"} {
		workspace, err := model.Query[models.Organization]().WhereEq("slug", slug).Sole(client.Context())
		if err != nil {
			t.Fatal(err)
		}
		workspaces[slug] = workspace
		filamenttest.Page(t, owner, "/app/organizations").AssertOK().
			MountAction(filamenttest.NewTestAction("attach").Table(workspace)).
			FillForm(map[string]any{"recordId": colleague.AuthIdentifier(), "role": "manager"}).
			CallMountedAction().AssertActionOutcome("success")
		client.AssertDatabaseHas("organization_user", db.Values{"organization_id": workspace.ID, "user_id": colleague.ID, "role": "manager"})
	}
	client.ActingAs(&colleague).Get("/workspace/north/projects").AssertNotFound()

	path := fmt.Sprintf("/app/organizations/%d", workspaces["south"].ID)
	page := owner.Get(path).AssertOK().
		AssertProp("page.schema.1.schema.0.props.columns.0.name", "name").
		AssertProp("page.schema.1.schema.0.props.columns.1.name", "pivot.role").
		AssertProp("page.schema.1.schema.0.props.records.0.cells.1.props.state", "manager")
	table := page.Prop[string]("page.schema.1.schema.0.key")
	key := colleague.AuthIdentifier()
	edit := func(method string, arguments map[string]any) map[string]any {
		return map[string]any{
			"component": fmt.Sprintf("%s.recordActions-%x.edit", table, key), "method": method, "arguments": arguments,
			"table": map[string]any{"component": table, "key": key},
		}
	}
	// The shared account's name belongs to every workspace, so the edit only changes the role.
	open := owner.PostJSON(path, edit("prepareSurface", map[string]any{"surface": "modal"})).AssertOK().
		AssertJSONPath("result.schema.0.props.state", map[string]any{"pivot.role": "manager"})
	request := map[string]any{
		"component": "form", "method": "submit", "arguments": map[string]any{},
		"state": map[string]any{"pivot.role": "contributor"},
		"editBaseline": open.JSON[struct {
			Result struct {
				Schema []struct {
					Props struct {
						EditBaseline string `json:"editBaseline"`
					} `json:"props"`
				} `json:"schema"`
			} `json:"result"`
		}]().Result.Schema[0].Props.EditBaseline,
	}
	owner.PostJSON(path, edit("applySurface", map[string]any{"surface": "modal", "key": "modal", "request": request})).
		AssertOK().AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("organization_user", db.Values{"organization_id": workspaces["south"].ID, "user_id": colleague.ID, "role": "contributor"}).
		AssertDatabaseHas("organization_user", db.Values{"organization_id": workspaces["north"].ID, "user_id": colleague.ID, "role": "manager"}).
		AssertDatabaseHas("users", db.Values{"id": colleague.ID, "name": "Demo Colleague"})

	owner.PostJSON(path, map[string]any{"component": "headerActions.attach", "method": "applySurface", "arguments": map[string]any{
		"surface": "modal", "key": "modal", "request": map[string]any{
			"component": "form", "method": "submit", "arguments": map[string]any{},
			"state": map[string]any{"recordId": admin.AuthIdentifier(), "role": "manager"},
		},
	}}).AssertOK().AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("organization_user", db.Values{"organization_id": workspaces["south"].ID, "user_id": admin.ID, "role": "manager"})
}

func TestWorkspaceRegistrationOpensTheProjectListAndRenamingKeepsTheURL(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	member := client.ActingAs(&user)
	member.Get("/workspace").AssertRedirect("/workspace/new")
	page := member.Get("/workspace/new").AssertOK().
		AssertProp("page.title", "Create workspace").
		AssertProp("panel.userMenu.groups.0.0.key", "logout")
	response := member.PostJSON(page.Prop[string]("page.methodsUrl"), map[string]any{"name": "Harbour", "slug": "forged", "user_id": 0})
	organization, err := model.Query[models.Organization]().WhereBelongsTo(&user, "user").Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if len(organization.Slug) != 26 {
		t.Fatalf("got slug %q, want a ULID", organization.Slug)
	}

	path := "/workspace/" + organization.Slug
	response.AssertRedirect(path + "/projects/list")
	profile := member.Get(path+"/profile").AssertOK().
		AssertProp("page.title", "Workspace profile").
		AssertProp("panel.tenantMenu.current.label", "Workspace").
		AssertProp("panel.tenantMenu.current.name", "Harbour").
		AssertPropMissing("panel.tenantMenu.tenants.0").
		AssertProp("panel.tenantMenu.groups.0.0.key", "profile").
		AssertProp("panel.tenantMenu.groups.0.1.key", "register").
		AssertPropMissing("panel.tenantMenu.groups.0.2")
	member.PostJSON(profile.Prop[string]("page.methodsUrl"), map[string]any{"name": "Port", "slug": "forged"}).AssertRedirect(path + "/profile")
	member.Get(path+"/projects/list").AssertOK().AssertProp("panel.tenantMenu.current.name", "Port").
		AssertProp("page.headerActions.0.hidden", true).AssertPropMissing("page.headerActions.0.props.url")
	member.Get(path + "/projects/create").AssertForbidden()
}

func TestWorkspaceProjectRelationsCheckTheWorkspaceOnEachRequest(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin").Seed("admin")
	client.Post("/workspace/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()
	project, err := model.Query[models.Project]().WhereEq("name", "Website redesign").Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	path := fmt.Sprintf("/workspace/north/projects/%d", project.ID)
	other := fmt.Sprintf("/workspace/south/projects/%d", project.ID)
	view := client.Get(path).AssertOK().AssertDontSee("Review wireframes")
	methods := view.Prop[string]("page.methodsUrl")
	load := map[string]any{"component": "relationManagerTabs.templates.relation-templates", "method": "filament:load", "form": ""}
	client.PostJSON(methods, load).AssertOK().AssertJSONPath("result.schema.0.props.total", 2).AssertSee("Design review").AssertDontSee("Team retreat")
	client.Get(path+"/edit").AssertOK().AssertProp("page.headerActions.3.props.url", view.Request.Root()+path+"/tasks")
	client.Get(path+"/tasks").AssertOK().AssertProp("page.schema.0.props.total", 3).AssertSee("Review wireframes")
	client.Get(other + "/tasks").AssertNotFound()
	if _, err := model.Query[models.Project]().WhereEq("id", project.ID).Update(client.Context(), db.Values{"organization_id": nil}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methods, load).AssertNotFound()
}

func TestWorkspaceSharesTemplatesButKeepsProjectsAndBriefsPrivate(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin").Seed("admin")
	client.Get("/workspace").AssertRedirect("/workspace/login")
	client.Post("/workspace/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()
	client.Get("/workspace").AssertRedirect("/workspace/north/projects")
	client.Get("/workspace/north/projects/list").AssertOK().
		AssertProp("panel.tenantMenu.current.name", "North").
		AssertProp("panel.tenantMenu.tenants.0.url", "/workspace/south/projects/list").
		AssertProp("panel.tenantMenu.searchable", true).
		AssertProp("panel.tenantMenu.before.0.props.label", "Workspace profile").
		AssertProp("panel.tenantMenu.groups.0.0.props.url", "/app/organizations").
		AssertProp("panel.tenantMenu.groups.0.1.props.label", "Create workspace")
	const templates = "Product launch · Design review · Team retreat"
	north := client.Get("/workspace/north/projects").AssertOK().AssertProp("page.schema.1.schema.0.props.content", templates).Prop[string]("page.methodsUrl")
	south := client.Get("/workspace/south/projects").AssertOK().AssertProp("page.schema.1.schema.0.props.content", templates).Prop[string]("page.methodsUrl")
	client.PostJSON(north, projectSubmission(map[string]any{"name": "Harbour", "brief.summary": "Pier", "owner": "forged"})).AssertOK().AssertJSONMissingPath("errors")
	client.PostJSON(south, projectSubmission(map[string]any{"name": "Station", "brief.summary": "Platform"})).AssertOK().AssertJSONMissingPath("errors")
	client.PostJSON(north, projectSubmission(map[string]any{"name": "Harbour", "brief.summary": "Jetty"})).AssertOK().AssertJSONMissingPath("errors")
	client.AssertDatabaseCount("projects", 8).AssertDatabaseCount("project_briefs", 4)
	for slug, test := range map[string]struct {
		name, summary string
		total         int
	}{
		"north": {"Harbour", "Jetty", 6},
		"south": {"Station", "Platform", 2},
	} {
		organization, err := model.Query[models.Organization]().WhereEq("slug", slug).Sole(client.Context())
		if err != nil {
			t.Fatal(err)
		}
		project, err := model.Query[models.Project]().WhereBelongsTo(&organization, "organization").WhereEq("name", test.name).Sole(client.Context())
		if err != nil {
			t.Fatal(err)
		}
		client.AssertDatabaseHas("project_briefs", db.Values{"project_id": project.ID, "summary": test.summary})
		client.Get("/workspace/"+slug+"/projects").AssertOK().AssertProp("page.schema.0.schema.0.props.state.name", project.Name)
		path := "/workspace/" + slug + "/projects/list"
		list := client.Get(path).AssertOK().
			AssertProp("page.schema.0.props.total", test.total).
			AssertProp("page.schema.0.props.records.0.cells.0.props.state", project.Name).
			AssertProp("page.headerActions.0.key", "headerActions.create").
			AssertProp("page.headerActions.1.key", "headerActions.openEditor")
		view := fmt.Sprintf("%s/workspace/%s/projects/%d", list.Request.Root(), slug, project.ID)
		client.PostJSON(list.Prop[string]("page.methodsUrl"), map[string]any{
			"component": "projects", "method": "openRecord", "arguments": map[string]any{"key": list.Prop[string]("page.schema.0.props.records.0.key")},
		}).AssertOK().AssertJSONPath("result", view)
		client.Get(view).AssertOK().AssertProp("page.title", "View "+project.Name).
			AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.state", project.Name).
			AssertProp("page.schema.0.schema.0.schema.0.schema.1.props.items.0.text", project.CreatedAt.UTC().Format("Jan 2, 2006 15:04:05")).
			AssertProp("page.headerActions.0.props.url", view+"/edit")
		page := client.Get(list.Prop[string]("page.headerActions.0.props.url")).AssertOK()
		response := client.PostJSON(page.Prop[string]("page.methodsUrl"), map[string]any{
			"component": "create", "method": "submit", "arguments": map[string]any{"requestId": "new-project"},
			"state": map[string]any{"name": "New " + slug, "brief.summary": "New brief", "owner": "forged", "organization_id": 99},
		}).AssertOK().AssertJSONPath("notifications.0.title", "Created")
		created, err := model.Query[models.Project]().WhereBelongsTo(&organization, "organization").WhereEq("name", "New "+slug).Sole(client.Context())
		if err != nil || created.Owner != project.Owner {
			t.Fatalf("got %+v, %v, want a new project owned by %s", created, err, project.Owner)
		}
		editor := fmt.Sprintf("%s/workspace/%s/projects/%d/edit", page.Request.Root(), slug, created.ID)
		response.AssertJSONPath("actionSuccess.redirectUrl", editor)
		client.Get(editor).AssertOK().AssertProp("page.title", "Edit "+created.Name).
			AssertProp("page.headerActions.1.props.label", "Refresh").
			AssertProp("page.schema.0.props.state", map[string]any{"name": created.Name, "brief.summary": "New brief", "labels": []any{}, "templates": []any{}})
		client.AssertDatabaseHas("project_briefs", db.Values{"project_id": created.ID, "summary": "New brief"})
	}
	other := client.Create(factories.Organization)
	client.Get("/workspace/" + other.Slug + "/projects").AssertNotFound()
}

func TestWorkspaceProjectsSaveCheckedLabelsAndTemplatesButNeverTheUrgentLabel(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin")
	client.Post("/workspace/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()
	template, err := model.Query[models.ProjectTemplate]().WhereEq("name", "Design review").Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	const fields = "page.schema.0.schema.0.schema."
	methods := client.Get("/workspace/north/projects").AssertOK().
		AssertProp(fields+"2.type", "checkbox-list").
		AssertProp(fields+"2.props.label", "Labels").
		AssertPropCount(fields+"2.props.options", 8).
		AssertProp(fields+"2.props.options.7.label", "Urgent").
		AssertProp(fields+"2.props.options.7.disabled", true).
		AssertProp(fields+"2.props.searchable", true).
		AssertProp(fields+"2.props.bulkToggleable", true).
		AssertProp(fields+"2.props.columns", map[string]int{"lg": 4}).
		AssertProp(fields+"3.props.label", "Templates").
		AssertPropCount(fields+"3.props.options", 3).
		AssertProp(fields+"3.props.columns", map[string]int{"md": 3}).
		Prop[string]("page.methodsUrl")
	state := map[string]any{"name": "Harbour", "brief.summary": "Pier", "labels": []string{"bug", "urgent"}, "templates": []string{}}
	client.PostJSON(methods, projectSubmission(state)).AssertOK().AssertJSONPath("errors.labels", "The selected labels is invalid.")
	state["labels"], state["templates"] = []string{"bug", "design"}, []string{fmt.Sprint(template.ID)}
	client.PostJSON(methods, projectSubmission(state)).AssertOK().AssertJSONMissingPath("errors")
	client.Get("/workspace/north/projects").AssertOK().
		AssertProp("page.schema.0.schema.0.props.state.labels", []string{"bug", "design"}).
		AssertProp("page.schema.0.schema.0.props.state.templates", []string{fmt.Sprint(template.ID)})
	client.AssertDatabaseHas("project_project_template", db.Values{"project_template_id": template.ID})
}

func TestWorkspaceProjectLabelsAndTemplatesUseArabicTranslations(t *testing.T) {
	arabic := tests.New(t, laraveltest.Env(map[string]string{"APP_LOCALE": "ar"}))
	arabic.Seed("admin")
	arabic.Post("/workspace/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()
	const fields = "page.schema.0.schema.0.schema."
	arabic.Get("/workspace/north/projects").AssertOK().
		AssertProp(fields+"2.props.label", "التصنيفات").
		AssertProp(fields+"2.props.options.0.label", "خلل").
		AssertProp(fields+"2.props.helperText", "يحدّد فريق المناوبة تصنيف «عاجل».").
		AssertProp(fields+"3.props.label", "القوالب")
}
