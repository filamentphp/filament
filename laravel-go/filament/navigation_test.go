package filament_test

import (
	"errors"
	"net/url"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"
)

func TestNavigationResolvesLinksAndBadgesForEachUserAndRechecksAccessAfterRevocation(t *testing.T) {
	staff := func(ctx *filament.Context) (bool, error) { return auth.User[projectAccess](ctx).Manager, nil }
	orders := map[string]int{"1": 7, "2": 0}
	var submitted int
	save := func(*filament.Context, map[string]any) error { submitted++; return nil }
	private := filament.NewPage("staff").AuthorizeAccess(func(ctx *filament.Context) error {
		if !auth.User[projectAccess](ctx).Manager {
			return auth.DenyAsNotFound()
		}

		return nil
	}).NavigationGroup("Staff").NavigationBadge(func(ctx *filament.Context) (int, error) {
		if !auth.User[projectAccess](ctx).Manager {
			t.Error("resolved a denied page's badge")
		}

		return 1, nil
	}).Content(filament.NewSchema(
		forms.NewForm("details").SubmitUsing(save),
		forms.NewForm("direct").SubmitDirectly(true).SubmitUsing(save),
	))
	panel := filament.NewPanel("shop").Pages(
		private,
		filament.NewPage("archive").RegisterNavigation(staff),
		filament.NewPage("orders").NavigationParentItem("manage").NavigationBadge(func(ctx *filament.Context) (int, error) {
			return orders[auth.ID(ctx)], nil
		}),
	).NavigationItems(
		filament.NewNavigationItem("Help").URL("/help").Visible(staff),
		filament.NewNavigationItem("Manage").Key("manage").ChildItems(filament.NewNavigationItem("Export").URL("/export").Sort(2)),
	)
	client := newClient(t, panel).WithoutRedirects()
	manager := client.ActingAs(&projectAccess{Tenant: 1, Manager: true})
	endpoint := manager.Get("/shop/staff").AssertOK().
		AssertProp("panel.navigation.0.items.0.label", "Help").
		AssertProp("panel.navigation.0.items.1.childItems.0.badge", "7").
		AssertProp("panel.navigation.0.items.2.label", "Archive").
		AssertProp("panel.navigation.1.items.0.active", true).Prop[string]("page.methodsUrl")
	manager.PostJSON(endpoint, call("details", "submit", nil, nil)).AssertOK()
	manager.WithHeader("X-Filament-Form", "direct").Post(endpoint, url.Values{}).AssertRedirect(endpoint)

	member := client.ActingAs(&projectAccess{Tenant: 2})
	member.Get("/shop").AssertRedirect("/shop/orders")
	member.Get("/shop/archive").AssertOK().AssertPropCount("panel.navigation", 1).
		AssertPropCount("panel.navigation.0.items", 1).AssertProp("panel.navigation.0.items.0.label", "Manage").
		AssertPropCount("panel.navigation.0.items.0.childItems", 2).
		AssertProp("panel.navigation.0.items.0.childItems.0.badge", "0")

	revoked := client.ActingAs(&projectAccess{Tenant: 1})
	revoked.Get(endpoint).AssertNotFound()
	revoked.PostJSON(endpoint, call("details", "submit", nil, nil)).AssertNotFound()
	revoked.PostJSON(endpoint, call("details", "filament:refresh", nil, nil)).AssertNotFound()
	revoked.WithHeader("X-Filament-Form", "direct").Post(endpoint, url.Values{}).AssertNotFound()
	if submitted != 2 {
		t.Fatalf("got %d submissions, want the 2 authorized submissions", submitted)
	}
}

func TestNavigationMergesChildrenBySlugAndLabelWithoutMarkingTheirParentCurrent(t *testing.T) {
	active := func(ctx *filament.Context) (bool, error) { return ctx.Request().URL.Path == "/shop/archive", nil }
	client := newClient(t, filament.NewPanel("shop").Pages(
		filament.NewPage("archive").RegisterNavigation(false),
		filament.NewPage("orders").NavigationLabel("Sales").NavigationIcon("orders").ActiveNavigationIcon("open"),
		filament.NewPage("returns").NavigationParentItem("Sales").NavigationSort(-3),
	).NavigationItems(
		filament.NewNavigationItem("Archive").URL("/shop/archive").ParentItem("orders").
			Icon("archive").ActiveIcon("current").ActiveWhen(active).Badge(0).
			BadgeColor(func(_ *filament.Context, badge string) (filament.Color, error) {
				if badge == "0" {
					return filament.ColorGray, nil
				}

				return filament.ColorWarning, nil
			}).BadgeTooltip(func(_ *filament.Context, badge string) (string, error) { return badge + " pending", nil }).
			ExtraAttributes(map[string]string{"class": "archive", "data-key": "old"}).
			MergeExtraAttributes(map[string]string{"class": "new", "data-key": "current"}),
		filament.NewNavigationItem("Empty").ChildItems(filament.NewNavigationItem("Hidden").URL("/hidden").Hidden(true).Visible(true)),
	))
	client.Get("/shop/archive").AssertOK().AssertPropCount("panel.navigation.0.items", 1).
		AssertProp("panel.navigation.0.items.0.active", false).AssertProp("panel.navigation.0.items.0.icon", "orders").
		AssertProp("panel.navigation.0.items.0.childItems.0.label", "Returns").
		AssertProp("panel.navigation.0.items.0.childItems.1", map[string]any{
			"label": "Archive", "key": "Archive", "custom": true, "url": "/shop/archive", "icon": "current", "active": true,
			"badge": "0", "badgeColor": "gray", "badgeTooltip": "0 pending",
			"extraAttributes": map[string]string{"class": "archive new", "data-key": "current"},
		})
	client.Get("/shop/orders").AssertOK().AssertProp("panel.navigation.0.items.0.icon", "open").
		AssertProp("panel.navigation.0.items.0.childItems.1.active", false).AssertProp("panel.navigation.0.items.0.childItems.1.icon", "archive")
}

func TestNavigationReplacesCallbacksAndOmitsBlankBadgesAndTheirDetails(t *testing.T) {
	unused := func(*filament.Context) (string, error) { return "", errors.New("obsolete setting") }
	panel := filament.NewPanel("shop").Pages(
		filament.NewPage("orders").RegisterNavigation(false).RegisterNavigation(true).
			NavigationParentItem(unused).WithoutNavigationParentItem().NavigationBadge(unused).WithoutNavigationBadge().
			NavigationBadgeTooltip(unused),
	).NavigationItems(
		filament.NewNavigationItem("Help").URL("/help").Key(unused).WithoutKey().Badge(" ").BadgeTooltip(unused),
		filament.NewNavigationItem("News").URL("/news").Badge(unused).BadgeColor(filament.ColorDanger).Badge("New"),
		filament.NewNavigationItem("Info").URL("/info").Badge(unused).WithoutBadge(),
	)
	client := newClient(t, panel)
	client.Get("/shop/orders").AssertOK().AssertProp("panel.navigation.0.items", []map[string]any{
		{"label": "Help", "key": "Help", "custom": true, "active": false, "url": "/help"},
		{"label": "News", "key": "News", "custom": true, "active": false, "url": "/news", "badge": "New"},
		{"label": "Info", "key": "Info", "custom": true, "active": false, "url": "/info"},
		{"label": "Orders", "active": true, "url": "/shop/orders"},
	})
}

func TestNavigationSkipsCustomLinksAndDeniedPagesAtHomeAndPreservesFailures(t *testing.T) {
	denial := auth.DenyWithStatus(409)
	denied := filament.NewPage("billing").AuthorizeAccess(denial)
	failure := errors.New("policy unavailable")
	broken := filament.NewPage("reports").AuthorizeAccess(denial).AuthorizeAccess(func(*filament.Context) error { return failure })
	help := filament.NewNavigationItem("Help").URL("/admin")
	client := newClient(t,
		filament.NewPanel("admin").Pages(denied, filament.NewPage("audit").AuthorizeAccess(denial).WithoutAuthorizeAccess().RegisterNavigation(false)).NavigationItems(help),
		filament.NewPanel("staff").Pages(denied).NavigationItems(help),
		filament.NewPanel("links").Pages().NavigationItems(help),
		filament.NewPanel("news").Pages(filament.NewPage("reports").RegisterNavigation(false).AuthorizeAccess(failure), filament.NewPage("latest")),
		filament.NewPanel("broken").Pages(broken, filament.NewPage("other")),
	).WithoutRedirects()
	client.Get("/news").AssertRedirect("/news/latest")
	client.Get("/news/latest").AssertOK()
	client.Get("/admin").AssertRedirect("/admin/audit")
	client.Get("/staff").AssertForbidden()
	client.Get("/links").AssertForbidden()
	client.Get("/staff/billing").AssertStatus(409).AssertError(denial)
	client.Get("/broken/reports").AssertInternalServerError().AssertError(failure)
	client.Get("/broken").AssertInternalServerError().AssertError(failure)
	if allowed, err := denied.CanAccess(client.Context()); allowed || err != nil {
		t.Fatalf("got %v, %v, want a denial without a failure", allowed, err)
	}
	if allowed, err := broken.CanAccess(client.Context()); allowed || !errors.Is(err, failure) {
		t.Fatalf("got %v, %v, want the policy failure", allowed, err)
	}
}

func TestNavigationBadgesUseTheVerifiedTenantAndGeneratedLinksKeepItsPath(t *testing.T) {
	projects := filament.NewPage("projects").NavigationBadge(func(ctx *filament.Context) (int, error) {
		query, err := ctx.NewQuery[tenantProject]()
		if err != nil {
			return 0, err
		}

		return query.Count(ctx)
	})
	client := newClient(t,
		filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
			ScopeModelToTenant[tenantProject]().Pages(projects),
		filament.NewPanel("staff").Pages(projects),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	for path, count := range map[string]string{"/app/north/projects": "2", "/app/south/projects": "1", "/staff/projects": "3"} {
		client.Get(path).AssertOK().AssertProp("panel.navigation.0.items.0.url", path).AssertProp("panel.navigation.0.items.0.badge", count)
	}
	client.Get("/app/west/projects").AssertNotFound()
}
