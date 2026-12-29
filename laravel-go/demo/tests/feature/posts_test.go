package feature_test

import (
	"fmt"
	"net/http"
	"net/url"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func TestPostImagesArePrivateToTheirAuthor(t *testing.T) {
	client := tests.New(t, laraveltest.FakeDisk("local"))
	author := client.Create(factories.User)
	browser := client.ActingAs(&author)
	const endpoint = "/app/posts"
	image := webtest.FakeImage("file", "tree.png", 16, 16)
	file := browser.WithHeader("X-Filament-Upload", "upload").Upload(endpoint, url.Values{"component": {"post.body"}}, image).
		AssertCreated().JSON[filament.UploadFile]()
	browser.Get(file.PreviewURL).AssertOK().AssertHeader("Content-Type", "image/png")
	body, err := forms.NewRichEditor("body").BrowserState(nil, `<img data-id="`+file.Reference+`" alt="Tree">`)
	if err != nil {
		t.Fatal(err)
	}
	browser.PostJSON(endpoint, map[string]any{
		"component": "post", "method": "submit", "state": map[string]any{"headline": "Forest", "body": body, "notes": []string{}},
	}).AssertOK().AssertJSONMissingPath("errors")
	page := browser.Get(endpoint).AssertOK()
	saved := page.Prop[string]("page.schema.0.schema.0.schema.4.props.items.0.text.html")
	if !strings.HasPrefix(saved, `<p><img src="/`) || !strings.HasSuffix(saved, `" alt="Tree"></p>`) {
		t.Fatalf("got %q, want a signed preview", saved)
	}
	state := page.Prop[map[string]any]("page.schema.0.schema.0.props.state.body")
	document := forms.NewRichContentRenderer(state).ToArray()
	paragraph := document["content"].([]any)[0].(map[string]any)
	id := paragraph["content"].([]any)[0].(map[string]any)["attrs"].(map[string]any)["id"].(string)
	client.AssertDatabaseHas("posts", db.Values{"body": `<p><img data-id="` + id + `" alt="Tree"></p>`})
	lookup := map[string]string{"component": "post.body", "reference": id}
	preview := browser.WithHeader("X-Filament-Upload", "metadata").PostJSON(endpoint, lookup).AssertOK().JSON[filament.UploadFile]()
	browser.Get(preview.PreviewURL).AssertOK().AssertHeader("Content-Type", "image/png")
	other := client.Create(factories.User)
	client.ActingAs(&other).WithHeader("X-Filament-Upload", "metadata").PostJSON(endpoint, lookup).AssertNotFound()
}

func TestPostQuotesRenderFromStoredSettings(t *testing.T) {
	client := tests.New(t)
	author := client.Create(factories.User)
	browser := client.ActingAs(&author)
	body := map[string]any{"document": `{"type":"doc","content":[{"type":"customBlock","attrs":{"id":"quote","config":{"quote":"A <note>","author":"May & Tom"},"preview":"Forged"}}]}`}
	browser.PostJSON("/app/posts", map[string]any{
		"component": "post", "method": "submit", "state": map[string]any{"headline": "Interview", "body": body, "notes": []string{}},
	}).AssertOK().AssertJSONMissingPath("errors")
	browser.Get("/app/posts").AssertOK().
		AssertProp("page.schema.0.schema.0.schema.1.props.customBlocks.0.blocks.0.id", "quote").
		AssertProp("page.schema.0.schema.0.schema.4.props.items.0.text.html", "<blockquote><p>A &lt;note&gt;</p><cite>May &amp; Tom</cite></blockquote>")
}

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
	browser.Get("/app/posts").AssertOK().AssertProp("page.schema.0.schema.0.schema.2.props.content", fmt.Sprintf("Editing post %d", post.ID)).AssertProp("page.schema.0.schema.0.props.state.headline", "First post")

	body := map[string]any{"document": `{"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"A note","marks":[{"type":"highlight"}]}]}]}`}
	const saved = "<p><mark>A note</mark></p>"
	browser.PostJSON("/app/posts", map[string]any{
		"component": "post", "method": "submit", "state": map[string]any{
			"headline": "Updated post", "body": body,
			"notes": []string{"new", "retained"}, "notes.retained._record": note.ID,
			"notes.retained.body": "Reviewed", "notes.new.body": "Publish tomorrow",
		},
	}).AssertOK().AssertJSONPath("submitted.state.headline", "Updated post").
		AssertJSONPath("submitted.schema.4.props.items.0.text", map[string]string{"html": saved, "plain": "A note"}).
		AssertJSONFragment(map[string]any{"notes.0.body": "Publish tomorrow", "notes.1._record": note.ID})
	client.AssertDatabaseCount("posts", 1).AssertDatabaseHas("posts", db.Values{"title": "Updated post", "body": saved})
	client.AssertDatabaseCount("post_notes", 2).AssertDatabaseHas("post_notes", db.Values{"id": note.ID, "body": "Reviewed"})
	browser.PostJSON("/app/posts", map[string]any{
		"component": "post", "method": "submit", "state": map[string]any{"headline": "Updated post", "body": body, "notes": []string{}},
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
	owned := client.Create(factories.Post.For(user, "user"))
	foreign := client.Create(factories.Post)
	browser := client.ActingAs(&user).WithSession(map[string]any{fmt.Sprintf("post_editor.%d", user.ID): owned.ID})
	browser.Get("/app/posts").AssertOK().AssertProp("page.schema.0.schema.0.props.state.headline", owned.Title)
	browser.PostJSON("/app/posts", map[string]any{
		"component": "post", "method": "submit", "state": map[string]any{"headline": "Owned update", "body": nil, "id": foreign.ID},
	}).AssertOK().AssertJSONMissingPath("errors")
	client.AssertDatabaseHas("posts", db.Values{"id": owned.ID, "title": "Owned update"}).AssertDatabaseHas("posts", db.Values{"id": foreign.ID, "title": foreign.Title})

	for _, selected := range []int64{foreign.ID, foreign.ID + 1000} {
		denied := browser.WithSession(map[string]any{fmt.Sprintf("post_editor.%d", user.ID): selected}).WithHeader("Accept", "application/json")
		denied.Get("/app/posts").AssertStatus(http.StatusNotFound)
		denied.PostJSON("/app/posts", map[string]any{"component": "post", "method": "submit", "state": map[string]any{"headline": "Denied"}}).AssertStatus(http.StatusNotFound)
	}
	client.AssertDatabaseCount("posts", 2)
}
