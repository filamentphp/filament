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

	client.Get("/admin/dashboard").
		AssertOK().
		AssertProp("panel.brandName", "Admin").
		AssertProp("panel.navigation", []map[string]any{
			{"label": "Dashboard", "url": "/admin/dashboard", "isActive": true},
			{"label": "Settings", "url": "/admin/settings", "isActive": false},
		}).
		AssertProp("page.title", "Dashboard").
		AssertProp("page.schema", []map[string]any{{
			"type": "section",
			"props": map[string]any{
				"heading":     "Welcome",
				"description": "This page is a schema the Go backend sends.",
			},
			"schema": []map[string]any{
				{"type": "text", "props": map[string]any{"content": "Add pages to a panel with WithPages, and content to a page with WithSchema."}},
			},
		}})
}

func TestAPanelWithoutPagesHasAnEmptyDashboard(t *testing.T) {
	client := tests.New(t)

	client.Get("/app/dashboard").AssertOK().AssertProp("page.schema", []any{})
}
