package feature_test

import (
	"net/http"
	"testing"

	"app/database/factories"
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

func TestAPanelRunsItsMiddlewareOnEveryRoute(t *testing.T) {
	client := tests.New(t)

	// The app panel lets only logged-in users in.
	client.WithHeader("Accept", "application/json").Get("/app").AssertStatus(http.StatusUnauthorized)
	client.WithHeader("Accept", "application/json").Get("/app/dashboard").AssertStatus(http.StatusUnauthorized)

	user := client.Create(factories.User)

	client.ActingAs(&user).Get("/app/dashboard").AssertOK().AssertProp("page.schema", []any{})
}
