package filament_test

import (
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"testing/fstest"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/laraveltest"
	"go.laravel.com/routing"
	"go.laravel.com/vite"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
)

func assetClient(t *testing.T, hot bool) *laraveltest.Client {
	t.Helper()

	base := t.TempDir()
	public := filepath.Join(base, "public")
	if err := os.MkdirAll(filepath.Join(public, "build"), 0o755); err != nil {
		t.Fatal(err)
	}
	if hot {
		if err := os.WriteFile(filepath.Join(public, "hot"), []byte("http://localhost:5173"), 0o600); err != nil {
			t.Fatal(err)
		}
	} else {
		manifest := `{
			"resources/css/admin.css": {"file": "assets/admin.css", "isEntry": true, "integrity": "sha384-theme"},
			"resources/js/console.tsx": {"file": "assets/app.js", "isEntry": true, "integrity": "sha384-app"},
			"node_modules/@filament-hq/ui/react/pages/page.tsx": {"file": "assets/page.js", "isEntry": true}
		}`
		if err := os.WriteFile(filepath.Join(public, "build", "manifest.json"), []byte(manifest), 0o600); err != nil {
			t.Fatal(err)
		}
	}

	return laraveltest.New(t, laravel.Options{
		Packages: []laravel.Package{
			filament.NewPanel("default"),
			filament.NewPanel("admin").ViteTheme("resources/css/admin.css"),
		},
		Views: fstest.MapFS{"app.html": {Data: []byte(`<!DOCTYPE html><html><head>{{filamentVite "resources/js/console.tsx" "resources/css/app.css" "resources/css/app.css"}}{{.Head}}</head><body>{{.Body}}</body></html>`)}},
		Routes: laravel.Routes{Web: func(route *routing.Router, _ *config.Config) {
			route.Get("/", func(*web.Request) *web.Response { return inertia.Render("Welcome") })
		}},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) {
			stack.Web.Append(web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
				return next(request.WithContext(vite.WithCSPNonce(request.Context(), "asset-nonce")))
			}), inertia.Middleware{})
		},
	}, laraveltest.Env(map[string]string{"APP_BASE_PATH": base, "APP_DEBUG": "true", "DATABASE_URL": "", "ASSET_URL": "https://cdn.example.test"}))
}

func TestTheHelperKeepsHotPanelAndApplicationEntriesIsolatedAndOrdered(t *testing.T) {
	client := assetClient(t, true)

	for _, test := range []struct{ path, theme string }{
		{"/default/dashboard", "node_modules/@filament-hq/ui/core/theme.css"},
		{"/admin/dashboard", "resources/css/admin.css"},
		{"/", "resources/css/app.css"},
	} {
		html := client.Get(test.path).AssertOK().Body
		for _, entry := range []string{"/@react-refresh", "/@vite/client", "/" + test.theme} {
			if count := strings.Count(html, "http://localhost:5173"+entry); count != 1 {
				t.Fatalf("%s has %d copies of %s, want 1: %s", test.path, count, entry, html)
			}
		}
		refresh := strings.Index(html, "/@react-refresh")
		style := strings.Index(html, test.theme)
		entry := strings.Index(html, "resources/js/console.tsx")
		if refresh >= style || style >= entry {
			t.Fatalf("%s has assets out of order: %s", test.path, html)
		}
		if test.path == "/" {
			if strings.Contains(html, "@filament-hq") || strings.Contains(html, "resources/css/admin.css") {
				t.Fatalf("application page includes panel assets: %s", html)
			}
		} else if strings.Contains(html, "resources/css/app.css") || entry >= strings.Index(html, "node_modules/@filament-hq/ui/react/pages/page.tsx") {
			t.Fatalf("panel page has incorrect assets: %s", html)
		}
		if !strings.Contains(html, `nonce="asset-nonce"`) || !strings.Contains(html, "laravel:reload") {
			t.Fatalf("native CSP or backend reload support is missing: %s", html)
		}
	}
}

func TestTheHelperUsesManifestAssetsAndIntegrityWithoutDevelopmentScripts(t *testing.T) {
	html := assetClient(t, false).Get("/admin/dashboard").AssertStatus(http.StatusOK).Body
	for _, expected := range []string{"https://cdn.example.test/build/assets/admin.css", "https://cdn.example.test/build/assets/app.js", "https://cdn.example.test/build/assets/page.js", `integrity="sha384-theme"`, `integrity="sha384-app"`, `nonce="asset-nonce"`} {
		if !strings.Contains(html, expected) {
			t.Fatalf("missing %s: %s", expected, html)
		}
	}
	for _, excluded := range []string{"@react-refresh", "@vite/client", "laravel:reload", "/build/assets/default.css", "/build/assets/app.css"} {
		if strings.Contains(html, excluded) {
			t.Fatalf("unexpected %s: %s", excluded, html)
		}
	}
}
