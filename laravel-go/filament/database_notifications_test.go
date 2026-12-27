package filament_test

import (
	"encoding/json"
	"errors"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
)

const notificationsPage = "/admin/dashboard"

var notificationsMigration = db.Migration{Name: "2026_12_22_000001_create_filament_notifications_table", Run: filament.CreateNotificationsTable}

type notificationResponse struct {
	Result struct {
		Items []struct {
			ID        string `json:"id"`
			CreatedAt string `json:"createdAt"`
			Read      bool   `json:"read"`
			Content   struct {
				Title string `json:"title"`
			} `json:"content"`
		} `json:"items"`
	} `json:"result"`
}

func notificationCall(client *laraveltest.Client, path, scope, method, id string) *webtest.Response {
	return client.PostJSON(path, call("filament:databaseNotifications", method, map[string]any{"scope": scope, "page": 1, "id": id}, nil))
}

func TestDatabaseNotificationsFollowTheSharedCasesAndDeliverPopupsSeparately(t *testing.T) {
	data, err := os.ReadFile("../../conformance/database-notifications.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []struct {
		Method, Title      string
		Items, UnreadCount int
		Read               *bool
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).DatabaseNotifications(true)
	user := &panelUser{ID: 1}
	client := newClient(t, panel).ActingAs(user)
	ctx := client.Context()
	message := filament.NewNotification().Title("Import finished").Panel(panel).Success().Persistent(true)
	if err := message.SendToDatabase(ctx, user); err != nil {
		t.Fatal(err)
	}
	if err := message.SendOnNextVisit(ctx, user); err != nil {
		t.Fatal(err)
	}
	if err := filament.NewNotification().Title("Export ready").Panel(panel).SendToDatabase(ctx, user); err != nil {
		t.Fatal(err)
	}
	client.WithHeader("Purpose", "prefetch").Get(notificationsPage).AssertOK().AssertFlashMissing("filamentNotifications")
	page := client.Get(notificationsPage).AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 2).
		AssertFlash("filamentNotifications.0.title", "Import finished").AssertFlash("filamentNotifications.0.persistent", true)
	popupID := page.Flash[string]("filamentNotifications.0.id")
	scope := page.Prop[string]("panel.databaseNotifications.scope")
	client.Get(notificationsPage).AssertOK().AssertFlashMissing("filamentNotifications")

	ids := map[string]string{}
	for _, test := range cases {
		response := notificationCall(client, notificationsPage, scope, test.Method, ids[test.Title]).AssertOK().
			AssertJSONPath("result.unreadCount", test.UnreadCount).AssertJSONCount("result.items", test.Items).
			AssertJSONPath("result.hasMore", false).AssertJSONMissingPath("result.items.0.content.persistent").AssertJSONMissingPath("result.items.0.content.id")
		result := response.JSON[notificationResponse]().Result
		found := false
		for _, item := range result.Items {
			if item.ID == "" || item.ID == popupID || item.CreatedAt == "" {
				t.Fatalf("invalid stored item: %+v", item)
			}
			ids[item.Content.Title] = item.ID
			if item.Content.Title == test.Title {
				found = true
				if test.Read != nil && item.Read != *test.Read {
					t.Fatalf("%s: got read %t, want %t", test.Method, item.Read, *test.Read)
				}
			}
		}
		if test.Title != "" && found != (test.Method != "removeNotification") {
			t.Fatalf("%s: unexpected presence of %q", test.Method, test.Title)
		}
	}
}

func TestDatabaseNotificationsScopeEveryOperationToTheRecipientTypeIdentifierAndPanel(t *testing.T) {
	enabled := true
	admin := filament.NewPanel("admin").CanAccessPanel[panelUser](true).DatabaseNotifications(func(*filament.Context) (bool, error) { return enabled, nil })
	staff := filament.NewPanel("staff").CanAccessPanel[panelUser](true).DatabaseNotifications(true)
	client := newClient(t, admin, staff)
	ctx := client.Context()
	first, second := panelUser{ID: 1}, panelUser{ID: 2}
	message := filament.NewNotification().Title("Import finished")
	if message.SendToDatabase(ctx, first) == nil {
		t.Fatal("accepted an implicit panel outside a request")
	}
	if err := message.Panel(admin).SendToDatabase(ctx, first, second); err != nil {
		t.Fatal(err)
	}
	if err := message.SendToDatabase(ctx, tenantMember{ID: 1}); err != nil {
		t.Fatal(err)
	}
	if err := message.Panel(staff).SendToDatabase(ctx, first); err != nil {
		t.Fatal(err)
	}
	owner, other := client.ActingAs(&first), client.ActingAs(&second)
	scope := owner.Get(notificationsPage).AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 1).Prop[string]("panel.databaseNotifications.scope")
	foreign := other.Get(notificationsPage).AssertOK().Prop[string]("panel.databaseNotifications.scope")
	items := notificationCall(other, notificationsPage, foreign, "getNotifications", "").AssertOK().JSON[notificationResponse]().Result.Items
	if len(items) != 1 {
		t.Fatalf("got %d notifications for the other recipient, want 1", len(items))
	}
	notificationCall(owner, notificationsPage, scope, "removeNotification", items[0].ID).AssertOK().AssertJSONCount("result.items", 1)
	notificationCall(other, notificationsPage, scope, "clearNotifications", "").AssertNotFound()
	notificationCall(owner, "/staff/dashboard", scope, "clearNotifications", "").AssertNotFound()
	notificationCall(owner, notificationsPage, scope, "clearNotifications", "").AssertOK().AssertJSONCount("result.items", 0)
	other.Get(notificationsPage).AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 1)
	owner.Get("/staff/dashboard").AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 1)
	enabled = false
	owner.Get(notificationsPage).AssertOK().AssertPropMissing("panel.databaseNotifications")
	notificationCall(owner, notificationsPage, scope, "getNotifications", "").AssertNotFound()
}

func TestDatabaseNotificationsPaginateNewestFirstAndValidateBeforeMutating(t *testing.T) {
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).DatabaseNotifications(true)
	user := &panelUser{ID: 1}
	client := newClient(t, panel).ActingAs(user)
	message := filament.NewNotification().Panel(panel)
	if err := message.Title("First").SendToDatabase(client.Context(), user); err != nil {
		t.Fatal(err)
	}
	for range 50 {
		if err := message.Title("Later").SendToDatabase(client.Context(), user); err != nil {
			t.Fatal(err)
		}
	}
	scope := client.Get(notificationsPage).AssertOK().Prop[string]("panel.databaseNotifications.scope")
	notificationCall(client, notificationsPage, scope, "removeNotification", "invalid").AssertStatus(422)
	client.PostJSON(notificationsPage, call("filament:databaseNotifications", "clearNotifications", map[string]any{"scope": scope, "page": 1.5}, nil)).AssertStatus(422)
	notificationCall(client, notificationsPage, scope, "getNotifications", "").AssertOK().AssertJSONCount("result.items", 50).
		AssertJSONPath("result.unreadCount", 51).AssertJSONPath("result.hasMore", true)
	client.PostJSON(notificationsPage, call("filament:databaseNotifications", "getNotifications", map[string]any{"scope": scope, "page": 2}, nil)).
		AssertOK().AssertJSONCount("result.items", 1).AssertJSONPath("result.items.0.content.title", "First").AssertJSONPath("result.hasMore", false)
}

func TestDatabaseNotificationsUseTheTenantPrimaryKeyForBackgroundDelivery(t *testing.T) {
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").DatabaseNotifications(true)
	user := &tenantMember{ID: 7, Memberships: []int64{1, 2}}
	client := newClient(t, panel).ActingAs(user)
	seedTenants(t, client)
	ctx := client.Context()
	message := filament.NewNotification().Title("North only").Panel(panel)
	if message.SendToDatabase(ctx, user) == nil || message.Tenant(&projectSponsor{ID: 1}).SendToDatabase(ctx, user) == nil {
		t.Fatal("accepted a missing or incorrect tenant")
	}
	if err := message.Tenant(&organization{ID: 1}).SendToDatabase(ctx, user); err != nil {
		t.Fatal(err)
	}
	if err := message.SendOnNextVisit(ctx, user); err != nil {
		t.Fatal(err)
	}
	south := client.Get("/app/south/dashboard").AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 0).AssertFlashMissing("filamentNotifications")
	notificationCall(client, south.Prop[string]("page.methodsUrl"), south.Prop[string]("panel.databaseNotifications.scope"), "clearNotifications", "").AssertOK()
	north := client.Get("/app/north/dashboard").AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 1).AssertFlash("filamentNotifications.0.title", "North only")
	notificationCall(client, south.Prop[string]("page.methodsUrl"), north.Prop[string]("panel.databaseNotifications.scope"), "clearNotifications", "").AssertNotFound()
}

type notificationSource struct {
	filament.ComponentBase[*notificationSource]
	failure     error
	resolutions int
}

var _ filament.Component = (*notificationSource)(nil)

func (*notificationSource) Node() filament.Node { return filament.Node{Type: "timeline"} }

func (*notificationSource) Methods() map[string]filament.Method {
	return map[string]filament.Method{"notify": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
		if err := filament.StoreNotificationReference(ctx, &panelUser{ID: 1}, "discussion", map[string]string{"id": "31"}); err != nil {
			return false, err
		}

		return true, filament.StoreNotificationReference(ctx, &panelUser{ID: 1}, "private", map[string]string{"id": "32"})
	})}
}

func (s *notificationSource) ResolveDatabaseNotification(ctx *filament.Context, componentKey, sourceKey string, reference json.RawMessage) (*filament.Notification, error) {
	s.resolutions++
	project, err := ctx.Subject[string]()
	if err != nil || project == nil || *project != "51" || ctx.Request().RequestURI != "/admin/projects/51/history" || ctx.Request().Method != "GET" || ctx.String("draft") != "fresh" || auth.ID(ctx) != "1" {
		return nil, errors.New("missing fresh origin request, recipient or subject")
	}
	if sourceKey == "private" && string(reference) == `{"id":"32"}` {
		return nil, auth.Allow(false)
	}
	if componentKey != "edit.details.timeline" || sourceKey != "discussion" || string(reference) != `{"id":"31"}` {
		return nil, errors.New("unexpected notification reference")
	}
	if _, err := db.Table("filament_notifications").WhereEq("kind", "reference").Value[string](ctx, "id"); err != nil {
		return nil, err
	}

	return filament.NewNotification().Title("Message 31"), s.failure
}

func TestDatabaseNotificationsSkipReferenceStorageWhenStaticallyDisabled(t *testing.T) {
	source := &notificationSource{}
	source.ComponentBase = filament.NewComponentBase(source)
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).
		Pages(filament.NewPage("edit").Content([]filament.Component{source.Key("timeline")}))
	client := newClient(t, panel).ActingAs(&panelUser{ID: 2})
	request := call("timeline", "notify", nil, nil)

	client.PostJSON(editPage, request).AssertOK().AssertJSONPath("result", true)
	panel.DatabaseNotifications(true).DatabaseNotifications(false)
	client.PostJSON(editPage, request).AssertOK().AssertJSONPath("result", true)
	if count, err := db.Table("filament_notifications").Count(client.Context()); err != nil || count != 0 {
		t.Fatalf("got %d notifications, want none: %v", count, err)
	}
}

func TestDatabaseNotificationsReauthorizeReferencesOnCountsReadsAndWrites(t *testing.T) {
	source := &notificationSource{}
	source.ComponentBase = filament.NewComponentBase(source)
	binds := 0
	revoked := false
	source.Hidden(func(ctx *filament.Context) (bool, error) {
		binds++

		return revoked, nil
	})
	subject := filament.NewSubject[string]().ResolveUsing(func(ctx *filament.Context) (*string, error) {
		return new(ctx.Request().PathValue("record")), nil
	})
	details := schemas.NewSection("Details").Key("details").Subject(subject).Schema([]filament.Component{source.Key("timeline")})
	form := forms.NewForm("edit").Schema([]filament.Component{forms.NewTextInput("draft").Default("fresh"), details})
	projects := filament.NewResource[tenantProject]().Slug("projects").Pages(map[string]*filament.Page{
		"history": filament.NewResourcePage("/{record}/history").Content([]filament.Component{form}),
	})
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Resources(projects).
		DatabaseNotifications(func(ctx *filament.Context) (bool, error) {
			if auth.ID(ctx) != "1" {
				return false, errors.New("evaluated the recipient's notification setting as the author")
			}

			return true, nil
		})
	client := newClient(t, panel)
	client.ActingAs(&panelUser{ID: 2}).PostJSON("/admin/projects/51/history?draft=secret", call("edit.details.timeline", "notify", nil, map[string]any{"draft": "secret"})).AssertOK()
	data, err := db.Table("filament_notifications").Value[string](client.Context(), "data")
	if err != nil || strings.Contains(data, "Message 31") || strings.Contains(data, "secret") {
		t.Fatalf("unexpected reference %s: %v", data, err)
	}
	owner := client.ActingAs(&panelUser{ID: 1})
	binds = 0
	scope := owner.Get(notificationsPage).AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 1).Prop[string]("panel.databaseNotifications.scope")
	if binds != 1 || source.resolutions != 2 {
		t.Fatalf("got %d origin binds and %d message resolutions, want 1 and 2", binds, source.resolutions)
	}
	revoked = true
	owner.Get(notificationsPage).AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 0)
	if binds != 2 || source.resolutions != 2 {
		t.Fatalf("got %d origin binds and %d message resolutions after revocation, want 2 and 2", binds, source.resolutions)
	}
	revoked = false
	notificationCall(owner, notificationsPage+"?draft=private", scope, "getNotifications", "").AssertOK().AssertJSONPath("result.items.0.content.title", "Message 31")
	for _, failure := range []error{web.Errorf(400, "Missing selector"), web.Errorf(422, "Invalid selection"), auth.Allow(false)} {
		source.failure = failure
		owner.Get(notificationsPage).AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 0)
	}
	for _, method := range []string{"markAllNotificationsAsRead", "clearNotifications"} {
		notificationCall(owner, notificationsPage, scope, method, "").AssertOK().AssertJSONCount("result.items", 0).AssertJSONPath("result.unreadCount", 0)
	}
	source.failure = errors.New("source unavailable")
	notificationCall(owner, notificationsPage, scope, "clearNotifications", "").AssertStatus(500)
	source.failure = nil
	owner.Get(notificationsPage).AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 1)
}
