package filament_test

import (
	"net/http"
	"testing"

	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
)

func TestAPanelRedirectsToItsFirstPage(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("posts"), filament.NewPage("users")))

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
			client := newClient(t, filament.NewPanel("admin").Path(path).Pages(filament.NewPage("posts")))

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
		BrandName("Acme").
		Pages(filament.NewPage("dashboard").Title("Dashboard"), filament.NewPage("settings")))

	client.Get("/admin/settings").
		AssertOK().
		AssertInertia("filament/Page").
		AssertProp("panel", map[string]any{
			"id":        "admin",
			"path":      "/admin",
			"brandName": "Acme",
			"navigation": []map[string]any{
				{"label": "Dashboard", "url": "/admin/dashboard", "active": false},
				{"label": "settings", "url": "/admin/settings", "active": true},
			},
		}).
		AssertProp("page", map[string]any{"title": "settings", "methodsUrl": "/admin/settings", "schema": []any{}})
}

func TestANewPanelHasADashboard(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin"))

	client.Get("/admin/dashboard").AssertOK().AssertProp("panel.brandName", "admin").AssertProp("page.title", "Dashboard")
}

func TestAPanelPagePassesItsThemeToTheRootView(t *testing.T) {
	client := newClient(t,
		filament.NewPanel("admin"),
		filament.NewPanel("app").ViteTheme("resources/css/filament/app/theme.css"),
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
		"filament.admin":                    "/admin",
		"filament.admin.pages.edit":         editPage,
		"filament.admin.pages.edit.methods": methodsURL,
	} {
		if url := client.Route(name); url != want && url != "http://localhost"+want {
			t.Errorf("route %q is %q, want %q", name, url, want)
		}
	}
}

type routedRecord struct {
	ID string
}

type routedPageQuery struct {
	Record string `json:"record"`
}

func TestAPanelPreservesPageQueryInputsForMethodRecordResolution(t *testing.T) {
	binding := filament.NewBinding[routedRecord]().RecordUsing(func(ctx *filament.Context) (*routedRecord, error) {
		query, err := ctx.Request().Query[routedPageQuery]()
		return &routedRecord{ID: query.Record}, err
	})
	client := newClient(t, filament.NewPanel("admin").Path("staff").Pages(filament.NewPage("edit").Schema([]filament.Component{
		filament.NewForm("form").Binding(binding).Schema([]filament.Component{
			filament.NewTextInput("title"),
			filament.NewText("").Content(func(ctx *filament.Context) (string, error) {
				record, err := ctx.Record[routedRecord]()
				if err != nil {
					return "", err
				}
				return record.ID, nil
			}),
		}),
	})))
	url := "/staff/edit?record=project%2F42&filters%5B%5D=open&filters%5B%5D=mine"
	client.Get(url).AssertOK().AssertProp("page.methodsUrl", url).AssertProp("page.schema.0.schema.1.props.content", "project/42")
	client.PostJSON(url, map[string]any{
		"component": "form", "method": "submit", "state": map[string]any{"title": "Changed", "record": "forged"},
		"arguments": map[string]any{"record": "forged"},
	}).AssertOK().AssertJSONPath("submitted.schema.1.props.content", "project/42")
}

func TestAPanelRunsItsMiddlewareOnEveryRoute(t *testing.T) {
	requireKey := web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		if r.Header.Get("X-Key") != "secret" {
			return web.Abort(http.StatusForbidden)
		}

		return next(r)
	})

	client := newClient(t, filament.NewPanel("admin").
		Middleware(requireKey).
		Pages(filament.NewPage("edit").Schema([]filament.Component{filament.NewForm("form").Schema([]filament.Component{filament.NewSelect("status").Live(true)})})))

	options := map[string]any{"component": "form", "method": "afterStateUpdated", "updated": []string{"status"}}

	client.Get("/admin").AssertForbidden()
	client.Get(editPage).AssertForbidden()
	client.PostJSON(methodsURL, options).AssertForbidden()

	allowed := client.WithHeader("X-Key", "secret")
	allowed.WithoutRedirects().Get("/admin").AssertRedirect(editPage)
	allowed.Get(editPage).AssertOK()
	allowed.PostJSON(methodsURL, options).AssertOK()
}
