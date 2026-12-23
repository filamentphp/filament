package filament_test

import (
	"context"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/db"
)

type registeringMember struct {
	tenantMember
	Owned map[int64]bool
}

func (m *registeringMember) CanAccessTenant(_ context.Context, tenant *organization) (bool, error) {
	return m.Owned[tenant.ID], nil
}

func TestTenantRegistrationRequiresMembershipBeforeCommitAndUsesTheSavedTenant(t *testing.T) {
	allow := true
	panel := filament.NewPanel("app").CanAccessPanel[registeringMember](true).Tenant[organization]().TenantDomain("{tenant:slug}.example.com").
		AuthorizeTenantCreationUsing(func(context.Context, *registeringMember) error {
			if !allow {
				return auth.DenyWithStatus(409)
			}

			return nil
		}).
		TenantRegistration(func(page *filament.RegisterTenant[organization]) {
			page.Label("Create team").AuthorizeUsing(func(*filament.Context) error { return nil })
			page.Name.Attribute("slug")
			page.Persistence.AfterCreate(func(ctx *filament.Context, _ map[string]any, tenant *organization) error {
				if tenant.Slug == "north" {
					auth.User[registeringMember](ctx).Owned[tenant.ID] = true
				}

				return nil
			})
		})
	client := newClient(t, panel).WithoutRedirects().ActingAs(&registeringMember{tenantMember: tenantMember{ID: 7}, Owned: map[int64]bool{}})
	client.Get("/app").AssertRedirect("/app/new")
	endpoint := client.Get("/app/new").AssertOK().AssertProp("page.title", "Create team").AssertProp("page.simple", true).AssertPropMissing("panel.tenantMenu").AssertPropMissing("page.schema.0.schema.0.schema.0.props.logo").Prop[string]("page.methodsUrl")
	allow = false
	client.Get("/app").AssertNotFound()
	client.Get("/app/new").AssertStatus(409)
	client.PostJSON(endpoint, map[string]any{"name": "blocked"}).AssertStatus(409)
	allow = true
	client.PostJSON(endpoint, map[string]any{"name": "unowned"}).AssertForbidden()
	client.AssertDatabaseCount("organizations", 0)
	client.WithHeader("X-Inertia", "true").PostJSON(endpoint, map[string]any{"name": "north"}).AssertStatus(409).AssertHeader("X-Inertia-Location", "http://north.example.com/app")
	client.AssertDatabaseCount("organizations", 1)
}

func TestTenantProfileRechecksMembershipAndPolicyAcrossTabsAndAfterPageReplacement(t *testing.T) {
	locked := false
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		AuthorizeTenantUpdateUsing(func(tenant *organization) auth.Ability[tenantMember] {
			return func(context.Context, *tenantMember) error {
				if locked && tenant.ID == 1 {
					return auth.DenyAsNotFound()
				}

				return nil
			}
		}).
		TenantProfile(func(page *filament.EditTenantProfile[organization]) { page.Slug("old") }).
		TenantProfile(func(page *filament.EditTenantProfile[organization]) {
			page.Label("Team profile").Slug("settings").AuthorizeUsing(func(ctx *filament.Context) error { return auth.Allow(!ctx.Request().URL.Query().Has("restricted")) })
			page.Name.Attribute("slug")
		}).TenantMenuItems(filament.TenantProfileAction().Label("Edit team"))
	client := newClient(t, panel).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	client.Get("/app/north/old").AssertNotFound()
	client.Get("/app/north/settings?restricted").AssertForbidden()
	const path = "/app/north/settings?tab=details"
	north := client.Get(path).AssertOK().AssertProp("page.title", "Team profile").AssertProp("panel.tenantMenu.before.0.props.label", "Edit team").AssertProp("panel.tenantMenu.before.0.props.url", "/app/north/settings").AssertProp("page.schema.0.schema.0.props.state.name", "north").Prop[string]("page.methodsUrl")
	south := client.Get("/app/south/settings").AssertOK().Prop[string]("page.methodsUrl")
	data := map[string]any{"name": "changed"}
	client.PostJSON(strings.Replace(north, "north", "south", 1), data).AssertNotFound()
	revoked := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{2}})
	revoked.Get(path).AssertNotFound()
	revoked.PostJSON(north, data).AssertNotFound()
	locked = true
	client.Get(path).AssertNotFound()
	client.PostJSON(north, data).AssertNotFound()
	client.PostJSON(north, call("form", "submit", nil, nil)).AssertNotFound()
	client.Get("/app/north/dashboard").AssertOK().AssertPropMissing("panel.tenantMenu.before.0")
	client.PostJSON(south, data).AssertRedirect("/app/changed/settings")
	assertNotified(t, client, "/app/changed/settings", "success: Saved")
	client.AssertDatabaseHas("organizations", db.Values{"id": 1, "slug": "north"}).AssertDatabaseHas("organizations", db.Values{"id": 2, "slug": "changed"})
	locked = false
	client.PostJSON(north, map[string]any{"name": "renamed"}).AssertRedirect("/app/renamed/settings?tab=details")
	client.AssertDatabaseHas("organizations", db.Values{"id": 1, "slug": "renamed"})
}

func TestTenantHomeDistinguishesMissingAndRevokedDefaultsAndFallsBackToAnAccessibleProfile(t *testing.T) {
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().Pages().
		TenantRegistration(func(page *filament.RegisterTenant[organization]) { page.Name.Attribute("slug") }).
		TenantProfile(func(page *filament.EditTenantProfile[organization]) {
			page.Name.Attribute("slug")
			page.AuthorizeUsing(func(ctx *filament.Context) error { return auth.Allow(filament.Tenant[organization](ctx).ID == 1) })
		})
	client := newClient(t, panel).WithoutRedirects()
	seedTenants(t, client)
	client.ActingAs(&tenantMember{ID: 7}).Get("/app").AssertRedirect("/app/new")
	client.ActingAs(&tenantMember{ID: 7, Preferred: &organization{ID: 1}}).Get("/app").AssertNotFound()
	member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	member.Get("/app").AssertRedirect("/app/1/profile")
	member.Get("/app/1").AssertRedirect("/app/1/profile")
	member.Get("/app/2").AssertForbidden()
}

func TestTenantProfileUsesTheSavedDomainUnlessThePageRedirectsElsewhere(t *testing.T) {
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantDomain("{tenant:slug}.example.com").
		TenantProfile(func(page *filament.EditTenantProfile[organization]) {
			page.Name.Attribute("slug")
			page.RedirectURL(func(ctx *filament.Context) (string, error) {
				if ctx.Request().URL.Query().Has("done") {
					return "/done", nil
				}

				return "", nil
			})
		})
	client := newClient(t, panel).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	const host = "http://north.example.com"
	endpoint := client.Get(host + "/app/profile?tab=details").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON("http://south.example.com"+endpoint, map[string]any{"name": "wrong"}).AssertNotFound()
	client.WithHeader("X-Inertia", "true").PostJSON(host+endpoint, map[string]any{"name": "new-north"}).
		AssertStatus(409).AssertHeader("X-Inertia-Location", "http://new-north.example.com/app/profile?tab=details")
	endpoint = client.Get("http://new-north.example.com/app/profile?done").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON("http://new-north.example.com"+endpoint, map[string]any{"name": "final"}).AssertRedirect("/done")
}
