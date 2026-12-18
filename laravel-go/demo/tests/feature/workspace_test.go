package feature_test

import (
	"net/url"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func TestWorkspaceSharesTemplatesButKeepsProjectsAndBriefsPrivate(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin").Seed("admin")
	client.Get("/workspace").AssertRedirect("/workspace/login")
	client.Post("/workspace/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()
	client.Get("/workspace").AssertRedirect("/workspace/north/projects")
	const templates = "Product launch · Design review · Team retreat"
	north := client.Get("/workspace/north/projects").AssertOK().AssertProp("page.schema.1.schema.0.props.content", templates).Prop[string]("page.methodsUrl")
	south := client.Get("/workspace/south/projects").AssertOK().AssertProp("page.schema.1.schema.0.props.content", templates).Prop[string]("page.methodsUrl")
	client.PostJSON(north, projectSubmission(map[string]any{"name": "Harbour", "brief.summary": "Pier", "owner": "forged"})).AssertOK().AssertJSONMissingPath("errors")
	client.PostJSON(south, projectSubmission(map[string]any{"name": "Station", "brief.summary": "Platform"})).AssertOK().AssertJSONMissingPath("errors")
	client.PostJSON(north, projectSubmission(map[string]any{"name": "Harbour", "brief.summary": "Jetty"})).AssertOK().AssertJSONMissingPath("errors")
	client.AssertDatabaseCount("projects", 2).AssertDatabaseCount("project_briefs", 2)
	for slug, summary := range map[string]string{"north": "Jetty", "south": "Platform"} {
		organization, err := model.Query[models.Organization]().WhereEq("slug", slug).Sole(client.Context())
		if err != nil {
			t.Fatal(err)
		}
		project, err := model.Query[models.Project]().WhereBelongsTo(&organization, "organization").Sole(client.Context())
		if err != nil {
			t.Fatal(err)
		}
		client.AssertDatabaseHas("project_briefs", db.Values{"project_id": project.ID, "summary": summary})
		client.Get("/workspace/"+slug+"/projects").AssertOK().AssertProp("page.schema.0.schema.0.props.state.name", project.Name)
	}
	other := client.Create(factories.Organization)
	client.Get("/workspace/" + other.Slug + "/projects").AssertNotFound()
}
