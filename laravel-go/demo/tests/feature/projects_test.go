package feature_test

import (
	"net/http"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/models"
	"app/tests"
)

func projectSubmission(state map[string]any) map[string]any {
	return map[string]any{"component": "project", "method": "submit", "state": state}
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
	clear := projectSubmission(map[string]any{"name": "Launch", "tasks": []string{}})
	clear["editBaseline"] = page.Prop[string]("page.schema.0.schema.0.props.editBaseline")
	client.PostJSON("/admin/projects", clear).AssertOK().AssertJSONMissingPath("errors")
	client.AssertDatabaseCount("tasks", 0)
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
