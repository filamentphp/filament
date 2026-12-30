package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"testing"
	"time"
	"uuid"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/broadcasttest"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
)

func fetchPopup(scope, id string) map[string]any {
	return call("filament:broadcastNotifications", "getBroadcastNotification", map[string]any{"scope": scope, "id": id}, nil)
}

func TestBroadcastNotificationsFollowTheSharedCasesOnlyAfterCommit(t *testing.T) {
	data, err := os.ReadFile("../../conformance/broadcast-notifications.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases struct {
		Popup      map[string]any
		Deliveries []struct {
			Popup, Store         bool
			Signals, UnreadCount int
		}
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).DatabaseNotifications(true)
	user := &panelUser{ID: 1}
	client := newClient(t, panel)
	broadcasts := broadcasttest.New(client)
	owner := client.ActingAs(user)
	page := owner.Get(notificationsPage).AssertOK()
	scope := page.Prop[string]("panel.databaseNotifications.scope")
	channel := "private-filament.notifications." + scope
	page.AssertProp("panel.broadcastNotifications", map[string]string{"scope": scope, "channel": channel})
	message := filament.NewNotification().Panel(panel).ID("assignment").Title("Project assigned").Info().Persistent(true)
	rollback := errors.New("rollback")
	if err := db.Transaction(client.Context(), func(ctx context.Context) error {
		if err := message.Broadcast(ctx, user); err != nil {
			return err
		}
		if err := message.SendToDatabaseAndDispatch(ctx, user); err != nil {
			return err
		}

		return rollback
	}); !errors.Is(err, rollback) {
		t.Fatalf("got %v, want rollback", err)
	}
	broadcasts.AssertNothingBroadcasted()

	for _, test := range cases.Deliveries {
		before := len(broadcasts.Broadcasts())
		if err := db.Transaction(client.Context(), func(ctx context.Context) error {
			if test.Popup {
				if err := message.Broadcast(ctx, user); err != nil {
					return err
				}
			}
			if test.Store {
				if err := message.SendToDatabaseAndDispatch(ctx, user); err != nil {
					return err
				}
			}
			if len(broadcasts.Broadcasts()) != before {
				t.Fatal("broadcast before commit")
			}

			return nil
		}); err != nil {
			t.Fatal(err)
		}
		signals := broadcasts.Broadcasts()[before:]
		if len(signals) != test.Signals {
			t.Fatalf("got %d signals, want %d", len(signals), test.Signals)
		}
		for index, signal := range signals {
			if signal.Queued || signal.Name != "filament.subject.changed" || len(signal.Channels) != 1 || signal.Channels[0].String() != channel {
				t.Fatalf("unexpected signal: %+v", signal)
			}
			if !test.Popup || index > 0 {
				assertJSONEqual(t, signal.Payload(), map[string]string{})

				continue
			}
			id, _ := signal.Payload()["popup"].(string)
			if _, err := uuid.Parse(id); err != nil {
				t.Fatal(err)
			}
			assertJSONEqual(t, signal.Payload(), map[string]string{"popup": id})
			owner.PostJSON(notificationsPage, fetchPopup(scope, id)).AssertOK().AssertExactJSON(map[string]any{"result": cases.Popup})
		}
		notificationCall(owner, notificationsPage, scope, "getUnreadCount", "").AssertOK().AssertExactJSON(map[string]any{"result": map[string]int{"unreadCount": test.UnreadCount}})
		owner.Get(notificationsPage).AssertOK().AssertFlashMissing("filamentNotifications")
	}
	before := len(broadcasts.Broadcasts())
	if err := message.SendToDatabase(client.Context(), user); err != nil {
		t.Fatal(err)
	}
	if len(broadcasts.Broadcasts()) != before {
		t.Fatal("SendToDatabase broadcast a signal")
	}
}

func TestBroadcastNotificationsRefreshFromTheWriterWhenTheReplicaLags(t *testing.T) {
	// Separate in-memory pools leave the replica without the notifications table.
	connection, err := db.Open(db.Config{URL: "sqlite::memory:", ReadHosts: []string{"sqlite://:memory:"}, Sticky: config.NeverSticky}, sqlite.Driver)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = connection.Close() })
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).DatabaseNotifications(true)
	user := &panelUser{ID: 1}
	client := newClient(t, panel).WithContext(connection.Context).ActingAs(user)
	if err := filament.CreateNotificationsTable(db.Writer(client.Context())); err != nil {
		t.Fatal(err)
	}
	if err := filament.NewNotification().Panel(panel).Title("Ready").SendToDatabaseAndDispatch(client.Context(), user); err != nil {
		t.Fatal(err)
	}
	scope := client.Get(notificationsPage).AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 1).Prop[string]("panel.databaseNotifications.scope")
	notificationCall(client, notificationsPage, scope, "getUnreadCount", "").AssertOK().AssertJSONPath("result.unreadCount", 1)
	notificationCall(client, notificationsPage, scope, "getNotifications", "").AssertOK().AssertJSONPath("result.items.0.content.title", "Ready")
	notificationCall(client, notificationsPage, scope, "markAllNotificationsAsRead", "").AssertOK().AssertJSONPath("result.items.0.read", true).AssertJSONPath("result.unreadCount", 0)
}

func TestBroadcastNotificationsReauthorizeJoinsAndPopupReadsWithoutDatabaseNotifications(t *testing.T) {
	configureReverb(t)
	allowed, enabled := true, true
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).
		Pages(filament.NewPage("dashboard").AuthorizeAccess(func(*filament.Context) error { return auth.Allow(allowed) }), filament.NewSimplePage("welcome")).
		Broadcasting(false).Broadcasting(func(*filament.Context) (bool, error) { return enabled, nil })
	user := &panelUser{ID: 1}
	client := newClient(t, panel).Freeze()
	broadcasts := broadcasttest.New(client)
	owner := client.ActingAs(user)
	scope := owner.Get(notificationsPage).AssertOK().AssertPropMissing("panel.databaseNotifications").Prop[string]("panel.broadcastNotifications.scope")
	owner.Get("/admin/welcome").AssertOK().AssertPropMissing("panel.broadcastNotifications")
	notificationCall(owner, notificationsPage, scope, "getUnreadCount", "").AssertNotFound()
	if err := filament.NewNotification().Panel(panel).Title("Saved").Broadcast(client.Context(), user); err != nil {
		t.Fatal(err)
	}
	signal := broadcasts.Broadcasts()[0]
	grant, err := broadcast.From(client.Context()).Authorize("12.34", signal.Channels[0], nil)
	if err != nil {
		t.Fatal(err)
	}
	join := call("filament:broadcastNotifications", "filament:authorizeRealtime", map[string]any{"scope": scope, "socketId": "12.34"}, nil)
	owner.PostJSON(notificationsPage, join).AssertOK().AssertJSONPath("result.auth", grant.Auth)
	owner.PostJSON(notificationsPage, fetchPopup(scope, "invalid")).AssertNotFound()
	id := signal.Payload()["popup"].(string)
	read := fetchPopup(scope, id)
	want := map[string]any{"result": map[string]string{"title": "Saved", "id": id}}
	owner.PostJSON(notificationsPage, read).AssertOK().AssertExactJSON(want)
	other := client.ActingAs(&panelUser{ID: 2})
	foreign := other.Get(notificationsPage).AssertOK().Prop[string]("panel.broadcastNotifications.scope")
	other.PostJSON(notificationsPage, fetchPopup(foreign, id)).AssertOK().AssertExactJSON(map[string]any{"result": nil})
	for _, request := range []map[string]any{join, read} {
		other.PostJSON(notificationsPage, request).AssertNotFound()
		owner.PostJSON("/admin/welcome", request).AssertNotFound()
		allowed = false
		owner.PostJSON(notificationsPage, request).AssertForbidden()
		allowed, enabled = true, false
		owner.PostJSON(notificationsPage, request).AssertNotFound()
		enabled = true
	}
	owner.Travel(59*time.Second).PostJSON(notificationsPage, read).AssertOK().AssertExactJSON(want)
	owner.Travel(2*time.Second).PostJSON(notificationsPage, read).AssertOK().AssertExactJSON(map[string]any{"result": nil})
	panel.Broadcasting(false)
	owner.Get(notificationsPage).AssertOK().AssertPropMissing("panel.broadcastNotifications")
}

func TestBroadcastNotificationsTargetEachRecipientInTheSelectedTenant(t *testing.T) {
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").DatabaseNotifications(true)
	client := newClient(t, panel)
	seedTenants(t, client)
	broadcasts := broadcasttest.New(client)
	users := []*tenantMember{{ID: 7, Memberships: []int64{1, 2}}, {ID: 8, Memberships: []int64{1, 2}}}
	message := filament.NewNotification().Title("North only").Panel(panel)
	if message.Broadcast(client.Context(), users...) == nil {
		t.Fatal("accepted a missing tenant")
	}
	message.Tenant(&organization{ID: 1})
	if err := message.Broadcast(client.Context(), users...); err != nil {
		t.Fatal(err)
	}
	if err := message.SendToDatabaseAndDispatch(client.Context(), users...); err != nil {
		t.Fatal(err)
	}
	signals := broadcasts.Broadcasts()
	if len(signals) != 4 {
		t.Fatalf("got %d signals, want 4", len(signals))
	}
	for index, user := range users {
		owner := client.ActingAs(user)
		north := owner.Get("/app/north/dashboard").AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 1)
		channel := north.Prop[string]("panel.broadcastNotifications.channel")
		if signals[index].Channels[0].String() != channel || signals[index+len(users)].Channels[0].String() != channel {
			t.Fatalf("got signals for another recipient, want %q", channel)
		}
		id := signals[index].Payload()["popup"].(string)
		read := fetchPopup(north.Prop[string]("panel.broadcastNotifications.scope"), id)
		owner.PostJSON(north.Prop[string]("page.methodsUrl"), read).AssertOK().AssertJSONPath("result.title", "North only")
		south := owner.Get("/app/south/dashboard").AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 0)
		owner.PostJSON(south.Prop[string]("page.methodsUrl"), read).AssertNotFound()
	}
}
