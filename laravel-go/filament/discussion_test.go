package filament_test

import (
	"context"
	"encoding/json"
	"os"
	"strings"
	"testing"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func (*panelUser) GetTenants(context.Context, *filament.Panel) ([]organization, error) {
	return nil, nil
}

func (u *panelUser) CanAccessTenant(_ context.Context, tenant *organization) (bool, error) {
	return tenant.Slug != "suspended" && (u.Membership != "south" || tenant.ID == 2), nil
}

type discussionViewer struct {
	client                *laraveltest.Client
	url, scope, pageScope string
}

func discussionAt(t *testing.T, client *laraveltest.Client, id int64, path string) discussionViewer {
	t.Helper()
	viewer := client.ActingAs(&panelUser{ID: id, Membership: "staff", EmailVerifiedAt: new(time.Now())})
	page := viewer.Get(path).AssertOK()

	return discussionViewer{
		client:    viewer,
		url:       page.Prop[string]("page.methodsUrl"),
		scope:     page.Prop[string]("page.schema.0.props.sources.0.props.scope"),
		pageScope: page.Prop[string]("page.schema.0.props.sources.1.props.scope"),
	}
}

func (v discussionViewer) call(method string, arguments map[string]any) *webtest.Response {
	if method != "getTimeline" {
		arguments["scope"] = v.scope
		method = "discussion:" + method
	}

	return v.client.PostJSON(v.url, call("timeline", method, arguments, nil))
}

func (v discussionViewer) post(body string, replyTo any) string {
	return v.call("post", map[string]any{"body": body, "replyTo": replyTo}).AssertOK().JSON[struct {
		Result string `json:"result"`
	}]().Result
}

func discussionClient(t *testing.T, discussion *collaboration.Discussion[panelUser]) *laraveltest.Client {
	t.Helper()
	check := func(_ *filament.Context, participant *panelUser) error {
		return auth.Allow(participant.Membership != "denied")
	}
	discussion.AuthorizeUsing(check).MentionableUsersUsing(func(ctx *filament.Context, participant *panelUser, search string) ([]panelUser, error) {
		if participant.Name == "" || participant.AuthIdentifier() != auth.ID(ctx) {
			t.Error("mention search did not receive the reloaded current participant")
		}
		query, err := ctx.NewQuery[panelUser]()
		if err != nil {
			return nil, err
		}

		return query.WhereLike("name", search+"%", false).Get(ctx)
	})
	page := func(slug string) *filament.Page {
		subject := filament.NewSubject[tenantProject]().ResolveUsing(func(ctx *filament.Context) (*tenantProject, error) {
			if ctx.Request().URL.Query().Has("other") {
				return &tenantProject{ID: 5}, nil
			}

			return &tenantProject{ID: 42}, nil
		})

		return filament.NewPage(slug).Content([]filament.Component{
			schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{discussion, collaboration.ForPage[panelUser]().Name("planning").AuthorizeUsing(check)}),
		})
	}
	center := filament.NewPage("center").Content([]filament.Component{schemas.NewCollaborationCenter()})
	panel := loginPanel("admin").EmailVerification[panelUser]().CanAccessPanel(func(user *panelUser) bool { return user.Membership != "blocked" }).
		Tenant[organization]().TenantSlugAttribute("slug").Pages(page("projects"), page("edit"), center)
	client := newClient(t, panel)
	seedTenants(t, client)
	seedDiscussion(t, client)

	return client
}

// discussionMigration creates the discussion tables before each test's transaction starts, since MySQL commits a
// transaction that creates a table.
var (
	discussionMigration        = db.Migration{Name: "2026_12_23_000001_create_discussion_tables", Run: collaboration.CreateTables}
	discussionOriginsMigration = db.Migration{Name: "2026_12_26_000000_create_filament_discussion_origins", Run: collaboration.AddOrigins}
)

func seedDiscussion(t *testing.T, client *laraveltest.Client) {
	t.Helper()
	for index, name := range []string{"Alice", "Bob"} {
		if err := db.Table("panel_users").Insert(client.Context(), db.Values{"id": index + 1, "name": name, "email": name + "@example.com", "password": "unused", "email_verified_at": time.Now()}); err != nil {
			t.Fatal(err)
		}
	}
}

const discussionPath = "/admin/north/projects"

func TestDiscussionNotifiesCurrentFollowersAndMentionsOnceAfterCommitAndHidesRevokedMessages(t *testing.T) {
	discussion := collaboration.ForPage[panelUser]().Name("team").AuthorizeUsing(func(_ *filament.Context, user *panelUser) error {
		return auth.Allow(user.Membership != "denied")
	}).MentionableUsersUsing(func(*filament.Context, *panelUser, string) ([]panelUser, error) {
		return []panelUser{{ID: 2}}, nil
	})
	timeline := schemas.NewTimeline().Sources([]filament.TimelineSource{discussion})
	page := filament.NewPage("projects").Content([]filament.Component{
		schemas.NewSection("Details").Key("details").Schema([]filament.Component{timeline}),
		forms.NewForm("form").Schema([]filament.Component{
			forms.NewRepeater("tasks").DefaultItems(0).Schema([]filament.Component{timeline}),
		}),
	})
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Pages(page, filament.NewPage("dashboard")).DatabaseNotifications(func(ctx *filament.Context) (bool, error) {
		return auth.ID(ctx) == "2", nil
	})
	client := newClient(t, panel)
	seedDiscussion(t, client)
	ctx := client.Context()
	alice, bob := client.ActingAs(&panelUser{ID: 1}), client.ActingAs(&panelUser{ID: 2})
	open := func(user *laraveltest.Client) string {
		return user.Get("/admin/projects").AssertOK().Prop[string]("page.schema.0.schema.0.props.sources.0.props.scope")
	}
	author, reader := open(alice), open(bob)
	send := func(user *laraveltest.Client, scope, method string, arguments map[string]any) *webtest.Response {
		arguments["scope"] = scope

		return user.PostJSON("/admin/projects", call("details.timeline", "team:"+method, arguments, nil)).AssertOK()
	}
	send(alice, author, "follow", map[string]any{"following": true})
	send(bob, reader, "follow", map[string]any{"following": true})
	alice.PostJSON("/admin/projects", call("form.tasks.transient.timeline", "team:post", map[string]any{
		"scope": author, "body": "From a repeater",
	}, map[string]any{"tasks": []string{"transient"}})).AssertOK()
	client.AssertDatabaseCount("filament_notifications", 0)
	transaction, err := db.From(ctx).Begin(ctx)
	if err != nil {
		t.Fatal(err)
	}
	within := alice.WithContext(transaction.Context)
	send(within, author, "post", map[string]any{"body": "Uncommitted"})
	within.AssertDatabaseCount("filament_notifications", 0)
	if err := transaction.Rollback(ctx); err != nil {
		t.Fatal(err)
	}
	key := send(alice, author, "searchMentions", map[string]any{"search": "Bo"}).AssertJSONCount("result", 1).JSON[struct {
		Result []map[string]string `json:"result"`
	}]().Result[0]["key"]
	post := map[string]any{"body": "Private question", "mentions": []map[string]string{{"search": "Bo", "key": key}}}
	id := send(alice, author, "post", post).JSON[struct {
		Result string `json:"result"`
	}]().Result
	client.AssertDatabaseCount("filament_notifications", 1)
	data, err := db.Table("filament_notifications").Value[string](ctx, "data")
	var stored struct{ Reference map[string]string }
	if err != nil || json.Unmarshal([]byte(data), &stored) != nil || len(stored.Reference) != 2 || stored.Reference["id"] != id || len(stored.Reference["scope"]) != 64 || strings.Contains(data, "Private question") {
		t.Fatalf("unexpected discussion reference %s: %v", data, err)
	}
	scope := bob.Get("/admin/dashboard").AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 1).Prop[string]("panel.databaseNotifications.scope")
	notifications := func() *webtest.Response {
		return bob.PostJSON("/admin/dashboard", call("filament:databaseNotifications", "getNotifications", map[string]any{"scope": scope, "page": 1}, nil)).AssertOK()
	}
	notifications().AssertJSONPath("result.items.0.content.title", "New discussion message").AssertJSONPathWhere("result.items.0.content.body.html", func(link string) bool {
		return strings.HasSuffix(link, `/admin/projects#timeline=details.timeline&amp;source=team&amp;entry=`+id+`">View message</a>`)
	})
	send(alice, author, "post", map[string]any{"body": "Followers only"})
	notifications().AssertJSONPath("result.unreadCount", 2)
	send(bob, reader, "follow", map[string]any{"following": false})
	send(alice, author, "post", map[string]any{"body": "After unfollowing"})
	client.AssertDatabaseCount("filament_notifications", 2)
	send(alice, author, "post", post)
	notifications().AssertJSONPath("result.unreadCount", 3)
	send(bob, reader, "follow", map[string]any{"following": true})
	if _, err := db.Table("filament_discussion_messages").WhereEq("id", id).Delete(ctx); err != nil {
		t.Fatal(err)
	}
	notifications().AssertJSONCount("result.items", 2).AssertJSONPath("result.unreadCount", 2)
	if _, err := db.Table("panel_users").WhereEq("id", 2).Update(ctx, db.Values{"membership": "denied"}); err != nil {
		t.Fatal(err)
	}
	notifications().AssertJSONCount("result.items", 0).AssertJSONPath("result.unreadCount", 0)
	send(alice, author, "post", map[string]any{"body": "Another question"})
	client.AssertDatabaseCount("filament_notifications", 3)
}

func TestDiscussionRejectsAnEmptyNameUntilExplicitlyReset(t *testing.T) {
	discussion := collaboration.ForPage[panelUser]().Name("")
	timeline := schemas.NewTimeline().Sources([]filament.TimelineSource{discussion})
	if err := timeline.Validate(); err == nil {
		t.Fatal("accepted an empty discussion name")
	}
	discussion.WithoutName()
	if err := timeline.Validate(); err != nil || discussion.Key() != "discussion" {
		t.Fatalf("got key %q and error %v, want the default discussion key and no error", discussion.Key(), err)
	}
}

func TestDiscussionTracksReadsAndFollowsIndependently(t *testing.T) {
	type state struct {
		Following bool
		Read      []bool
	}
	var fixture struct {
		First, Reply   string
		Reader, Author state
	}
	raw, err := os.ReadFile("../../conformance/discussions.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(raw, &fixture); err != nil {
		t.Fatal(err)
	}
	client := discussionClient(t, collaboration.ForRecord[panelUser]().ReadOnly(func(_ *filament.Context, user *panelUser) (bool, error) { return user.ID == 2, nil }))
	author := discussionAt(t, client, 1, discussionPath)
	first := author.post(fixture.First, nil)
	reply := author.post(fixture.Reply, first)
	reader := discussionAt(t, client, 2, discussionPath)
	reader.call("markRead", map[string]any{"ids": []string{reply}}).AssertOK()
	reader.call("follow", map[string]any{"following": true}).AssertOK()
	for _, test := range []struct {
		viewer discussionViewer
		want   state
	}{{author, fixture.Author}, {reader, fixture.Reader}} {
		test.viewer.call("getTimeline", nil).AssertOK().AssertJSONPath("result.sources.0.props.following", test.want.Following).
			AssertJSONPath("result.sources.0.entries.0.data.replyTo", first).AssertJSONPath("result.sources.0.entries.0.data.read", test.want.Read[0]).
			AssertJSONPath("result.sources.0.entries.1.data.read", test.want.Read[1])
	}
	reader.call("post", map[string]any{"body": "Denied"}).AssertForbidden()
	reader.call("resolve", map[string]any{"resolved": true}).AssertForbidden()
	author.call("resolve", map[string]any{"resolved": true}).AssertOK()
	reader.call("getTimeline", nil).AssertOK().AssertJSONPath("result.sources.0.props.resolved", true)
	author.call("post", map[string]any{"body": "Too late"}).AssertStatus(409)
}

func TestDiscussionSeparatesTargetsAndRejectsStaleWritesAndCrossScopeReplies(t *testing.T) {
	client := discussionClient(t, collaboration.ForRecord[panelUser]())
	viewer := discussionAt(t, client, 1, discussionPath)
	id := viewer.post("Question", nil)
	otherPage := discussionAt(t, client, 1, "/admin/north/edit")
	otherPage.call("getTimeline", nil).AssertOK().AssertJSONPath("result.sources.0.entries.0.data.body", "Question").AssertJSONCount("result.sources.1.entries", 0)
	if viewer.pageScope == otherPage.pageScope || viewer.pageScope != discussionAt(t, client, 1, discussionPath+"?other=1").pageScope {
		t.Fatal("page scope must depend on page, not subject")
	}
	for _, path := range []string{"/admin/south/projects", discussionPath + "?other=1"} {
		other := discussionAt(t, client, 1, path)
		other.call("getTimeline", map[string]any{"focus": map[string]string{"source": "discussion", "id": id}}).AssertOK().AssertJSONCount("result.sources.0.entries", 0)
		other.call("post", map[string]any{"body": "Reply", "replyTo": id}).AssertNotFound()
		other.scope = viewer.scope
		other.call("post", map[string]any{"body": "Stale"}).AssertNotFound()
	}
}

func TestDiscussionRechecksAccessBeforeSuggestingPostingAndShowingMentions(t *testing.T) {
	for _, test := range []struct {
		name   string
		change db.Values
	}{
		{"panel", db.Values{"membership": "blocked"}},
		{"tenant", db.Values{"membership": "south"}},
		{"policy", db.Values{"membership": "denied"}},
		{"verification", db.Values{"email_verified_at": nil}},
	} {
		t.Run(test.name, func(t *testing.T) {
			client := discussionClient(t, collaboration.ForRecord[panelUser]())
			alice := discussionAt(t, client, 1, discussionPath)
			bob := discussionAt(t, client, 2, discussionPath)
			search := map[string]any{"search": "Bo"}
			key := alice.call("searchMentions", search).AssertOK().AssertJSONPath("result.0.name", "Bob").JSON[struct {
				Result []map[string]string `json:"result"`
			}]().Result[0]["key"]
			post := map[string]any{"body": "Can you check?", "mentions": []map[string]string{{"key": key, "search": "Bo"}}}
			alice.call("post", post).AssertOK()
			bob.call("follow", map[string]any{"following": true}).AssertOK()
			bob.call("getTimeline", nil).AssertOK().AssertJSONPath("result.sources.0.entries.0.data.mentions.0", "Bob")
			if _, err := db.Table("panel_users").WhereEq("id", 2).Update(client.Context(), test.change); err != nil {
				t.Fatal(err)
			}
			alice.call("searchMentions", search).AssertOK().AssertJSONCount("result", 0)
			alice.call("post", post).AssertStatus(422)
			bob.call("post", map[string]any{"body": "Stale"}).AssertNotFound()
			alice.call("getTimeline", nil).AssertOK().AssertJSONCount("result.sources.0.entries.0.data.mentions", 0)
		})
	}
}

func TestDiscussionChecksReplyAndResolutionSettingsOnEveryRequest(t *testing.T) {
	discussion := collaboration.ForRecord[panelUser]().Replyable(false).Resolvable(func(_ *filament.Context, user *panelUser) (bool, error) { return user.ID == 2, nil })
	client := discussionClient(t, discussion)
	alice := discussionAt(t, client, 1, discussionPath)
	bob := discussionAt(t, client, 2, discussionPath)
	bob.call("resolve", map[string]any{"resolved": true}).AssertOK()
	alice.call("post", map[string]any{"body": "Closed"}).AssertStatus(409)
	bob.call("resolve", map[string]any{"resolved": false}).AssertOK()

	id := alice.post("Question", nil)
	alice.call("post", map[string]any{"body": "Reply", "replyTo": id}).AssertForbidden()
	alice.call("resolve", map[string]any{"resolved": true}).AssertForbidden()
	discussion.Replyable(true)
	reply := alice.post("Reply", id)
	bob.call("getTimeline", map[string]any{"cursors": map[string]string{"discussion": reply}}).AssertOK().AssertJSONPath("result.sources.0.entries.0.id", id)
}
