package feature_test

import (
	"fmt"
	"net/http"
	"net/url"
	"testing"

	"go.laravel.com/broadcasttest"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func projectSubmission(state map[string]any) map[string]any {
	return map[string]any{"component": "project", "method": "submit", "state": state}
}

func TestTheAdminPanelCannotShareOrEditWorkspaceProjects(t *testing.T) {
	client := tests.AsAdmin(t, laraveltest.Env(map[string]string{"FILAMENT_DEMO_SHARED_PROJECT_ID": "42"}))
	organization := client.Create(factories.Organization)
	project := models.Project{ID: 42, OrganizationID: &organization.ID, Owner: "owner", Name: "Private workspace project"}
	if err := model.Create(client.Context(), &project); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/projects"
	client.WithSession(map[string]any{"project-owner": project.Owner}).Get(path).AssertOK().AssertDontSee(project.Name).
		AssertProp("page.schema.0.hidden", true).AssertPropMissing("page.schema.0.realtime").AssertPropMissing("page.schema.1.schema.0.props.editBaseline")
	client.WithSession(map[string]any{"project-owner": project.Owner, "project-id": project.ID}).
		WithHeader("Accept", "application/json").Get(path).AssertNotFound()
}

func TestSharingOneProjectNameKeepsProjectEditorsAndRefreshScopesSeparate(t *testing.T) {
	client := tests.AsAdmin(t, laraveltest.Env(map[string]string{"FILAMENT_DEMO_SHARED_PROJECT_ID": "42"}))
	project := models.Project{ID: 42, Owner: "owner", Name: "Release"}
	if err := model.Create(client.Context(), &project); err != nil {
		t.Fatal(err)
	}
	owner := client.WithSession(map[string]any{"project-owner": project.Owner, "project-id": project.ID})
	admin := client.Create(factories.User.State(factories.Admin))
	reader := client.NewBrowser().ActingAs(&admin)
	path := "/admin/projects"
	subscription := reader.Get(path).AssertOK().AssertProp("page.schema.0.schema.0.props.content", "Release").
		AssertProp("page.schema.1.schema.0.schema.5.schema.1.hidden", true).AssertPropMissing("page.schema.1.schema.0.props.realtime").
		Prop[map[string]string]("page.schema.0.realtime")
	read := map[string]any{"method": "filament:refreshSubject", "component": "summary", "arguments": map[string]any{"scope": subscription["scope"]}}
	owner.PostJSON(path, read).AssertNotFound()
	reader.PostJSON(path, projectSubmission(map[string]any{"name": "Private", "id": project.ID, "owner": project.Owner, "tasks": []string{}})).AssertOK()
	client.AssertDatabaseCount("projects", 2).AssertDatabaseHas("projects", db.Values{"id": project.ID, "name": "Release"})
	ownerPage := owner.Get(path).AssertOK().AssertProp("page.schema.0.schema.0.props.content", "Release").AssertDontSee("Private").
		AssertProp("page.schema.1.schema.0.props.realtime.channel", subscription["channel"]).
		AssertProp("page.schema.1.schema.0.schema.5.schema.1.props.refreshForm.form", true)

	broadcasts := broadcasttest.New(client)
	update := projectSubmission(map[string]any{"name": "Launch", "tasks": []string{}})
	update["editBaseline"] = ownerPage.Prop[string]("page.schema.1.schema.0.props.editBaseline")
	owner.PostJSON(path, update).AssertOK().AssertJSONPath("submitted.realtime.channel", subscription["channel"])
	refresh := map[string]any{
		"component": "project", "method": "filament:refreshForm", "editBaseline": update["editBaseline"],
		"arguments": map[string]any{"scope": ownerPage.Prop[string]("page.schema.1.schema.0.props.realtime.scope")},
		"state":     map[string]any{"name": "Release", "tasks": []string{}, "brief.summary": "Draft"},
	}
	owner.PostJSON(path, refresh).AssertOK().AssertJSONPath("state.name", "Launch").AssertJSONFragment(map[string]any{"brief.summary": "Draft"})
	reader.PostJSON(path, refresh).AssertNotFound()
	// The save and its history entry each signal the project, so allow both.
	messages := broadcasts.Broadcasts()
	if len(messages) == 0 {
		t.Fatal("expected a signal for the shared project")
	}
	for _, message := range messages {
		if message.Channels[0].String() != subscription["channel"] {
			t.Fatalf("expected only signals for the shared project, got %v", message.Channels)
		}
	}
	reader.PostJSON(path, read).AssertOK().AssertJSONPath("result.schema.0.props.content", "Launch").AssertJSONCount("result.schema", 1)
	readerPage := reader.Get(path).AssertProp("page.schema.1.schema.0.props.state.name", "Private").AssertPropMissing("page.schema.1.schema.0.props.realtime")

	if err := model.Delete(client.Context(), &project); err != nil {
		t.Fatal(err)
	}
	reader.PostJSON(path, read).AssertNotFound()
	private := projectSubmission(map[string]any{"name": "Still private", "tasks": []string{}})
	private["editBaseline"] = readerPage.Prop[string]("page.schema.1.schema.0.props.editBaseline")
	reader.PostJSON(path, private).AssertOK()
	reader.Get(path).AssertOK().AssertProp("page.schema.0.hidden", true).AssertPropMissing("page.schema.0.realtime").
		AssertProp("page.schema.1.schema.0.props.state.name", "Still private")
}

func TestSharedProjectJoinsAndRefreshesRequireTheSameSignedInAdmin(t *testing.T) {
	client := tests.New(t, laraveltest.Env(map[string]string{
		"FILAMENT_DEMO_SHARED_PROJECT_ID": "42",
		"BROADCAST_CONNECTION":            "reverb",
		"REVERB_APP_ID":                   "test",
		"REVERB_APP_KEY":                  "test-key",
		"REVERB_APP_SECRET":               "test-secret",
	}))
	broadcasttest.New(client)
	project := models.Project{ID: 42, Owner: "owner", Name: "Release"}
	if err := model.Create(client.Context(), &project); err != nil {
		t.Fatal(err)
	}
	admin := client.Create(factories.User.State(factories.Admin))
	credentials := url.Values{"email": {admin.Email}, "password": {"password"}}
	client.Post("/admin/login", credentials).AssertAuthenticatedAs(&admin)
	const path = "/admin/projects"
	scope := client.Get(path).AssertOK().Prop[string]("page.schema.0.realtime.scope")
	join := map[string]any{
		"method": "filament:authorizeRealtime", "component": "summary",
		"arguments": map[string]any{"scope": scope, "socketId": "12.34"},
	}
	refresh := map[string]any{
		"method": "filament:refreshSubject", "component": "summary",
		"arguments": map[string]any{"scope": scope},
	}

	client.Post("/admin/logout", nil).AssertGuest()
	client.Get(path).AssertRedirect("/admin/login").AssertDontSee(project.Name)
	client.PostJSON(path, join).AssertUnauthorized()
	client.PostJSON(path, refresh).AssertUnauthorized()

	otherBrowser := client.NewBrowser()
	otherBrowser.PostJSON(path, join).AssertUnauthorized()
	otherBrowser.PostJSON(path, refresh).AssertUnauthorized()
	other := client.Create(factories.User.State(factories.Admin))
	otherBrowser.Post("/admin/login", url.Values{"email": {other.Email}, "password": {"password"}}).AssertAuthenticatedAs(&other)
	otherBrowser.PostJSON(path, join).AssertNotFound()
	otherBrowser.PostJSON(path, refresh).AssertNotFound()

	client.Post("/admin/login", credentials).AssertAuthenticatedAs(&admin)
	client.PostJSON(path, join).AssertOK().AssertJSONStructure(map[string]any{"result": []string{"auth"}})
	client.PostJSON(path, refresh).AssertOK().AssertJSONPath("result.schema.0.props.content", project.Name)

	if err := model.Update(client.Context(), &admin, db.Values{"is_admin": false}); err != nil {
		t.Fatal(err)
	}
	client.Get(path).AssertForbidden().AssertDontSee(project.Name)
	client.PostJSON(path, join).AssertForbidden()
	client.PostJSON(path, refresh).AssertForbidden()
}

func TestProjectSessionContinuesEditingAndOrdersOwnedTasks(t *testing.T) {
	client := tests.AsAdmin(t)
	created := client.PostJSON("/admin/projects", projectSubmission(map[string]any{
		"name": "Release", "owner": "forged", "tasks": []string{"new"}, "tasks.new.name": "Review",
	})).AssertOK().AssertJSONMissingPath("errors")
	project, err := model.Query[models.Project]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if project.Owner == "forged" || project.Owner == "" {
		t.Fatal("expected a server-generated project owner")
	}
	created.AssertSessionHas("project-owner", project.Owner).AssertSessionHas("project-id", project.ID)
	task, err := model.Query[models.Task]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("tasks", db.Values{"id": task.ID, "project_id": project.ID}).AssertDatabaseCount("project_briefs", 0)
	client.PostJSON("/admin/projects", map[string]any{
		"component": "project.savedTasks", "method": "filament:refresh",
		"state": map[string]any{"name": "Unsaved", "tasks": []string{}},
	}).AssertOK().AssertJSONPath("result.props.content", "Saved tasks: 1").
		AssertJSONPath("result.pollingInterval", 10000).AssertJSONMissingPath("state").AssertJSONMissingPath("schema")
	client.AssertDatabaseHas("projects", db.Values{"id": project.ID, "name": "Release"}).AssertDatabaseCount("tasks", 1)

	// A concurrent refresh can save the session as it was before the first save.
	client = tests.AnotherBrowser(client).WithSession(map[string]any{"project-owner": project.Owner})
	client.Get("/admin/tables").AssertOK().AssertProp("page.schema.3.schema.0.props.total", 0)
	update := projectSubmission(map[string]any{
		"name": "Launch", "id": 999, "tasks": []string{"new", "retained"}, "tasks.new.name": "Prepare",
		"tasks.retained._record": task.ID, "tasks.retained.name": "Approve",
	})
	update["editBaseline"] = created.JSON[map[string]any]()["submitted"].(map[string]any)["editBaseline"]
	client.PostJSON("/admin/projects", update).AssertOK().AssertJSONFragment(map[string]any{
		"tasks.0.name": "Prepare", "tasks.1._record": task.ID, "tasks.1.name": "Approve",
	})
	client.AssertDatabaseCount("projects", 1).AssertDatabaseHas("tasks", db.Values{"id": task.ID, "position": 2})
	page := client.Get("/admin/projects").AssertOK().AssertProp("page.schema.0.schema.0.props.state.name", "Launch")
	client.Get("/admin/tables").AssertOK().AssertProp("page.schema.2.schema.0.props.records.0.cells.0.props.state", "Launch").
		AssertProp("page.schema.3.schema.0.props.records.0.cells.1.props.state", "Prepare").
		AssertProp("page.schema.3.schema.0.props.records.1.cells.1.props.state", "Approve")
	tests.AnotherBrowser(client).WithSession(map[string]any{"project-owner": "other", "project-id": project.ID}).
		Get("/admin/tables").AssertOK().AssertProp("page.schema.3.schema.0.props.total", 0)
	clear := projectSubmission(map[string]any{"name": "Launch", "tasks": []string{}})
	clear["editBaseline"] = page.Prop[string]("page.schema.0.schema.0.props.editBaseline")
	client.PostJSON("/admin/projects", clear).AssertOK().AssertJSONMissingPath("errors")
	client.AssertDatabaseCount("tasks", 0)
}

func TestProjectHistoryRestoresTheReviewedNameWithoutSubmittingTheEditor(t *testing.T) {
	client := tests.AsAdmin(t)
	const path = "/admin/projects"
	created := client.PostJSON(path, projectSubmission(map[string]any{"name": "Release", "tasks": []string{}})).AssertOK()
	update := projectSubmission(map[string]any{"name": "Launch", "tasks": []string{}})
	update["editBaseline"] = created.JSON[map[string]any]()["submitted"].(map[string]any)["editBaseline"]
	client.PostJSON(path, update).AssertOK().AssertJSONMissingPath("errors")

	const source = "page.schema.0.schema.0.schema.6.props.sources.0."
	page := client.Get(path).AssertOK().AssertProp(source+"entries.0.data.canRecover", true)
	arguments := map[string]any{"id": page.Prop[string](source + "entries.0.id"), "scope": page.Prop[string](source + "props.scope")}
	request := map[string]any{
		"component": "project.timeline", "method": "history:previewRecovery", "arguments": arguments,
		"state":        map[string]any{"name": "Draft", "tasks": []string{}},
		"editBaseline": page.Prop[string]("page.schema.0.schema.0.props.editBaseline"),
	}
	preview := client.PostJSON(path, request).AssertOK().AssertJSONPath("result.fields.0.current", "Launch").AssertJSONPath("result.fields.0.previous", "Release")
	arguments["token"] = preview.JSON[map[string]any]()["result"].(map[string]any)["token"]
	arguments["restore"] = []string{"name"}
	request["method"] = "history:recover"
	client.PostJSON(path, request).AssertOK().AssertJSONPath("result", nil)
	client.AssertDatabaseHas("projects", db.Values{"name": "Release"})
}

func TestClearingALockedBriefRollsBackProjectChanges(t *testing.T) {
	client := tests.AsAdmin(t)
	client.PostJSON("/admin/projects", projectSubmission(map[string]any{
		"name": "Release", "tasks": []string{}, "brief.summary": "December launch",
	})).AssertOK().AssertJSONMissingPath("errors")
	brief, err := model.Query[models.ProjectBrief]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	brief.IsLocked = true
	if err := model.Save(client.Context(), &brief); err != nil {
		t.Fatal(err)
	}
	page := client.Get("/admin/projects").AssertOK().AssertProp("page.schema.0.schema.0.schema.2.schema.1.props.content", "This brief is locked against deletion.")

	clear := projectSubmission(map[string]any{"name": "Updated", "tasks": []string{}, "brief.summary": ""})
	clear["editBaseline"] = page.Prop[string]("page.schema.0.schema.0.props.editBaseline")
	client.PostJSON("/admin/projects", clear).AssertStatus(http.StatusForbidden)
	client.AssertDatabaseHas("projects", db.Values{"id": brief.ProjectID, "name": "Release"}).
		AssertDatabaseHas("project_briefs", db.Values{"id": brief.ID, "summary": "December launch"})

	brief.IsLocked = false
	if err := model.Save(client.Context(), &brief); err != nil {
		t.Fatal(err)
	}
	clear["editBaseline"] = client.Get("/admin/projects").AssertOK().Prop[string]("page.schema.0.schema.0.props.editBaseline")
	client.PostJSON("/admin/projects", clear).AssertOK().AssertJSONMissingPath("errors")
	client.AssertDatabaseCount("project_briefs", 0)
}

func TestSessionWithoutASelectionCannotEditAnAmbiguousProject(t *testing.T) {
	client := tests.AsAdmin(t).WithSession(map[string]any{"project-owner": "visitor"})
	for _, name := range []string{"First", "Second"} {
		if err := model.Create(client.Context(), &models.Project{Owner: "visitor", Name: name}); err != nil {
			t.Fatal(err)
		}
	}
	client.PostJSON("/admin/projects", projectSubmission(map[string]any{"name": "Changed", "tasks": []string{}})).AssertNotFound()
	client.AssertDatabaseCount("projects", 2).AssertDatabaseHas("projects", db.Values{"name": "First"}).
		AssertDatabaseHas("projects", db.Values{"name": "Second"})
}

func TestForeignTasksAndRevokedProjectOwnershipAreRejected(t *testing.T) {
	client := tests.AsAdmin(t)
	project := models.Project{Owner: "visitor", Name: "Mine"}
	other := models.Project{Owner: "other", Name: "Other"}
	if err := model.Create(client.Context(), &project); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &other); err != nil {
		t.Fatal(err)
	}
	task := models.Task{ProjectID: other.ID, Name: "Foreign"}
	if err := model.Create(client.Context(), &task); err != nil {
		t.Fatal(err)
	}
	browser := client.WithSession(map[string]any{"project-owner": project.Owner, "project-id": project.ID})
	baseline := browser.Get("/admin/projects").AssertOK().Prop[string]("page.schema.0.schema.0.props.editBaseline")
	update := projectSubmission(map[string]any{
		"name": "Changed", "tasks": []string{"foreign"}, "tasks.foreign._record": task.ID, "tasks.foreign.name": "Changed",
	})
	update["editBaseline"] = baseline
	browser.PostJSON("/admin/projects", update).AssertStatus(http.StatusNotFound)
	client.AssertDatabaseHas("projects", db.Values{"id": project.ID, "name": "Mine"}).
		AssertDatabaseHas("tasks", db.Values{"id": task.ID, "name": "Foreign"})

	project.Owner = "revoked"
	if err := model.Save(client.Context(), &project); err != nil {
		t.Fatal(err)
	}
	browser.WithHeader("Accept", "application/json").Get("/admin/projects").AssertStatus(http.StatusNotFound)
	update["state"] = map[string]any{"name": "Changed", "tasks": []string{}}
	browser.PostJSON("/admin/projects", update).AssertStatus(http.StatusNotFound)
	client.AssertDatabaseHas("projects", db.Values{"id": project.ID, "name": "Mine"})
}

func TestReplicatingAWorkspaceProjectRenamesTheCopyAndCopiesItsBrief(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin")
	client.Post("/workspace/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()
	north, err := model.Query[models.Organization]().WhereEq("slug", "north").Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	project := models.Project{OrganizationID: &north.ID, Owner: "owner", Name: "Harbour"}
	if err := model.Create(client.Context(), &project); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &models.ProjectBrief{ProjectID: project.ID, Summary: "Open the pier"}); err != nil {
		t.Fatal(err)
	}
	edit := client.Get(fmt.Sprintf("/workspace/north/projects/%d/edit", project.ID)).AssertOK().
		AssertProp("page.headerActions.0.props.actionName", "replicate")
	methods, key := edit.Prop[string]("page.methodsUrl"), edit.Prop[string]("page.headerActions.0.key")
	opened := client.PostJSON(methods, map[string]any{"component": key, "method": "prepareSurface", "arguments": map[string]any{"surface": "modal"}}).AssertOK().
		AssertJSONPath("result.schema.0.props.state.name", "Harbour (copy)").
		AssertJSONPath("result.schema.1.schema.0.props.color", "primary")
	state := opened.JSON[map[string]any]()["result"].(map[string]any)["schema"].([]any)[0].(map[string]any)["props"].(map[string]any)["state"].(map[string]any)
	if state["brief.summary"] != "Open the pier" {
		t.Fatalf("got %v, want the source's brief in the form", state)
	}
	state["brief.summary"] = "Open the marina"
	response := client.PostJSON(methods, map[string]any{"component": key, "method": "applySurface", "arguments": map[string]any{
		"surface": "modal", "key": "modal", "request": map[string]any{"component": "form", "method": "submit", "state": state, "arguments": map[string]any{}},
	}}).AssertOK().AssertJSONPath("notifications.0.title", "Replicated")

	copied, err := model.Query[models.Project]().With("brief").WhereEq("name", "Harbour (copy)").Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	response.AssertJSONPath("result.actionSuccess.redirectUrl", fmt.Sprintf("%s/workspace/north/projects/%d/edit", edit.Request.Root(), copied.ID))
	if *copied.OrganizationID != north.ID || copied.Brief == nil || copied.Brief.Summary != "Open the marina" {
		t.Fatalf("got %+v, want a copy in North with the changed brief", copied)
	}
	client.AssertDatabaseHas("project_briefs", db.Values{"project_id": project.ID, "summary": "Open the pier"})
}
