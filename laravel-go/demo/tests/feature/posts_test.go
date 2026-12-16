package feature_test

import (
	"fmt"
	"net/http"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func TestCreatingAPostReplacesItsSubjectAndReauthorizesItOnTheNextRequest(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	browser := client.ActingAs(&user)
	browser.Get("/app/posts").AssertOK().AssertProp("page.schema.0.schema.0.schema.2.props.content", "No post has been created yet.")
	client.AssertDatabaseCount("posts", 0)

	created := browser.PostJSON("/app/posts", map[string]any{
		"component": "post", "method": "submit", "state": map[string]any{
			"headline": "First post", "body": nil, "user_id": -1,
			"notes": []string{"new"}, "notes.new.body": "Review draft",
		},
	}).AssertOK().AssertJSONMissingPath("errors").AssertJSONPath("submitted.state.headline", "First post")
	client.AssertDatabaseCount("posts", 1).AssertDatabaseHas("posts", db.Values{"title": "First post", "user_id": user.ID, "body": nil})
	post, err := model.Query[models.Post]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	note, err := model.Query[models.PostNote]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	created.AssertJSONFragment(map[string]any{"notes.0._record": note.ID})
	client.AssertDatabaseHas("post_notes", db.Values{"id": note.ID, "post_id": post.ID, "body": "Review draft"})
	created.AssertJSONPath("submitted.schema.2.props.content", fmt.Sprintf("Editing post %d", post.ID))
	page := browser.Get("/app/posts").AssertOK().AssertProp("page.schema.0.schema.0.schema.2.props.content", fmt.Sprintf("Editing post %d", post.ID)).AssertProp("page.schema.0.schema.0.props.state.headline", "First post")

	updated := browser.PostJSON("/app/posts", map[string]any{
		"editBaseline": page.Prop[string]("page.schema.0.schema.0.props.editBaseline"),
		"component":    "post", "method": "submit", "state": map[string]any{
			"headline": "Updated post", "body": "A note",
			"notes": []string{"new", "retained"}, "notes.retained._record": note.ID,
			"notes.retained.body": "Reviewed", "notes.new.body": "Publish tomorrow",
		},
	}).AssertOK().AssertJSONPath("submitted.state.headline", "Updated post").
		AssertJSONFragment(map[string]any{"notes.0.body": "Publish tomorrow", "notes.1._record": note.ID})
	client.AssertDatabaseCount("posts", 1).AssertDatabaseHas("posts", db.Values{"title": "Updated post", "body": "A note"})
	client.AssertDatabaseCount("post_notes", 2).AssertDatabaseHas("post_notes", db.Values{"id": note.ID, "body": "Reviewed"})
	browser.PostJSON("/app/posts", map[string]any{
		"editBaseline": updated.JSON[map[string]any]()["submitted"].(map[string]any)["editBaseline"],
		"component":    "post", "method": "submit", "state": map[string]any{"headline": "Updated post", "body": "A note", "notes": []string{}},
	}).AssertOK().AssertJSONMissingPath("errors")
	client.AssertDatabaseCount("post_notes", 0)

	post, err = model.Query[models.Post]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	otherUser := client.Create(factories.User)
	post.UserID = otherUser.ID
	if err := model.Save(client.Context(), &post); err != nil {
		t.Fatal(err)
	}
	browser.WithHeader("Accept", "application/json").Get("/app/posts").AssertStatus(http.StatusNotFound)
}

func TestOnlyTheServerSelectedOwnedPostCanBeEdited(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	owned := client.Create(factories.Post.For("user", user))
	foreign := client.Create(factories.Post)
	browser := client.ActingAs(&user).WithSession(map[string]any{fmt.Sprintf("post_editor.%d", user.ID): owned.ID})
	page := browser.Get("/app/posts").AssertOK().AssertProp("page.schema.0.schema.0.props.state.headline", owned.Title)
	browser.PostJSON("/app/posts", map[string]any{
		"editBaseline": page.Prop[string]("page.schema.0.schema.0.props.editBaseline"),
		"component":    "post", "method": "submit", "state": map[string]any{"headline": "Owned update", "body": nil, "id": foreign.ID},
	}).AssertOK().AssertJSONMissingPath("errors")
	client.AssertDatabaseHas("posts", db.Values{"id": owned.ID, "title": "Owned update"}).AssertDatabaseHas("posts", db.Values{"id": foreign.ID, "title": foreign.Title})

	for _, selected := range []int64{foreign.ID, foreign.ID + 1000} {
		denied := browser.WithSession(map[string]any{fmt.Sprintf("post_editor.%d", user.ID): selected}).WithHeader("Accept", "application/json")
		denied.Get("/app/posts").AssertStatus(http.StatusNotFound)
		denied.PostJSON("/app/posts", map[string]any{"component": "post", "method": "submit", "state": map[string]any{"headline": "Denied"}}).AssertStatus(http.StatusNotFound)
	}
	client.AssertDatabaseCount("posts", 2)
}
