package filamentlaravel_test

import (
	"net/http"
	"testing"

	"go.laravel.com/web"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

func TestAPanelRedirectsToItsFirstPage(t *testing.T) {
	client := newClient(t, filamentlaravel.NewPanel("admin").Pages(filamentlaravel.NewPage("posts"), filamentlaravel.NewPage("users")))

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
			client := newClient(t, filamentlaravel.NewPanel("admin").Path(path).Pages(filamentlaravel.NewPage("posts")))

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
	client := newClient(t, filamentlaravel.NewPanel("admin").
		BrandName("Acme").
		Pages(filamentlaravel.NewPage("dashboard").Title("Dashboard"), filamentlaravel.NewPage("settings")))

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
	client := newClient(t, filamentlaravel.NewPanel("admin"))

	client.Get("/admin/dashboard").AssertOK().AssertProp("panel.brandName", "admin").AssertProp("page.title", "Dashboard")
}

func TestAPanelPagePassesItsThemeToTheRootView(t *testing.T) {
	client := newClient(t,
		filamentlaravel.NewPanel("admin"),
		filamentlaravel.NewPanel("app").ViteTheme("resources/css/filament/app/theme.css"),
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
	client := newPage(t, filamentlaravel.NewForm("form"))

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
	binding := filamentlaravel.NewBinding[routedRecord]().RecordUsing(func(ctx *filamentlaravel.Context) (*routedRecord, error) {
		query, err := ctx.Request().Query[routedPageQuery]()
		return &routedRecord{ID: query.Record}, err
	})
	client := newClient(t, filamentlaravel.NewPanel("admin").Path("staff").Pages(filamentlaravel.NewPage("edit").Schema([]filamentlaravel.Component{
		filamentlaravel.NewForm("form").Binding(binding).Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("title"),
			filamentlaravel.NewText("").Content(func(ctx *filamentlaravel.Context) (string, error) {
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

	client := newClient(t, filamentlaravel.NewPanel("admin").
		Middleware(requireKey).
		Pages(filamentlaravel.NewPage("edit").Schema([]filamentlaravel.Component{filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{filamentlaravel.NewSelect("status").Live(true)})})))

	options := map[string]any{"component": "form", "method": "afterStateUpdated", "updated": []string{"status"}}

	client.Get("/admin").AssertForbidden()
	client.Get(editPage).AssertForbidden()
	client.PostJSON(methodsURL, options).AssertForbidden()

	allowed := client.WithHeader("X-Key", "secret")
	allowed.WithoutRedirects().Get("/admin").AssertRedirect(editPage)
	allowed.Get(editPage).AssertOK()
	allowed.PostJSON(methodsURL, options).AssertOK()
}
