package feature_test

import (
	"net/url"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"app/tests"
)

func TestGlobalSearchOpensTheSelectedProduct(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin")
	client.Post("/admin/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()
	client.Get("/admin/products").AssertOK().AssertProp("panel.globalSearch.keyBindings", []string{"command+k", "ctrl+k"})
	search := client.PostJSON("/admin/products", map[string]any{
		"component": "filament:globalSearch", "method": "getResults", "arguments": map[string]any{"search": "desk"},
	}).AssertOK().AssertJSONPath("result.0.resource", "products").
		AssertJSONPath("result.0.results.0.title", "Oak desk lamp").
		AssertJSONPath("result.0.results.0.details.0.value", "24").
		AssertJSONPath("result.0.results.1.title", "Felt desk mat").
		AssertJSONPath("result.0.results.1.details.0.value", "0")
	destination := search.JSON[struct {
		Result []struct {
			Results []struct {
				URL string `json:"url"`
			} `json:"results"`
		} `json:"result"`
	}]().Result[0].Results[1].URL
	client.Get(destination).AssertOK().AssertProp("page.schema.2.props.heading", "Felt desk mat")
	client.Get("/admin/products?product=missing").AssertNotFound()
}

func TestProductImportsRequirePriceManagementAndMatchByName(t *testing.T) {
	const page, action = "/admin/products", "products.headerActions.import"
	client := tests.New(t, laraveltest.FakeDisk("local"))
	client.Seed("admin")
	upload := func() *webtest.Response {
		return client.WithHeader("X-Filament-Upload", "upload").Upload(page, url.Values{"component": {action}}, webtest.File{
			Field: "file", Name: "products.csv", Content: []byte("Product,Price (£),In stock\nOak desk lamp,25.99,0\nDesk lamp,29.95,12\nInvalid,0,1\n"),
		})
	}
	client.Post("/admin/login", url.Values{"email": {"colleague@example.com"}, "password": {"password"}}).AssertAuthenticated()
	upload().AssertNotFound()
	client.Post("/admin/logout", nil).AssertGuest()
	client.Post("/admin/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()
	file := upload().AssertCreated().JSON[filament.UploadFile]()
	state := map[string]any{
		"file":           map[string]any{"reference": file.Reference, "name": "products.csv"},
		"columnMap.name": "Product", "columnMap.price": "Price (£)", "columnMap.stock": "In stock",
	}
	client.PostJSON(page, map[string]any{
		"component": action, "method": "applySurface", "table": map[string]any{"component": "products"},
		"arguments": map[string]any{
			"surface": "modal", "key": "modal",
			"request": map[string]any{"component": "form", "method": "submit", "arguments": map[string]any{}, "state": state},
		},
	}).AssertOK().AssertJSONPath("result.outcome", "accepted")
	client.AssertDatabaseHas("products", db.Values{"name": "Oak desk lamp", "price": 25.99, "stock": 0})
	client.AssertDatabaseHas("products", db.Values{"name": "Desk lamp", "price": 29.95, "stock": 12})
	client.AssertDatabaseMissing("products", db.Values{"name": "Invalid"})
}

func TestProductCorrectionsApplyADecimalPriceAndWholeStock(t *testing.T) {
	const page = "/admin/products"
	client := tests.New(t)
	client.Seed("admin")
	client.Post("/admin/login", url.Values{"email": {"colleague@example.com"}, "password": {"password"}}).AssertAuthenticated()

	correct := func(component, surface, form string, mount, state map[string]any) {
		t.Helper()
		opened := client.PostJSON(page, map[string]any{
			"component": component, "method": "prepareSurface",
			"arguments": map[string]any{"surface": surface, "mount": mount},
		}).AssertOK().JSON[struct {
			Result struct {
				Schema []struct {
					Props struct {
						State        map[string]any `json:"state"`
						EditBaseline string         `json:"editBaseline"`
					} `json:"props"`
				} `json:"schema"`
			} `json:"result"`
		}]().Result.Schema[0].Props
		if state == nil {
			state = opened.State
		}
		client.PostJSON(page, map[string]any{
			"component": component, "method": "applySurface",
			"arguments": map[string]any{
				"surface": surface, "key": surface, "mount": mount,
				"request": map[string]any{
					"component": form, "method": "submit", "state": state,
					"arguments": map[string]any{}, "editBaseline": opened.EditBaseline,
				},
			},
		}).AssertOK().AssertJSONMissingPath("result.errors")
	}

	correct("product.correct", "modal", "form", map[string]any{}, map[string]any{"price": 0.01, "stock": 0})
	client.AssertDatabaseHas("products", db.Values{"name": "Oak desk lamp", "price": 89, "stock": 24})
	client.Post("/admin/logout", nil).AssertGuest()
	client.Post("/admin/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()
	timeline := client.Get(page).AssertOK()
	const source = "page.schema.2.schema.3.props.sources.0."
	correct("product.timeline", "applyApproval", "approval", map[string]any{
		"id": timeline.Prop[string](source + "entries.0.id"),
	}, nil)
	client.AssertDatabaseHas("products", db.Values{"name": "Oak desk lamp", "price": 0.01, "stock": 0})
}
