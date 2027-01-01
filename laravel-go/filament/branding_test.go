package filament_test

import (
	"encoding/json"
	"fmt"
	"maps"
	"os"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/inertia"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
)

type brandingCase struct {
	Name  string
	Panel struct {
		BrandName         string
		BrandLogo         *string
		DarkModeBrandLogo *string
		Favicon           *string
	}
	Branding map[string]any
}

func TestEachPanelSendsItsBrandNameLogosAndFavicon(t *testing.T) {
	data, err := os.ReadFile("../../conformance/branding.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []brandingCase
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	packages := []laravel.Package{}
	for index, test := range cases {
		panel := filament.NewPanel(fmt.Sprintf("brand%d", index)).BrandName(test.Panel.BrandName)
		if test.Panel.BrandLogo != nil {
			panel.BrandLogo(*test.Panel.BrandLogo)
		}
		if test.Panel.DarkModeBrandLogo != nil {
			panel.DarkModeBrandLogo(*test.Panel.DarkModeBrandLogo)
		}
		if test.Panel.Favicon != nil {
			panel.Favicon(*test.Panel.Favicon)
		}
		packages = append(packages, panel)
	}
	client := newClient(t, packages...)

	for index, test := range cases {
		panel := client.Get(fmt.Sprintf("/brand%d/dashboard", index)).AssertOK().Prop[map[string]any]("panel")
		got := maps.Collect(func(yield func(string, any) bool) {
			for _, key := range []string{"brandName", "brandLogo", "darkModeBrandLogo", "favicon"} {
				if value, ok := panel[key]; ok && !yield(key, value) {
					return
				}
			}
		})
		if !maps.Equal(got, test.Branding) {
			t.Errorf("%s: got %v, want %v", test.Name, got, test.Branding)
		}
	}
}

func TestBrandingCallbacksResolveDuringEachRequestAndPanelsKeepTheirOwn(t *testing.T) {
	brand := "North"
	staff := filament.NewPanel("staff").
		BrandName(func(*filament.Context) (string, error) { return brand + " Staff", nil }).
		BrandLogo(func(*filament.Context) (string, error) { return "/images/" + strings.ToLower(brand) + ".svg", nil }).
		Favicon("/images/staff.png")
	customers := filament.NewPanel("customers").
		BrandName("Customers").
		DarkModeBrandLogo("/images/customers-dark.svg")
	client := newClient(t, staff, customers, webRoutes(func(route *routing.Router) {
		route.Get("/welcome", func(*web.Request) *web.Response { return inertia.Render("Welcome") })
	}))

	client.Get("/staff/dashboard").AssertOK().
		AssertProp("panel.brandName", "North Staff").
		AssertProp("panel.brandLogo", "/images/north.svg").
		AssertProp("panel.favicon", "/images/staff.png").
		AssertPropMissing("panel.darkModeBrandLogo")
	client.Get("/customers/dashboard").AssertOK().
		AssertProp("panel.brandName", "Customers").
		AssertProp("panel.darkModeBrandLogo", "/images/customers-dark.svg").
		AssertPropMissing("panel.brandLogo").
		AssertPropMissing("panel.favicon")
	client.Get("/welcome").AssertOK().AssertPropMissing("panel")

	brand = "South"
	client.Get("/staff/dashboard").AssertOK().
		AssertProp("panel.brandName", "South Staff").
		AssertProp("panel.brandLogo", "/images/south.svg")
}

func TestABlankBrandNameFallsBackToTheAppName(t *testing.T) {
	client := newClient(t, filament.NewPanel("staff").BrandName(func(*filament.Context) (string, error) { return " ", nil }))

	client.Get("/staff/dashboard").AssertOK().AssertProp("panel.brandName", "Laravel")
}
