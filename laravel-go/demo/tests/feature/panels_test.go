package feature_test

import (
	"net/http"
	"testing"

	"app/database/factories"
	"app/tests"
)

func TestTheAdminPanelListsItsPages(t *testing.T) {
	client := tests.AsAdmin(t)

	client.Get("/admin/dashboard").
		AssertOK().
		AssertProp("panel.brandName", "Admin").
		AssertProp("panel.sidebarCollapsibleOnDesktop", true).
		AssertProp("panel.navigation", []map[string]any{
			{"items": []map[string]any{
				{"label": "Dashboard", "url": "/admin/dashboard", "icon": "heroicon-home", "active": true},
				{"label": "Teams", "url": "/admin/teams", "icon": "heroicon-o-users", "active": false},
				{"label": "Projects", "url": "/admin/projects", "icon": "heroicon-o-folder", "active": false},
				{"label": "Discussions", "url": "/admin/discussions", "icon": "heroicon-o-chat-bubble-left-right", "active": false},
				{"label": "Collaboration center", "url": "/admin/collaboration-center", "icon": "heroicon-o-inbox", "active": false},
				{"label": "Products", "url": "/admin/products", "icon": "heroicon-o-shopping-bag", "active": false},
				{"label": "Inbox", "url": "/admin/inbox", "icon": "heroicon-o-inbox-stack", "active": false},
				{"label": "Invoices", "url": "/admin/invoices", "active": false},
			}},
			{"label": "Components", "icon": "heroicon-o-rectangle-stack", "collapsed": true, "items": []map[string]any{
				{"label": "Sections", "url": "/admin/sections", "active": false},
				{"label": "Callouts", "url": "/admin/callouts", "active": false},
				{"label": "Empty states", "url": "/admin/empty-states", "active": false},
				{"label": "Icons", "url": "/admin/icons", "active": false},
				{"label": "Images", "url": "/admin/images", "active": false},
				{"label": "Project tables", "url": "/admin/tables", "active": false},
			}},
			{"label": "Forms", "icon": "heroicon-o-pencil-square", "collapsed": true, "items": []map[string]any{
				{"label": "Contact", "url": "/admin/contact", "active": false},
				{"label": "Publishing", "url": "/admin/publishing", "active": false},
				{"label": "File uploads", "url": "/admin/file-uploads", "active": false},
			}},
			{"label": "Settings", "icon": "heroicon-o-cog-6-tooth", "items": []map[string]any{
				{"label": "Site settings", "url": "/admin/site", "active": false},
				{"label": "Billing", "url": "/admin/billing", "active": false},
				{"label": "Preferences", "url": "/admin/settings", "active": false},
			}},
		})
}

func TestProjectTablesOpenTheSelectedKeyAmongMatchingNames(t *testing.T) {
	client := tests.AsAdmin(t)
	client.Get("/admin/tables").AssertOK().AssertProp("page.schema.1.props.records.0.key", "p1")
	arguments := map[string]any{"filters": map[string]string{"status": "open"}, "page": 2, "perPage": 5}
	request := map[string]any{"component": "recent", "method": "getRecords", "arguments": arguments}
	client.PostJSON("/admin/tables", request).AssertOK().AssertJSONPath("result.total", 7).
		AssertJSONPath("result.records.0.key", "p9").AssertJSONPath("result.records.0.cells.1.type", "status-column")
	request["method"], arguments["key"] = "openRecord", "p9"
	client.PostJSON("/admin/tables", request).AssertOK().AssertJSONPath("result", "/admin/tables?project=p9")
	client.Get("/admin/tables?project=p9").AssertOK().AssertProp("page.schema.0.props.content", "Selected project: Mobile checkout")
}

func TestProjectTablesSearchNamesAndTeamsBeforePaging(t *testing.T) {
	client := tests.AsAdmin(t)
	arguments := map[string]any{"search": "Mobile checkout", "sort": "team_then_name"}
	request := map[string]any{"component": "recent", "method": "getRecords", "arguments": arguments}
	client.PostJSON("/admin/tables", request).AssertOK().AssertJSONPath("result.total", 2).
		AssertJSONPath("result.records.0.key", "p9").AssertJSONPath("result.records.1.key", "p7")
	arguments["columnSearches"] = map[string]string{"team": "platform"}
	client.PostJSON("/admin/tables", request).AssertOK().AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.key", "p9")
	arguments["search"] = "Platform migration"
	client.PostJSON("/admin/tables", request).AssertOK().AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.key", "p1")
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
	client := tests.AsAdmin(t)
	client.WithHeader("X-Inertia", "true").PostJSON("/admin/settings", map[string]any{}).
		AssertStatus(http.StatusBadRequest).
		AssertJSONPath("message", "Component methods must be called with JSON, not an Inertia visit.")
}
