package filament_test

import (
	"encoding/json"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type avatarUser struct {
	panelUser
	AvatarURL string
}

type brandedUser struct{ panelUser }

var (
	_ filament.HasName   = brandedUser{}
	_ filament.HasAvatar = brandedUser{}
)

func (u brandedUser) GetFilamentName() string { return u.Name + " Patel" }

func (brandedUser) GetFilamentAvatarURL() string { return "/avatars/custom.png" }

func TestUserMenuGroupsSortsAndHidesItemsAroundTheProfileAndSignOutLinks(t *testing.T) {
	data, err := os.ReadFile("../../conformance/user-menu.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases struct {
		Name   string
		Before []string
		Groups [][]string
		Logout map[string]any
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	panel := loginPanel("staff").CanAccessPanel(true).Profile().UserMenuItems(
		[]*actions.Action{actions.NewAction("terms").URL("/terms").Sort(2), actions.NewAction("hidden").URL("/hidden").Hidden(func(*filament.Context) (bool, error) { return true, nil }), actions.NewAction("help").URL("/help")},
		[]*actions.Action{actions.NewAction("settings").URL("/settings").Sort(func(*filament.Context) (int, error) { return -2, nil })},
	).UserMenuItems(actions.NewAction("lock").URL("/lock").PostToURL(true)).UserMenuItems(filament.LogoutAction().Label("Leave"))
	client := newClient(t, panel)
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	type item struct {
		Key   string         `json:"key"`
		Props map[string]any `json:"props"`
	}
	keys := func(items []item) []string {
		result := make([]string, len(items))
		for index, item := range items {
			result[index] = item.Key
		}

		return result
	}
	menu := member.Get("/staff/dashboard").AssertOK().AssertPropMissing("panel.userMenu.avatarUrl").AssertPropMissing("panel.userMenu.position").Prop[struct {
		Name   string   `json:"name"`
		Before []item   `json:"before"`
		Groups [][]item `json:"groups"`
	}]("panel.userMenu")
	if menu.Name != cases.Name {
		t.Fatalf("got name %q, want %q", menu.Name, cases.Name)
	}
	assertJSONEqual(t, keys(menu.Before), cases.Before)
	var groups [][]string
	for _, group := range menu.Groups {
		groups = append(groups, keys(group))
	}
	assertJSONEqual(t, groups, cases.Groups)
	logout := menu.Groups[len(menu.Groups)-1][1].Props
	for name, want := range cases.Logout {
		if logout[name] != want {
			t.Fatalf("got logout %s %v, want %v", name, logout[name], want)
		}
	}
	profile := member.Get("/staff/profile").AssertOK().Prop[[]item]("panel.userMenu.before")
	assertJSONEqual(t, keys(profile), []string{"settings"})
}

func TestUserMenuMovesBuiltInItemsToTheirGroupAndLeavesThemOutWithoutTheirPages(t *testing.T) {
	placed := loginPanel("staff").CanAccessPanel(true).Profile().UserMenuItems(
		[]*actions.Action{filament.LogoutAction()},
		[]*actions.Action{actions.NewAction("help").URL("/help"), filament.ProfileAction().Label("My account")},
	)
	unavailable := filament.NewPanel("members").CanAccessPanel[panelUser](true).
		UserMenuItems(filament.ProfileAction(), filament.LogoutAction(), actions.NewAction("help").URL("/help"))
	client := newClient(t, placed, unavailable)
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	member.Get("/staff/dashboard").AssertOK().
		AssertProp("panel.userMenu.before.0.props.label", "My account").
		AssertProp("panel.userMenu.before.0.props.url", "/staff/profile").
		AssertProp("panel.userMenu.before.0.props.icon", "heroicon-user-circle").
		AssertProp("panel.userMenu.groups.0.0.key", "logout").
		AssertPropMissing("panel.userMenu.groups.0.1").
		AssertProp("panel.userMenu.groups.1.0.key", "help").
		AssertPropMissing("panel.userMenu.groups.1.1")
	member.Get("/members/dashboard").AssertOK().
		AssertProp("panel.userMenu.before", []any{}).
		AssertProp("panel.userMenu.groups.0.0.key", "help").
		AssertPropMissing("panel.userMenu.groups.0.1")
}

func TestUserMenuShowsTheUsersNameAndAvatarAndFallsBackToInitials(t *testing.T) {
	staff := filament.NewPanel("staff").CanAccessPanel[panelUser](true)
	avatars := filament.NewPanel("avatars").CanAccessPanel[avatarUser](true)
	branded := filament.NewPanel("branded").CanAccessPanel[brandedUser](true)
	client := newClient(t, staff, avatars, branded)
	switcher := map[string]any{"defaultThemeMode": "system"}
	for _, test := range []struct {
		user panelUser
		want map[string]any
	}{
		{panelUser{ID: 7, Name: "Asha", Email: "asha@example.com"}, map[string]any{"name": "Asha", "before": []any{}, "themeSwitcher": switcher, "groups": []any{}}},
		{panelUser{ID: 7, Email: "asha@example.com"}, map[string]any{"name": "asha@example.com", "before": []any{}, "themeSwitcher": switcher, "groups": []any{}}},
		{panelUser{ID: 7}, map[string]any{"name": "7", "before": []any{}, "themeSwitcher": switcher, "groups": []any{}}},
	} {
		client.ActingAs(&test.user).Get("/staff/dashboard").AssertOK().AssertProp("panel.userMenu", test.want)
	}
	client.ActingAs(&avatarUser{panelUser{ID: 7, Name: "Asha"}, "/avatars/asha.png"}).Get("/avatars/dashboard").AssertOK().
		AssertProp("panel.userMenu.name", "Asha").AssertProp("panel.userMenu.avatarUrl", "/avatars/asha.png")
	client.ActingAs(&avatarUser{panelUser: panelUser{ID: 7, Name: "Asha"}}).Get("/avatars/dashboard").AssertOK().
		AssertPropMissing("panel.userMenu.avatarUrl")
	client.ActingAs(&brandedUser{panelUser{ID: 7, Name: "Asha"}}).Get("/branded/dashboard").AssertOK().
		AssertProp("panel.userMenu.name", "Asha Patel").AssertProp("panel.userMenu.avatarUrl", "/avatars/custom.png")
}

func TestUserMenuIsHiddenFromGuestsAndWhenDisabledAndMovesToTheSidebar(t *testing.T) {
	panel := loginPanel("staff").CanAccessPanel(true).UserMenuPosition(filament.UserMenuPositionSidebar).
		UserMenu(func(ctx *filament.Context) (bool, error) { return !ctx.Request().URL.Query().Has("hidden"), nil }).
		Pages(filament.NewPage("dashboard"), filament.NewSimplePage("welcome"))
	topbar := loginPanel("topbar").CanAccessPanel(true).UserMenuPosition(filament.UserMenuPositionSidebar).UserMenuPosition(filament.UserMenuPositionTopbar)
	disabled := loginPanel("disabled").CanAccessPanel(true).UserMenu(true).UserMenu(false)
	client := newClient(t, panel, topbar, disabled)
	client.Get("/staff/login").AssertOK().AssertPropMissing("panel.userMenu")
	member := client.ActingAs(&panelUser{ID: 7, Name: "Asha"})
	member.Get("/staff/dashboard").AssertOK().AssertProp("panel.userMenu.position", "sidebar").AssertProp("panel.userMenu.groups.0.0.key", "logout")
	member.Get("/staff/welcome").AssertOK().AssertPropMissing("panel.userMenu.position").AssertProp("panel.userMenu.groups.0.0.key", "logout")
	member.Get("/staff/dashboard?hidden").AssertOK().AssertPropMissing("panel.userMenu")
	member.Get("/topbar/dashboard").AssertOK().AssertPropMissing("panel.userMenu.position")
	member.Get("/disabled/dashboard").AssertOK().AssertPropMissing("panel.userMenu")
}

func TestUserMenuRejectsItemsThatAreNotURLActionsAtStartup(t *testing.T) {
	for name, configure := range map[string]func(*filament.Action) *filament.Action{
		"blank": func(action *filament.Action) *filament.Action { return action.URL(" ") },
		"method": func(action *filament.Action) *filament.Action {
			return action.Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "", nil }))
		},
		"submit":       func(action *filament.Action) *filament.Action { return action.Submit() },
		"modal":        func(action *filament.Action) *filament.Action { return action.Modal(schemas.NewModal()) },
		"confirmation": func(action *filament.Action) *filament.Action { return action.RequiresConfirmation(true) },
		"surface":      func(action *filament.Action) *filament.Action { return action.Surface("details", schemas.NewModal()) },
	} {
		t.Run(name, func(t *testing.T) {
			for _, item := range []*filament.Action{actions.NewAction("archive").URL("/archive"), filament.LogoutAction(), filament.ProfileAction()} {
				panel := loginPanel("staff").CanAccessPanel(true).Profile().UserMenuItems(configure(item))
				if err := startupError(panel); err == nil || !strings.Contains(err.Error(), "user menu items must be URL actions without a modal") {
					t.Fatalf("got %v, want an invalid user menu item error", err)
				}
			}
		})
	}
}
