package feature_test

import (
	"testing"

	"app/tests"
)

func TestAPanelRedirectsToItsFirstPage(t *testing.T) {
	client := tests.New(t)

	client.Get("/admin").AssertRedirect("/admin/dashboard")
}

func TestAPanelPageSendsItsNavigationAndSchema(t *testing.T) {
	client := tests.New(t)

	client.Get("/admin/settings").
		AssertOK().
		AssertProp("panel.brandName", "Admin").
		AssertProp("panel.navigation", []map[string]any{
			{"label": "Dashboard", "url": "/admin/dashboard", "isActive": false},
			{"label": "Settings", "url": "/admin/settings", "isActive": true},
		}).
		AssertProp("page.title", "Settings").
		AssertProp("page.schema", []map[string]any{{
			"type":  "section",
			"props": map[string]any{"heading": "General"},
			"schema": []map[string]any{
				{"type": "text", "props": map[string]any{"content": "Settings will appear here."}},
			},
		}})
}

func TestAPanelWithoutPagesHasAnEmptyDashboard(t *testing.T) {
	client := tests.New(t)

	client.Get("/app/dashboard").AssertOK().AssertProp("page.schema", []any{})
}
