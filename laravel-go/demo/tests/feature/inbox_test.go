package feature_test

import (
	"fmt"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func TestWorkspaceInboxOnlyChangesOutstandingCallsForTheCurrentOwnerAndTenant(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User.State(factories.Admin))
	north := models.Organization{Slug: "north", UserID: user.ID}
	south := models.Organization{Slug: "south", UserID: user.ID}
	for _, organization := range []*models.Organization{&north, &south} {
		if err := model.Create(client.Context(), organization); err != nil {
			t.Fatal(err)
		}
	}
	projects := []models.Project{
		{Name: "Private", Owner: "another", OrganizationID: &north.ID},
		{Name: "Station", Owner: user.AuthIdentifier(), OrganizationID: &south.ID},
		{Name: "Harbour", Owner: user.AuthIdentifier(), OrganizationID: &north.ID},
		{Name: "Pier", Owner: user.AuthIdentifier(), OrganizationID: &north.ID, FollowUp: "unassigned"},
	}
	for index := range projects {
		if err := model.Create(client.Context(), &projects[index]); err != nil {
			t.Fatal(err)
		}
	}

	const inbox = "/workspace/north/inbox"
	client.Get(inbox).AssertRedirect("/workspace/login")
	admin := client.ActingAs(&user)
	page := admin.Get(inbox).AssertOK().
		AssertProp("page.schema.0.schema.0.props.title", "Follow up on Harbour").
		AssertProp("page.schema.0.schema.0.props.assignee.type", "group").
		AssertProp("page.schema.0.schema.1.props.title", "Follow up on Pier")
	admin.Get(page.Prop[string]("page.schema.0.schema.0.schema.0.props.url")).AssertOK().
		AssertProp("page.schema.0.schema.0.props.state.name", "Harbour")
	call := func(project models.Project, action string) map[string]any {
		return map[string]any{"component": fmt.Sprintf("inbox.call-%d.%s", project.ID, action), "method": "action"}
	}
	methodsURL := page.Prop[string]("page.methodsUrl")
	for _, project := range projects[:2] {
		admin.Get(fmt.Sprintf("/workspace/north/projects?project=%d", project.ID)).AssertNotFound()
		admin.PostJSON(methodsURL, call(project, "complete")).AssertNotFound()
	}

	harbour := projects[2]
	admin.PostJSON(methodsURL, call(harbour, "assignToMe")).AssertOK()
	admin.Get(inbox).AssertProp("page.schema.0.schema.0.props.assignee.id", user.AuthIdentifier())
	admin.PostJSON(methodsURL, call(harbour, "assignToMe")).AssertNotFound()
	admin.PostJSON(methodsURL, call(harbour, "assignToSales")).AssertOK()
	client.AssertDatabaseHas("projects", db.Values{"id": harbour.ID, "follow_up": "sales"})
	admin.PostJSON(methodsURL, call(harbour, "complete")).AssertOK()
	admin.PostJSON(methodsURL, call(harbour, "withdraw")).AssertNotFound()
	admin.PostJSON(methodsURL, call(projects[3], "withdraw")).AssertOK()
	admin.PostJSON(methodsURL, call(projects[3], "complete")).AssertNotFound()
	client.AssertDatabaseHas("projects", db.Values{"id": harbour.ID, "follow_up": "completed"}).
		AssertDatabaseHas("projects", db.Values{"id": projects[3].ID, "follow_up": "withdrawn"})
}

func TestNonAdminOwnersCanOpenButNotChangeFollowUpCalls(t *testing.T) {
	client := tests.New(t)
	organization := client.Create(factories.Organization)
	user, err := model.Find[models.User](client.Context(), organization.UserID)
	if err != nil {
		t.Fatal(err)
	}
	project := models.Project{Name: "Station", Owner: user.AuthIdentifier(), OrganizationID: &organization.ID}
	if err := model.Create(client.Context(), &project); err != nil {
		t.Fatal(err)
	}

	member := client.ActingAs(&user)
	inbox := "/workspace/" + organization.Slug + "/inbox"
	page := member.Get(inbox).AssertOK().AssertProp("page.schema.0.schema.0.props.assignee.mine", false)
	member.Get(page.Prop[string]("page.schema.0.schema.0.schema.0.props.url")).AssertOK()
	for _, action := range []string{"assignToMe", "complete", "withdraw"} {
		member.PostJSON(page.Prop[string]("page.methodsUrl"), map[string]any{
			"component": fmt.Sprintf("inbox.call-%d.%s", project.ID, action), "method": "action",
		}).AssertNotFound()
	}
	client.AssertDatabaseHas("projects", db.Values{"id": project.ID, "follow_up": "sales"})
}
