package filament_test

import (
	"encoding/json"
	"os"
	"strings"
	"testing"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/broadcasttest"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func presenceClients(t *testing.T, pages ...*filament.Page) (*laraveltest.Client, *laraveltest.Client) {
	t.Helper()
	client := newClient(t, filament.NewPanel("admin").CanAccessPanel[panelUser](true).Pages(pages...))
	ada := panelUser{Name: "Ada", Email: "ada@example.com", Membership: "editor"}
	ben := panelUser{Name: "Ben", Email: "ben@example.com", Membership: "editor"}
	for _, user := range []*panelUser{&ada, &ben} {
		if err := model.Create(client.Context(), user); err != nil {
			t.Fatal(err)
		}
	}

	return client.ActingAs(&ada), client.NewBrowser().ActingAs(&ben)
}

func allowEditor(_ *filament.Context, participant *panelUser) error {
	return auth.Allow(participant.Membership == "editor")
}

const presenceTab = "00000000-0000-0000-0000-000000000001"

func TestPresenceSharesFocusAndLeavesWithoutBroadcastingParticipantDetails(t *testing.T) {
	ada, ben := presenceClients(t, filament.NewPage("edit").Content([]filament.Component{
		schemas.PresenceForPage().AuthorizeUsing(allowEditor),
		forms.NewForm("project").Schema([]filament.Component{forms.NewTextInput("title")}),
		forms.NewForm("create").Subject(filament.NewSubject[persistedArticle]()).Schema([]filament.Component{forms.NewTextInput("title")}),
	}))
	broadcasts := broadcasttest.New(ada)
	clients := map[int]*laraveltest.Client{1: ada, 2: ben}
	scopes := map[int]string{}
	for id, client := range clients {
		scopes[id] = client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.subscription.scope")
	}
	raw, err := os.ReadFile("../../conformance/presence.json")
	if err != nil {
		t.Fatal(err)
	}
	var steps []struct {
		User     int
		Focus    map[string]string
		Leave    bool
		Expected []map[string]any
	}
	if err := json.Unmarshal(raw, &steps); err != nil {
		t.Fatal(err)
	}
	for _, step := range steps {
		request := call("presence", "filament:presence", map[string]any{
			"scope": scopes[step.User], "tab": presenceTab, "focus": step.Focus, "leave": step.Leave,
		}, map[string]any{})
		clients[step.User].PostJSON(editPage, request).AssertOK().AssertJSONPath("result", step.Expected)
	}
	messages := broadcasts.Broadcasts()
	if len(messages) != 5 {
		t.Fatalf("got %d broadcasts, want five membership or focus changes", len(messages))
	}
	for _, message := range messages {
		if message.Name != "filament.subject.changed" || string(message.Data) != "{}" || len(message.Channels) != 1 || !strings.HasPrefix(message.Channels[0].String(), "private-filament.presence.") {
			t.Fatalf("unexpected signal: %+v", message)
		}
	}
}

func TestPresenceRechecksAccessAndOnlyShowsFocusOnTheSameVisibleFieldAndRecord(t *testing.T) {
	record := int64(1)
	hidden := false
	page := func(slug, name string) *filament.Page {
		return filament.NewPage(slug).Content([]filament.Component{
			forms.NewForm("project").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
				return &persistedArticle{ID: record}, nil
			})).Schema([]filament.Component{
				schemas.PresenceForRecord().Name(name).AuthorizeUsing(allowEditor),
				forms.NewTextInput("title").Hidden(func(*filament.Context) (bool, error) { return hidden, nil }),
			}),
		})
	}
	ada, ben := presenceClients(t, page("edit", "internal"), page("view", "internal"), page("separate", "other"))
	request := func(client *laraveltest.Client, url string, focus any) map[string]any {
		scope := client.Get(url).AssertOK().Prop[string]("page.schema.0.schema.0.props.subscription.scope")
		body := call("project.presence", "filament:presence", map[string]any{"tab": presenceTab, "scope": scope, "focus": focus}, nil)
		body["form"] = "project"

		return body
	}
	adaRequest := request(ada, editPage, map[string]string{"form": "project", "path": "title"})
	benRequest := request(ben, editPage, nil)
	ada.PostJSON(editPage, adaRequest).AssertOK().AssertJSONPath("result", []any{})
	ben.PostJSON(editPage, adaRequest).AssertForbidden()
	ben.PostJSON(editPage, benRequest).AssertOK().AssertJSONPath("result.0.fields.0.path", "title")
	ben.PostJSON("/admin/view", request(ben, "/admin/view", nil)).AssertOK().AssertJSONPath("result.0.name", "Ada").AssertJSONPath("result.0.fields", []any{})
	ben.PostJSON("/admin/separate", request(ben, "/admin/separate", nil)).AssertOK().AssertJSONPath("result", []any{})
	hidden = true
	ben.PostJSON(editPage, benRequest).AssertOK().AssertJSONPath("result.0.fields", []any{})
	record = 2
	ben.PostJSON(editPage, benRequest).AssertForbidden()
	ben.PostJSON(editPage, request(ben, editPage, nil)).AssertOK().AssertJSONPath("result", []any{})
	record = 1
	if _, err := db.Exec(ada.Context(), "update panel_users set membership = 'reader' where name = 'Ada'"); err != nil {
		t.Fatal(err)
	}
	ada.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.0.props.subscription")
	ada.PostJSON(editPage, adaRequest).AssertForbidden()
	ben.PostJSON(editPage, benRequest).AssertOK().AssertJSONPath("result", []any{})
}

func TestPagePresenceDoesNotAttributeFocusToAChangedSubject(t *testing.T) {
	key := "shipment.1"
	subject := filament.NewMapSubject(map[string]any{"status": "in transit"})
	ada, ben := presenceClients(t, filament.NewPage("edit").Content([]filament.Component{
		schemas.PresenceForPage().AuthorizeUsing(allowEditor),
		forms.NewForm("unkeyed").Subject(subject).Schema([]filament.Component{forms.NewTextInput("status")}),
		forms.NewForm("shipment").Subject(subject).SubjectKey(func(*filament.Context) (string, error) {
			return key, nil
		}).Schema([]filament.Component{forms.NewTextInput("status")}),
	}))
	scope := ada.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.subscription.scope")
	focus := func(form string) {
		t.Helper()
		ada.PostJSON(editPage, call("presence", "filament:presence", map[string]any{
			"scope": scope, "tab": strings.Repeat("a", 36), "focus": map[string]string{"form": form, "path": "status"},
		}, nil)).AssertOK()
	}
	read := call("presence", "filament:presence", map[string]any{
		"scope": ben.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.subscription.scope"), "tab": presenceTab,
	}, nil)
	focus("unkeyed")
	ben.PostJSON(editPage, read).AssertOK().AssertJSONPath("result.0.fields", []any{})
	focus("shipment")
	key = "shipment.2"
	focus("shipment")
	ben.PostJSON(editPage, read).AssertOK().AssertJSONPath("result.0.fields", []any{})
}

func TestPresenceExpiresAnInactiveTabEvenWhenAnotherTabRenews(t *testing.T) {
	ada, ben := presenceClients(t, filament.NewPage("edit").Content([]filament.Component{schemas.PresenceForPage().AuthorizeUsing(allowEditor)}))
	request := func(client *laraveltest.Client) map[string]any {
		scope := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.subscription.scope")

		return call("presence", "filament:presence", map[string]any{"tab": presenceTab, "scope": scope}, nil)
	}
	ada.PostJSON(editPage, request(ada)).AssertOK()
	heartbeat := request(ben)
	ben.Travel(20*time.Second).PostJSON(editPage, heartbeat).AssertOK().AssertJSONPath("result.0.name", "Ada")
	ben.Travel(11*time.Second).PostJSON(editPage, heartbeat).AssertOK().AssertJSONPath("result", []any{})
}
