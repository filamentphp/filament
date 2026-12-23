package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type menuMember struct{ tenantMember }

// Deliberately include organizations that CanAccessTenant rejects.
func (*menuMember) GetTenants(ctx context.Context, _ *filament.Panel) ([]organization, error) {
	return model.Query[organization]().OrderBy("id").Get(ctx)
}

func TestTenantMenuChecksMembershipAndSwitchesToResourceIndexesOrHome(t *testing.T) {
	data, err := os.ReadFile("../../conformance/tenant-menu.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases struct {
		Visits []struct{ Path, Current, Other, URL string }
		Before []string
		Groups [][]string
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	projects := filament.NewResource[tenantProject]().Slug("projects").Pages(map[string]*filament.Page{
		"index": filament.NewResourcePage("/list"), "history": filament.NewResourcePage("/{record}/history"),
	})
	panel := func(id string) *filament.Panel {
		return filament.NewPanel(id).CanAccessPanel[menuMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects)
	}
	app := panel("app").SearchableTenantMenu(func(*filament.Context) (bool, error) { return true, nil }).TenantMenuItems(
		[]*actions.Action{actions.NewAction("terms").URL("/terms").Sort(2), actions.NewAction("hidden").URL("/hidden").Hidden(func(*filament.Context) (bool, error) { return true, nil }), actions.NewAction("help").URL("/help")},
		[]*actions.Action{actions.NewAction("settings").URL("/settings").Sort(func(*filament.Context) (int, error) { return -1, nil })},
	).TenantMenuItems(actions.NewAction("lock").URL("/lock").PostToURL(true))
	client := newClient(t, app, panel("domain").TenantDomain("{tenant:slug}.example.com")).ActingAs(&menuMember{tenantMember{ID: 7, Memberships: []int64{1, 2}}})
	fixtures := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), fixtures.Projects...); err != nil {
		t.Fatal(err)
	}
	type item struct {
		Key string `json:"key"`
	}
	keys := func(items []item) []string {
		result := make([]string, len(items))
		for index, item := range items {
			result[index] = item.Key
		}

		return result
	}
	for _, visit := range cases.Visits {
		menu := client.Get(visit.Path).AssertOK().AssertProp("panel.tenantMenu.searchable", true).AssertProp("panel.tenantMenu.groups.1.0.props.postToUrl", true).Prop[struct {
			Current map[string]string   `json:"current"`
			Tenants []map[string]string `json:"tenants"`
			Before  []item              `json:"before"`
			Groups  [][]item            `json:"groups"`
		}]("panel.tenantMenu")
		assertJSONEqual(t, menu.Current, map[string]string{"name": visit.Current})
		assertJSONEqual(t, menu.Tenants, []map[string]string{{"name": visit.Other, "url": visit.URL}})
		assertJSONEqual(t, keys(menu.Before), cases.Before)
		var groups [][]string
		for _, group := range menu.Groups {
			groups = append(groups, keys(group))
		}
		assertJSONEqual(t, groups, cases.Groups)
	}
	client.Get("/app/north/projects/11/history?tab=notes").AssertOK().AssertProp("panel.tenantMenu.tenants.0.url", "/app/south/projects/list")
	client.Get("http://north.example.com/domain/projects/11/history?tab=notes").AssertOK().AssertProp("panel.tenantMenu.tenants.0.url", "http://south.example.com/domain/projects/list")
	client.Get("http://south.example.com/domain/dashboard").AssertOK().AssertProp("panel.tenantMenu.tenants.0.url", "http://north.example.com/domain")
}

func TestTenantMenuSearchCountsOnlyOtherAccessibleTenants(t *testing.T) {
	panel := filament.NewPanel("app").CanAccessPanel[menuMember](true).Tenant[organization]().SearchableTenantMenu(false).WithoutSearchableTenantMenu().
		TenantSwitcher(func(ctx *filament.Context) (bool, error) { return !ctx.Request().URL.Query().Has("fixed"), nil }).
		TenantMenu(func(ctx *filament.Context) (bool, error) { return !ctx.Request().URL.Query().Has("hidden"), nil }).
		TenantMenuItems(actions.NewAction("help").URL("/help").Sort(-1))
	noSearch := filament.NewPanel("fixed").CanAccessPanel[menuMember](true).Tenant[organization]().
		SearchableTenantMenu(true).SearchableTenantMenu(false)
	client := newClient(t, panel, noSearch)
	var ids []int64
	for id := int64(1); id <= 11; id++ {
		if err := db.Table("organizations").Insert(client.Context(), db.Values{"id": id, "slug": fmt.Sprintf("team-%d", id)}); err != nil {
			t.Fatal(err)
		}
		ids = append(ids, id)
	}
	for _, count := range []int{1, 10, 11} {
		member := client.ActingAs(&menuMember{tenantMember{ID: 7, Memberships: ids[:count]}})
		member.Get("/app/1/dashboard").AssertOK().AssertProp("panel.tenantMenu.searchable", count == 11)
		member.Get("/fixed/1/dashboard").AssertOK().AssertProp("panel.tenantMenu.searchable", false)
		member.Get("/app/1/dashboard?fixed").AssertOK().AssertPropMissing("panel.tenantMenu.tenants.0").AssertProp("panel.tenantMenu.current.name", "1").AssertProp("panel.tenantMenu.groups.0.0.key", "help")
		member.Get("/app/1/dashboard?hidden").AssertOK().AssertPropMissing("panel.tenantMenu")
	}
}

func TestTenantMenuSortsBuiltInLinksWithinTheirGroupsAndHonorsReplacements(t *testing.T) {
	panel := func(id string) *filament.Panel {
		return filament.NewPanel(id).CanAccessPanel[tenantMember](true).Tenant[organization]().
			TenantProfile(func(page *filament.EditTenantProfile[organization]) { page.Name.Attribute("slug") }).
			TenantRegistration(func(page *filament.RegisterTenant[organization]) { page.Name.Attribute("slug") })
	}
	app := panel("app").TenantMenuItems(
		[]*actions.Action{filament.TenantProfileAction().Label("Settings").Sort(1), actions.NewAction("help").URL("/help")},
		[]*actions.Action{actions.NewAction("terms").URL("/terms"), filament.TenantRegistrationAction().Label("Add team").Sort(-1).Visible(func(ctx *filament.Context) (bool, error) {
			return !ctx.Request().URL.Query().Has("hide"), nil
		})},
	)
	custom := panel("custom").TenantMenuItems(
		[]*actions.Action{actions.NewAction("help").URL("/help"), actions.NewAction("register").URL("/join").Sort(-3)},
		[]*actions.Action{actions.NewAction("profile").URL("/edit").Sort(-2)},
	)
	denied := false
	grouped := panel("grouped").TenantMenuItems(
		[]*actions.Action{filament.TenantRegistrationAction().Label("Join"), actions.NewAction("help").URL("/help")},
		[]*actions.Action{filament.TenantProfileAction().Sort(1)},
	)
	for _, configured := range []*filament.Panel{grouped, custom} {
		configured.AuthorizeTenantCreationUsing(func(context.Context, *tenantMember) error { return auth.Allow(!denied) }).
			AuthorizeTenantUpdateUsing(func(*organization) auth.Ability[tenantMember] {
				return func(context.Context, *tenantMember) error { return auth.Allow(!denied) }
			})
	}
	client := newClient(t, app, custom, grouped)
	seedTenants(t, client)
	member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	member.Get("/app/1/dashboard").AssertOK().
		AssertProp("panel.tenantMenu.before.0.props.label", "Add team").
		AssertProp("panel.tenantMenu.before.0.props.url", "/app/new").
		AssertProp("panel.tenantMenu.groups.0.0.key", "help").
		AssertProp("panel.tenantMenu.groups.0.1.props.label", "Settings").
		AssertProp("panel.tenantMenu.groups.1.0.key", "terms")
	member.Get("/app/1/dashboard?hide").AssertOK().AssertPropMissing("panel.tenantMenu.before.0")
	member.Get("/grouped/1/dashboard").AssertOK().
		AssertProp("panel.tenantMenu.groups.0.1.props.label", "Join").
		AssertProp("panel.tenantMenu.groups.0.1.props.url", "/grouped/new").
		AssertProp("panel.tenantMenu.groups.1.0.props.url", "/grouped/1/profile")
	denied = true
	member.Get("/grouped/1/dashboard").AssertOK().AssertPropMissing("panel.tenantMenu.groups.0.1").AssertPropMissing("panel.tenantMenu.groups.1")
	member.Get("/custom/1/dashboard").AssertOK().
		AssertProp("panel.tenantMenu.before.0.props.url", "/join").
		AssertProp("panel.tenantMenu.before.1.props.url", "/edit").
		AssertPropMissing("panel.tenantMenu.groups.0.1").AssertPropMissing("panel.tenantMenu.groups.1")
	client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}}).Get("/app/1/dashboard").AssertOK().
		AssertPropMissing("panel.tenantMenu.before.0").
		AssertProp("panel.tenantMenu.groups.1.0.key", "register").
		AssertProp("panel.tenantMenu.groups.1.1.key", "terms")
}

func TestTenantMenuRejectsNonURLActionsAtStartup(t *testing.T) {
	for _, item := range []*actions.Action{actions.NewAction("submit").Submit(), actions.NewAction("modal").URL("/link").Modal(func(*filament.Modal) {})} {
		if err := startupError(filament.NewPanel("app").TenantMenuItems(item)); err == nil || !strings.Contains(err.Error(), "URL actions") {
			t.Fatalf("got %v, want a URL action error", err)
		}
	}
}
