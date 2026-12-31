package filament_test

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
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

type themeModeCase struct {
	Name  string
	Panel struct {
		DarkMode         *bool
		DarkModeForced   bool
		ThemeSwitcher    *bool
		UserMenu         *bool
		DefaultThemeMode filament.ThemeMode
	}
	ThemeMode struct {
		Mode     filament.ThemeMode
		Switcher bool
	}
}

func themeModeCases(t *testing.T) []themeModeCase {
	t.Helper()
	data, err := os.ReadFile("../../conformance/theme-mode.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []themeModeCase
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}

	return cases
}

func configureThemeMode(panel *filament.Panel, test themeModeCase) *filament.Panel {
	if test.Panel.DarkMode != nil {
		panel.DarkMode(*test.Panel.DarkMode)
	}
	if test.Panel.ThemeSwitcher != nil {
		panel.ThemeSwitcher(*test.Panel.ThemeSwitcher)
	}
	if test.Panel.UserMenu != nil {
		panel.UserMenu(*test.Panel.UserMenu)
	}
	if test.Panel.DefaultThemeMode != "" {
		panel.DefaultThemeMode(test.Panel.DefaultThemeMode)
	}

	return panel.DarkModeForced(test.Panel.DarkModeForced)
}

var themeModeScript = regexp.MustCompile(`(?s)<script nonce="asset-nonce">.*\}\)\((\{.*?\})\)\s*</script>`)

func TestEachPanelAppliesItsAppearanceBeforeTheFirstPaint(t *testing.T) {
	cases := themeModeCases(t)
	packages := []laravel.Package{}
	for index, test := range cases {
		packages = append(packages, configureThemeMode(filament.NewPanel(fmt.Sprintf("case%d", index)), test))
	}
	base := t.TempDir()
	if err := os.MkdirAll(filepath.Join(base, "public"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(base, "public", "hot"), []byte("http://localhost:5173"), 0o600); err != nil {
		t.Fatal(err)
	}
	client := laraveltest.New(t, laravel.Options{
		Packages: packages,
		Views:    fstest.MapFS{"app.html": {Data: []byte(`<!DOCTYPE html><html><head>{{filamentVite "resources/js/app.tsx"}}</head><body>{{.Body}}</body></html>`)}},
		Routes: laravel.Routes{Web: func(route *routing.Router, _ *config.Config) {
			route.Get("/", func(*web.Request) *web.Response { return inertia.Render("Welcome") })
		}},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) {
			stack.Web.Append(web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
				return next(request.WithContext(vite.WithCSPNonce(request.Context(), "asset-nonce")))
			}), inertia.Middleware{})
		},
	}, laraveltest.Env(map[string]string{"APP_BASE_PATH": base, "DATABASE_URL": ""}))

	for index, test := range cases {
		panel := fmt.Sprintf("case%d", index)
		match := themeModeScript.FindStringSubmatch(client.Get("/" + panel + "/dashboard").AssertOK().Body)
		if match == nil {
			t.Fatalf("%s: no appearance script", test.Name)
		}
		var got map[string]any
		if err := json.Unmarshal([]byte(match[1]), &got); err != nil {
			t.Fatal(err)
		}
		assertJSONEqual(t, got, map[string]any{"panel": panel, "mode": test.ThemeMode.Mode, "switcher": test.ThemeMode.Switcher})
	}
	if body := client.Get("/").AssertOK().Body; themeModeScript.MatchString(body) {
		t.Fatalf("an application page has the appearance script: %s", body)
	}
}

func TestTheUserMenuOffersTheThemeSwitcherOnlyForAChoice(t *testing.T) {
	cases := themeModeCases(t)
	packages := []laravel.Package{}
	for index, test := range cases {
		packages = append(packages, configureThemeMode(loginPanel(fmt.Sprintf("case%d", index)).CanAccessPanel(true), test))
	}
	client := newClient(t, packages...)
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)

	for index, test := range cases {
		response := member.Get(fmt.Sprintf("/case%d/dashboard", index)).AssertOK()
		if !test.ThemeMode.Switcher {
			if test.Panel.UserMenu == nil {
				response.AssertPropMissing("panel.userMenu.themeSwitcher")
			}

			continue
		}
		assertJSONEqual(t, response.Prop[map[string]any]("panel.userMenu.themeSwitcher"), map[string]any{"defaultThemeMode": test.ThemeMode.Mode})
	}
}
