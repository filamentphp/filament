package feature_test

import (
	"net/url"
	"testing"

	"go.laravel.com/db"

	"app/tests"
)

func TestProductCorrectionsApplyADecimalPriceAndWholeStock(t *testing.T) {
	const page = "/admin/products"
	client := tests.New(t)
	client.Seed("admin")
	client.Post("/admin/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).AssertAuthenticated()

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

	correct("product.correctSuggestion", "modal", "suggestion", map[string]any{}, map[string]any{"price": 0.01, "stock": 0})
	client.AssertDatabaseHas("products", db.Values{"name": "Oak desk lamp", "price": 89, "stock": 24})
	timeline := client.Get(page).AssertOK()
	const source = "page.schema.0.schema.3.props.sources.0."
	correct("product.timeline", "applyProposal", "proposal", map[string]any{
		"scope": timeline.Prop[string](source + "props.scope"), "proposal": timeline.Prop[string](source + "entries.0.id"),
	}, nil)
	client.AssertDatabaseHas("products", db.Values{"name": "Oak desk lamp", "price": 0.01, "stock": 0})
}
