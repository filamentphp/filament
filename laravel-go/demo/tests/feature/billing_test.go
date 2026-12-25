package feature_test

import (
	"slices"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/models"
	"app/tests"
)

func TestTheAdminPanelAddsInvoicesInItsCurrencyWithoutReplacingItsOwnPages(t *testing.T) {
	const path = "/admin/invoices"
	client := tests.AsAdmin(t)
	client.Seed("admin")

	page := client.Get(path).AssertOK().
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "Contoso").
		AssertProp("page.schema.0.props.records.0.cells.1.props.state", "45.50").
		AssertProp("page.schema.0.props.records.0.cells.2.props.state", "GBP")
	var labels []string
	for _, item := range page.Prop[[]map[string]any]("panel.navigation.0.items") {
		labels = append(labels, item["label"].(string))
	}
	for _, label := range []string{"Dashboard", "Projects", "Invoices"} {
		if !slices.Contains(labels, label) {
			t.Errorf("got navigation %v, want it to contain %q", labels, label)
		}
	}

	client.PostJSON(path, map[string]any{
		"component": "headerActions.create", "method": "prepareSurface", "arguments": map[string]any{"surface": "modal"},
	}).AssertOK().
		AssertJSONPath("result.schema.0.schema.1.type", "acme-amount-input").
		AssertJSONPath("result.schema.0.schema.1.props.currency", "GBP")

	create := func(amount string) map[string]any {
		return map[string]any{
			"component": "headerActions.create", "method": "applySurface", "arguments": map[string]any{
				"surface": "modal", "key": "modal", "request": map[string]any{
					"component": "form", "method": "submit", "arguments": map[string]any{},
					"state": map[string]any{"customer": "Northwind", "amount": amount},
				},
			},
		}
	}
	client.PostJSON(path, create("12.5x")).AssertOK().AssertJSONPath("result.errors.amount", "The amount field format is invalid.")
	client.PostJSON(path, create("1200.5")).AssertOK().AssertJSONPath("result.actionSuccess.redirectUrl", "/admin/invoices")
	client.AssertDatabaseHas("invoices", db.Values{"customer": "Northwind", "amount": 120050, "currency": "GBP"})
}

func TestTheOtherPanelsHaveNoInvoices(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin")
	admin, err := model.Query[models.User]().WhereEq("email", "admin@example.com").First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&admin)

	member.Get("/app/project-templates").AssertOK()
	member.Get("/app/invoices").AssertNotFound()
	member.Get("/workspace/north/projects/list").AssertOK()
	member.Get("/workspace/north/invoices").AssertNotFound()
}
