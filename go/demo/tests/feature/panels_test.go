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
			{"label": "Dashboard", "url": "/admin/dashboard", "isActive": true},
			{"label": "Settings", "url": "/admin/settings", "isActive": false},
		})
}

func TestTheAppPanelRequiresLogin(t *testing.T) {
	client := tests.New(t)

	client.WithHeader("Accept", "application/json").Get("/app/dashboard").AssertStatus(http.StatusUnauthorized)

	user := client.Create(factories.User)

	client.ActingAs(&user).Get("/app/dashboard").AssertOK()
}
