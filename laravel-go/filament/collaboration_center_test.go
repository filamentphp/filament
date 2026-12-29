package filament_test

import (
	"encoding/json"
	"os"
	"strings"
	"testing"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestCollaborationCenterFindsDiscussionsWithoutNotificationsAndRechecksAccess(t *testing.T) {
	var fixture struct {
		Question, Update, Reply                   string
		Mentioned, Participating, Author, Revoked map[string]int
	}
	raw, err := os.ReadFile("../../conformance/collaboration-center.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(raw, &fixture); err != nil {
		t.Fatal(err)
	}
	client := discussionClient(t, collaboration.ForPage[panelUser]())
	alice := discussionAt(t, client, 1, discussionPath)
	key := alice.call("searchMentions", map[string]any{"search": "Bob"}).AssertOK().JSON[struct {
		Result []map[string]string `json:"result"`
	}]().Result[0]["key"]
	question := alice.call("post", map[string]any{
		"body": fixture.Question, "mentions": []map[string]string{{"search": "Bob", "key": key}},
	}).AssertOK().JSON[struct {
		Result string `json:"result"`
	}]().Result
	alice.post(fixture.Update, nil)
	bob := discussionAt(t, client, 2, discussionPath)
	url := bob.client.Get("/admin/north/center").AssertOK().AssertPropCount("page.schema.0.props.items", 0).Prop[string]("page.methodsUrl")
	center := func(tab string) *webtest.Response {
		return bob.client.PostJSON(url, call("collaborationCenter", "getDiscussions", map[string]any{"tab": tab, "page": 1}, nil)).AssertOK()
	}
	center("unread").AssertJSONPath("result.counts", fixture.Mentioned).AssertJSONPath("result.items.0.preview", fixture.Update)
	center("mentions").AssertJSONPath("result.items.0.preview", fixture.Question).AssertJSONPath("result.items.0.read", false).
		AssertJSONPath("result.items.0.url", discussionPath+"#timeline=timeline&source=discussion&entry="+question)
	bob.call("markRead", map[string]any{"ids": []string{question}}).AssertOK()
	bob.call("follow", map[string]any{"following": true}).AssertOK()
	bob.post(fixture.Reply, question)
	center("mentions").AssertJSONPath("result.counts", fixture.Participating).AssertJSONPath("result.items.0.read", true)
	center("following").AssertJSONPath("result.items.0.preview", fixture.Reply).AssertJSONPath("result.items.0.read", true)
	alice.client.Get("/admin/north/center").AssertOK().AssertProp("page.schema.0.props.counts", fixture.Author).
		AssertProp("page.schema.0.props.items.0.preview", fixture.Reply).AssertProp("page.schema.0.props.items.0.read", false)
	client.AssertDatabaseCount("filament_notifications", 0)
	if _, err := db.Table("panel_users").WhereEq("id", 2).Update(client.Context(), db.Values{"membership": "denied"}); err != nil {
		t.Fatal(err)
	}
	center("mentions").AssertJSONPath("result.counts", fixture.Revoked).AssertJSONCount("result.items", 0)
	bob.call("getTimeline", map[string]any{"focus": map[string]string{"source": "discussion", "id": question}}).AssertOK().AssertJSONCount("result.sources", 0)
}

func TestCollaborationCenterUsesEachOriginalTimelineAndChecksEachOriginOnce(t *testing.T) {
	checks := 0
	visible := true
	var access error
	discussion := collaboration.ForRecord[panelUser]().Name("dispatch").AuthorizeUsing(func(*filament.Context, *panelUser) error {
		checks++

		return nil
	})
	subject := filament.NewSubject[tenantProject]().ResolveUsing(func(*filament.Context) (*tenantProject, error) {
		return &tenantProject{ID: 42}, nil
	})
	timeline := func(key string) *schemas.Timeline {
		return schemas.NewTimeline().Key(key).Subject(subject).Sources([]filament.TimelineSource{discussion})
	}
	projects := filament.NewResource[tenantProject]().Slug("projects").Pages(map[string]*filament.Page{
		"archive": filament.NewResourcePage("/archived/history").Title("Archive"),
		"history": filament.NewResourcePage("/{record}/history").Title("History").AuthorizeAccess(func(*filament.Context) error {
			return access
		}).Content([]filament.Component{
			timeline("activity").Hidden(func(*filament.Context) (bool, error) { return !visible, nil }),
		}),
	})
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Resources(projects).Pages(
		filament.NewPage("orders").Content([]filament.Component{timeline("updates")}),
		filament.NewPage("center").Content([]filament.Component{schemas.NewCollaborationCenter().Key("work")}),
	)
	client := newClient(t, panel)
	seedDiscussion(t, client)
	alice := client.ActingAs(&panelUser{ID: 1})
	bob := client.ActingAs(&panelUser{ID: 2})
	post := func(path, component, body string) string {
		scope := alice.Get(path).AssertOK().Prop[string]("page.schema.0.props.sources.0.props.scope")

		return alice.PostJSON(path, call(component, "dispatch:post", map[string]any{"scope": scope, "body": body}, nil)).AssertOK().JSON[struct {
			Result string `json:"result"`
		}]().Result
	}
	first := post("/admin/orders", "updates", "First")
	for range 24 {
		post("/admin/orders", "updates", "Update")
	}
	latest := post("/admin/projects/42/history?draft=private", "activity", strings.Repeat("é", 181))
	center := func(user *laraveltest.Client, tab string, page int) *webtest.Response {
		return user.PostJSON("/admin/center", call("work", "getDiscussions", map[string]any{"tab": tab, "page": page}, nil)).AssertOK()
	}
	checks = 0
	center(bob, "unread", 1).AssertJSONPath("result.counts.unread", 26).AssertJSONCount("result.items", 25).
		AssertJSONCount("result.items.0", 5).AssertJSONPath("result.items.0.title", "History #42 · dispatch").
		AssertJSONPath("result.items.0.preview", strings.Repeat("é", 180)+"…").AssertJSONPathWhere("result.items.0.url", func(link string) bool {
		return strings.HasSuffix(link, "/admin/projects/42/history#timeline=activity&source=dispatch&entry="+latest)
	})
	if checks != 2 {
		t.Fatalf("got %d discussion access checks, want 2", checks)
	}
	center(bob, "unread", 2).AssertJSONCount("result.items", 1).AssertJSONPath("result.items.0.title", "Orders · Record discussion · dispatch").
		AssertJSONPathWhere("result.items.0.url", func(link string) bool {
			return strings.HasSuffix(link, "/admin/orders#timeline=updates&source=dispatch&entry="+first)
		})
	center(alice, "joined", 1).AssertJSONCount("result.items", 1).AssertJSONPath("result.items.0.title", "History #42 · dispatch")
	access = auth.DenyWithStatus(451)
	center(bob, "unread", 1).AssertJSONPath("result.counts.unread", 25).AssertJSONPath("result.items.0.preview", "Update")
	access = web.Errorf(422, "Policy failed")
	bob.PostJSON("/admin/center", call("work", "getDiscussions", map[string]any{"tab": "unread", "page": 1}, nil)).AssertStatus(422)
	access = nil
	visible = false
	center(bob, "unread", 1).AssertJSONPath("result.counts.unread", 25).AssertJSONPath("result.items.0.preview", "Update")
	center(alice, "joined", 1).AssertJSONPath("result.items.0.title", "Orders · Record discussion · dispatch")

	// Simulate an older link whose record parameter now matches a literal route.
	visible = true
	alice.Get("/admin/projects/archived/history").AssertOK().AssertProp("page.title", "Archive")
	origin, err := db.Table("filament_discussion_messages").WhereEq("id", latest).Value[string](client.Context(), "origin")
	if err != nil {
		t.Fatal(err)
	}
	location := `{"page":"filament.admin.resources.projects.history","record":"archived","component":"activity","source":"dispatch"}`
	if _, err := db.Table("filament_discussion_origins").WhereEq("id", origin).Update(client.Context(), db.Values{"location": location}); err != nil {
		t.Fatal(err)
	}
	center(bob, "unread", 1).AssertJSONPath("result.counts.unread", 25).AssertJSONPath("result.items.0.preview", "Update")
}

func TestCollaborationCenterChecksFormTimelinesAgainstTheCurrentFillAndDefaults(t *testing.T) {
	fill := map[string]any{}
	subject := filament.NewSubject[tenantProject]().ResolveUsing(func(*filament.Context) (*tenantProject, error) {
		return &tenantProject{ID: 42}, nil
	})
	form := forms.NewForm("edit").Subject(subject).FillUsing(func(*filament.Context) (map[string]any, error) {
		return fill, nil
	}).Schema([]filament.Component{
		forms.NewTextInput("status").Default("open"),
		schemas.NewTimeline().Visible(func(ctx *filament.Context) (bool, error) {
			return ctx.String("status") == "open", nil
		}).Sources([]filament.TimelineSource{
			collaboration.ForRecord[panelUser]().AuthorizeUsing(func(*filament.Context, *panelUser) error { return nil }),
		}),
	})
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Pages(
		filament.NewPage("orders").Content([]filament.Component{schemas.NewSection("Launch").Schema([]filament.Component{form})}),
		filament.NewPage("center").Content([]filament.Component{schemas.NewCollaborationCenter()}),
	)
	client := newClient(t, panel)
	seedDiscussion(t, client)
	alice := client.ActingAs(&panelUser{ID: 1})
	scope := alice.Get("/admin/orders").AssertOK().Prop[string]("page.schema.0.schema.0.schema.1.props.sources.0.props.scope")
	alice.PostJSON("/admin/orders", call("edit.timeline", "discussion:post", map[string]any{
		"scope": scope, "body": "Ready for review",
	}, map[string]any{"status": "open"})).AssertOK()
	alice.Get("/admin/center").AssertOK().AssertProp("page.schema.0.props.items.0.preview", "Ready for review").AssertProp("page.schema.0.props.items.0.title", "Orders · Launch")
	fill["status"] = "closed"
	alice.Get("/admin/orders").AssertOK().AssertProp("page.schema.0.schema.0.schema.1.hidden", true)
	alice.Get("/admin/center").AssertOK().AssertProp("page.schema.0.props.counts.joined", 0).AssertPropCount("page.schema.0.props.items", 0)
	fill["status"] = "open"
	alice.Get("/admin/center").AssertOK().AssertProp("page.schema.0.props.counts.joined", 1)
}

func TestCollaborationCenterRestoresOlderDiscussionsAndListsEmptyFollowsLastInTheCurrentTenant(t *testing.T) {
	client := discussionClient(t, collaboration.ForRecord[panelUser]())
	alice := discussionAt(t, client, 1, discussionPath)
	id := alice.post("Before the migration", nil)
	if _, err := db.Table("filament_discussion_messages").WhereEq("id", id).Update(client.Context(), db.Values{"origin": nil}); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Table("filament_discussion_origins").Delete(client.Context()); err != nil {
		t.Fatal(err)
	}
	discussionAt(t, client, 1, "/admin/south/projects").post("Different tenant", nil)
	discussionAt(t, client, 1, discussionPath+"?other=1").post("Different record", nil)
	bob := discussionAt(t, client, 2, discussionPath)
	url := bob.client.Get("/admin/north/center").AssertOK().AssertProp("page.schema.0.props.counts.unread", 0).Prop[string]("page.methodsUrl")
	bob.call("follow", map[string]any{"following": true}).AssertOK()
	bob.client.PostJSON(bob.url, call("timeline", "planning:follow", map[string]any{"scope": bob.pageScope, "following": true}, nil)).AssertOK()
	bob.client.PostJSON(url, call("collaborationCenter", "getDiscussions", map[string]any{"tab": "following", "page": 1}, nil)).AssertOK().
		AssertJSONPath("result.counts.unread", 1).AssertJSONPath("result.counts.following", 2).AssertJSONCount("result.items", 2).
		AssertJSONPath("result.items.0.preview", "Before the migration").AssertJSONPath("result.items.1.title", "Projects · planning").
		AssertJSONPath("result.items.1.preview", nil).AssertJSONPath("result.items.1.occurredAt", nil).AssertJSONPath("result.items.1.read", true).
		AssertJSONPathWhere("result.items.1.url", func(link string) bool {
			return strings.HasSuffix(link, discussionPath+"#timeline=timeline&source=planning")
		})
}
