package filament_test

import (
	"encoding/json"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestNotificationsSendButtonsThatOpenURLsDispatchEventsAndRunPageActions(t *testing.T) {
	ship := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		if request.Header.Get("X-Ship") != "" {
			err := filament.NewNotification().
				Title("Order shipped").
				Actions(
					actions.NewAction("view").
						Button().
						URL("/admin/orders/5").
						OpenURLInNewTab(true).
						MarkAsRead(true),
					actions.NewAction("unship").
						Color(filament.ColorGray).
						Page("/admin/orders/5").
						Close(),
					actions.NewAction("track").
						Close().
						Dispatch("trackOrder").
						DispatchData(map[string]any{"order": 5}),
					actions.NewAction("secret").
						URL("/admin/secret").
						Hidden(true),
					actions.NewAction("audit").
						URL("/admin/audit").
						AuthorizeUsing(func(*filament.Context) error { return auth.Deny("Private") }),
				).
				Send(request)
			if err != nil {
				return web.Fail(err)
			}
		}

		return next(request)
	})
	client := newClient(t, filament.NewPanel("admin").Middleware(ship).Pages(filament.NewPage("reports")))

	client.WithHeader("X-Ship", "1").WithoutRedirects().Get("/admin").AssertRedirect("/admin/reports")
	client.WithHeader("X-Inertia", "true").Get("/admin/reports").AssertOK().
		AssertJSONPath("flash.filamentNotifications.0.actions", []map[string]any{
			{"name": "view", "label": "View", "disabled": false, "trigger": "button", "size": "sm", "url": "/admin/orders/5", "markAsRead": true, "openUrlInNewTab": true},
			{"name": "unship", "label": "Unship", "color": "gray", "disabled": false, "trigger": "link", "size": "sm", "page": map[string]any{"url": "/admin/orders/5", "action": "unship"}, "close": true},
			{"name": "track", "label": "Track", "disabled": false, "trigger": "link", "size": "sm", "dispatch": map[string]any{"event": "trackOrder", "data": map[string]any{"order": 5}}, "close": true},
		})
}

func TestDatabaseNotificationsStoreTheSameButtons(t *testing.T) {
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).DatabaseNotifications(true)
	user := &panelUser{ID: 1}
	client := newClient(t, panel).ActingAs(user)
	err := filament.NewNotification().
		Title("New order").
		Panel(panel).
		Actions(actions.NewAction("view").URL("/admin/orders/5")).
		SendToDatabase(client.Context(), user)
	if err != nil {
		t.Fatal(err)
	}

	scope := client.Get(notificationsPage).AssertOK().Prop[string]("panel.databaseNotifications.scope")
	notificationCall(client, notificationsPage, scope, "getNotifications", "").AssertOK().
		AssertJSONPath("result.items.0.content.actions", []map[string]any{
			{"name": "view", "label": "View", "disabled": false, "trigger": "link", "size": "sm", "url": "/admin/orders/5"},
		})
}

func TestNotificationsRefuseButtonsThatCarryCodeOrOpenAModal(t *testing.T) {
	handler := filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil })
	for name, test := range map[string]struct {
		buttons []*actions.Action
		want    string
	}{
		"an inline handler":    {[]*actions.Action{actions.NewAction("undo").Action(handler)}, "can't run its own handler"},
		"a confirmation":       {[]*actions.Action{actions.NewAction("undo").Page("/admin/posts").RequiresConfirmation(true)}, "can't run its own handler or open a modal"},
		"a form":               {[]*actions.Action{actions.NewAction("undo").Schema([]filament.Component{})}, "can't run its own handler or open a modal"},
		"a modal":              {[]*actions.Action{actions.NewAction("undo").Modal(schemas.NewModal().Heading("Undo"))}, "can't run its own handler or open a modal"},
		"a browser expression": {[]*actions.Action{actions.NewAction("undo").URL(filament.When(filament.State("archived").IsTrue(), "/admin/archive", "/admin/posts"))}, "can't use expressions"},
		"duplicate names":      {[]*actions.Action{actions.NewAction("view"), actions.NewAction("view")}, `more than one button named "view"`},
		"read and unread":      {[]*actions.Action{actions.NewAction("undo").MarkAsRead(true).MarkAsUnread(true)}, "both read and unread"},
		"event data alone":     {[]*actions.Action{actions.NewAction("undo").URL("/admin").DispatchData(map[string]any{"order": 5})}, "sets event data without Dispatch"},
	} {
		_, err := json.Marshal(filament.NewNotification().Title("Saved").Actions(test.buttons...))
		if err == nil || !strings.Contains(err.Error(), test.want) {
			t.Errorf("%s: got %v, want an error containing %q", name, err, test.want)
		}
	}
}

func TestSchemasRejectNotificationOnlyButtonSettings(t *testing.T) {
	for _, action := range []*actions.Action{
		actions.NewAction("undo").Page("/admin/posts"),
		actions.NewAction("undo").Dispatch("undone"),
		actions.NewAction("undo").URL("/admin").DispatchData(map[string]any{"order": 5}),
		actions.NewAction("undo").URL("/admin").MarkAsRead(true),
		actions.NewAction("undo").URL("/admin").Close(),
	} {
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{action})))
		if err == nil || !strings.Contains(err.Error(), "notification") {
			t.Errorf("got %v, want an error about notification buttons", err)
		}
	}
}

func TestNotificationButtonsRunPageActionsWithThePagesOwnAccessChecks(t *testing.T) {
	var runs []string
	allowed := true
	run := func(name string, result any) filament.Method {
		return filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) {
			runs = append(runs, name)

			return result, nil
		})
	}
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("orders").
		HeaderActions(
			actions.NewAction("unship").
				Visible(func(*filament.Context) (bool, error) { return allowed, nil }).
				Action(run("unship", "Unshipped")).
				SuccessNotificationTitle("Order unshipped").
				SuccessRedirectURL("/admin/orders?unshipped=1"),
			actions.NewAction("cancel").
				RequiresConfirmation(true).
				Action(run("cancel", nil)),
		).
		Content([]filament.Component{
			schemas.NewSection("Archive").Schema([]filament.Component{
				actions.NewAction("archive").
					HiddenTrigger(true).
					Action(run("archive", nil)),
			}),
		}),
	))
	use := func(action string) map[string]any {
		return map[string]any{"component": action, "method": "filament:notificationAction"}
	}

	client.PostJSON("/admin/orders", use("unship")).AssertOK().
		AssertJSONPath("result", "Unshipped").
		AssertJSONPath("feedback", map[string]any{"successNotificationTitle": "Order unshipped", "successRedirectUrl": "/admin/orders?unshipped=1"})
	client.PostJSON("/admin/orders", use("headerActions.unship")).AssertOK()

	// The button only names the action. The page decides who may run it now.
	allowed = false
	client.PostJSON("/admin/orders", use("unship")).AssertNotFound()

	client.PostJSON("/admin/orders", use("cancel")).AssertNotFound()
	client.PostJSON("/admin/orders", use("missing")).AssertNotFound()
	client.PostJSON("/admin/orders", use("archive")).AssertOK().AssertJSONMissingPath("feedback")

	if diff := gocmp.Diff([]string{"unship", "unship", "archive"}, runs); diff != "" {
		t.Fatalf("runs (-want +got):\n%s", diff)
	}
	client.Get("/admin/orders").AssertOK().AssertProp("page.schema.0.schema.0.props.hiddenTrigger", true)
}

func TestNotificationButtonsRefuseAnActionKeyThatMoreThanOneActionUses(t *testing.T) {
	refresh := func() *actions.Action {
		return actions.NewAction("refresh").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil }))
	}
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("orders").
		HeaderActions(refresh()).
		Content([]filament.Component{schemas.NewSection("Totals").Key("totals").Schema([]filament.Component{refresh()})}),
	))

	client.PostJSON("/admin/orders", map[string]any{"component": "refresh", "method": "filament:notificationAction"}).AssertNotFound()
	client.PostJSON("/admin/orders", map[string]any{"component": "headerActions.refresh", "method": "filament:notificationAction"}).AssertOK()
}
