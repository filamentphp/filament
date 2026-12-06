package filament_test

import (
	"net/http"
	"testing"

	"go.laravel.com/web"

	"github.com/filamentphp/filament-go"
)

func TestAPanelRedirectsToItsFirstPage(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").WithPages(filament.NewPage("posts"), filament.NewPage("users")))

	client.WithoutRedirects().Get("/admin").AssertRedirect("/admin/posts")
	client.Get("/admin/users").AssertOK()
}

func TestAPanelPathIsNormalized(t *testing.T) {
	for path, want := range map[string]string{
		"":         "/",
		"/":        "/",
		"//":       "/",
		"app":      "/app",
		"/app/":    "/app",
		"team/app": "/team/app",
	} {
		t.Run(path, func(t *testing.T) {
			client := newClient(t, filament.NewPanel("admin").WithPath(path).WithPages(filament.NewPage("posts")))

			url := want + "/posts"
			if want == "/" {
				url = "/posts"
			}

			client.WithoutRedirects().Get(want).AssertRedirect(url)
			client.Get(url).
				AssertOK().
				AssertProp("panel.path", want).
				AssertProp("panel.navigation.0.url", url)
		})
	}
}

func TestAPanelPageSendsThePanelAndItsNavigation(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").
		WithBrandName("Acme").
		WithPages(filament.NewPage("dashboard").WithTitle("Dashboard"), filament.NewPage("settings")))

	client.Get("/admin/settings").
		AssertOK().
		AssertInertia("filament/Page").
		AssertProp("panel", map[string]any{
			"id":        "admin",
			"path":      "/admin",
			"brandName": "Acme",
			"navigation": []map[string]any{
				{"label": "Dashboard", "url": "/admin/dashboard", "isActive": false},
				{"label": "settings", "url": "/admin/settings", "isActive": true},
			},
		}).
		AssertProp("page", map[string]any{"title": "settings", "methodsUrl": "/admin/settings/methods", "schema": []any{}})
}

func TestANewPanelHasADashboard(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin"))

	client.Get("/admin/dashboard").AssertOK().AssertProp("panel.brandName", "admin").AssertProp("page.title", "Dashboard")
}

func TestAPanelPagePassesItsThemeToTheRootView(t *testing.T) {
	client := newClient(t,
		filament.NewPanel("admin"),
		filament.NewPanel("app").WithViteTheme("resources/css/filament/app/theme.css"),
	)

	client.Get("/admin/dashboard").
		AssertOK().
		AssertSee(`data-theme="node_modules/@filament-hq/ui/core/theme.css"`).
		AssertSee(`data-page-component="node_modules/@filament-hq/ui/react/pages/page.tsx"`)

	client.Get("/app/dashboard").
		AssertOK().
		AssertSee(`data-theme="resources/css/filament/app/theme.css"`).
		AssertSee(`data-page-component="node_modules/@filament-hq/ui/react/pages/page.tsx"`)
}

func TestAPanelNamesItsRoutes(t *testing.T) {
	client := newPage(t, filament.NewForm("form"))

	for name, want := range map[string]string{
		"filament.admin":                       "/admin",
		"filament.admin.pages.edit":            editPage,
		"filament.admin.pages.edit.forms.form": formAction,
		"filament.admin.pages.edit.methods":    methodsURL,
	} {
		if url := client.Route(name); url != want && url != "http://localhost"+want {
			t.Errorf("route %q is %q, want %q", name, url, want)
		}
	}
}

func TestAPanelRunsItsMiddlewareOnEveryRoute(t *testing.T) {
	requireKey := web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		if r.Header.Get("X-Key") != "secret" {
			return web.Abort(http.StatusForbidden)
		}

		return next(r)
	})

	client := newClient(t, filament.NewPanel("admin").
		WithMiddleware(requireKey).
		WithPages(filament.NewPage("edit").WithSchema(filament.NewForm("form").WithSchema(filament.NewSelect("status").Live()))))

	options := map[string]any{"component": "form.status", "method": "afterStateUpdated", "updated": []string{"status"}}

	client.Get("/admin").AssertForbidden()
	client.Get(editPage).AssertForbidden()
	client.PostJSON(formAction, map[string]any{}).AssertForbidden()
	client.PostJSON(methodsURL, options).AssertForbidden()

	allowed := client.WithHeader("X-Key", "secret")
	allowed.WithoutRedirects().Get("/admin").AssertRedirect(editPage)
	allowed.Get(editPage).AssertOK()
	allowed.From(editPage).PostJSON(formAction, map[string]any{}).AssertRedirectBack()
	allowed.PostJSON(methodsURL, options).AssertOK()
}
