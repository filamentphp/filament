package feature_test

import (
	"net/url"
	"testing"

	"go.laravel.com/db"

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
	client.Get(destination).AssertOK().AssertProp("page.schema.1.props.heading", "Felt desk mat")
	client.Get("/admin/products?product=missing").AssertNotFound()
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
	const source = "page.schema.1.schema.3.props.sources.0."
	correct("product.timeline", "applyApproval", "approval", map[string]any{
		"id": timeline.Prop[string](source + "entries.0.id"),
	}, nil)
	client.AssertDatabaseHas("products", db.Values{"name": "Oak desk lamp", "price": 0.01, "stock": 0})
}
