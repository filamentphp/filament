package feature_test

import (
	"net/http"
	"testing"

	"app/database/factories"
	"app/tests"
)

func TestTheAdminPanelListsItsPages(t *testing.T) {
	client := tests.New(t)

	client.Get("/admin/dashboard").
		AssertOK().
		AssertProp("panel.brandName", "Admin").
		AssertProp("panel.navigation", []map[string]any{
			{"label": "Dashboard", "url": "/admin/dashboard", "active": true},
			{"label": "Settings", "url": "/admin/settings", "active": false},
			{"label": "Teams", "url": "/admin/teams", "active": false},
		})
}

func TestTheAppPanelRequiresLogin(t *testing.T) {
	client := tests.New(t)

	client.WithHeader("Accept", "application/json").Get("/app/dashboard").AssertStatus(http.StatusUnauthorized)
	request := map[string]any{"component": "post", "method": "submit", "state": map[string]any{"headline": "Not authorized"}}
	client.PostJSON("/app/posts", request).AssertUnauthorized().AssertJSONPath("message", "Unauthenticated.")

	user := client.Create(factories.User)

	client.ActingAs(&user).Get("/app/dashboard").AssertOK()
	client.PostJSON("/app/posts", request).AssertUnauthorized().AssertJSONPath("message", "Unauthenticated.")
	client.AssertDatabaseCount("posts", 0)
}

func TestComponentMethodsAreNotInertiaVisits(t *testing.T) {
	client := tests.New(t)
	client.WithHeader("X-Inertia", "true").PostJSON("/admin/settings", map[string]any{}).
		AssertStatus(http.StatusBadRequest).
		AssertJSONPath("message", "Component methods must be called with JSON, not an Inertia visit.")
}
