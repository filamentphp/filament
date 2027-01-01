package feature_test

import (
	"testing"

	"app/tests"
)

func TestContactDetailsBelongToTheCurrentBrowser(t *testing.T) {
	client := tests.AsAdmin(t)
	contact := map[string]any{"first_name": "Grace", "last_name": "Hopper", "email": "grace@example.com"}
	client.PostJSON("/admin/contact", map[string]any{
		"component": "contact", "method": "submit", "state": contact,
	}).AssertOK().AssertJSONMissingPath("errors")

	client.Get("/admin/contact").AssertProp("page.schema.0.props.state", contact)
	tests.AnotherBrowser(client).Get("/admin/contact").AssertProp("page.schema.0.props.state.email", "ada@example.com")
}

func TestSectionsAndBillingKeepTheirBillingFormsSeparate(t *testing.T) {
	client := tests.AsAdmin(t)
	client.Get("/admin/sections").AssertProp("page.schema.3.props.state.presentation", "card")
	client.PostJSON("/admin/sections", map[string]any{
		"component": "billing", "method": "submit",
		"state": map[string]any{"presentation": "aside", "billing_email": "office@example.com", "reference": "A1"},
	}).AssertOK().AssertJSONMissingPath("errors")

	client.Get("/admin/billing").AssertProp("page.schema.0.props.state.plan", "monthly")
	client.PostJSON("/admin/billing", map[string]any{
		"component": "billing", "method": "submit",
		"state": map[string]any{"plan": "annual", "company": "Acme", "email": "billing@example.com"},
	}).AssertOK().AssertJSONMissingPath("errors")

	client.Get("/admin/billing").AssertProp("page.schema.0.props.state.plan", "annual")
	client.Get("/admin/sections").AssertProp("page.schema.3.props.state.reference", "A1").
		AssertProp("page.schema.3.schema.1.props.aside", true)
}

func TestBillingSavesCleanedInvoiceSettingsWithDistinctReferences(t *testing.T) {
	client := tests.AsAdmin(t)
	state := map[string]any{
		"symbol": "$", "limit": "$1,200", "phone": "+44 1234-567890", "card_number": "4111 1111 1111 1111",
		"references": []string{"first", "second"}, "references.first.code": "A-1", "references.second.code": "A1",
	}
	submission := map[string]any{"component": "invoices", "method": "submit", "state": state}
	client.PostJSON("/admin/billing", submission).AssertOK().AssertJSONPath("errors", map[string]string{
		"references.first.code": "Use a different reference.", "references.second.code": "Use a different reference.",
	})

	state["references.second.code"] = "B-2"
	client.PostJSON("/admin/billing", submission).AssertOK().AssertJSONMissingPath("errors")
	client.Get("/admin/billing").AssertProp("page.schema.2.props.state", map[string]any{
		"symbol": "$", "limit": "1200", "phone": "+441234567890", "card_number": "4111111111111111",
		"references": []string{"0", "1"}, "references.0.code": "A1", "references.1.code": "B2",
	})
}

func TestPublishingChecksCountryOptionsAndResolvesTheSavedReviewer(t *testing.T) {
	client := tests.AsAdmin(t)
	client.Get("/admin/publishing").AssertProp("page.schema.0.schema.0.props.state.topics", []string{"guides"})
	client.PostJSON("/admin/publishing", map[string]any{
		"component": "publishing.reviewer", "method": "search", "arguments": map[string]any{"search": "HOP"},
	}).AssertOK().AssertJSONPath("result", []map[string]any{{"value": "3", "label": "Grace Hopper"}})

	state := map[string]any{"status": "published", "visibility": "secret", "country": "fr", "city": "london", "topics": []string{"releases"}, "reviewer": "3"}
	submission := map[string]any{"component": "publishing", "method": "submit", "state": state}
	client.PostJSON("/admin/publishing", submission).AssertOK().
		AssertJSONStructure(map[string]any{"errors": []string{"status", "visibility", "city", "topics"}})

	state["status"], state["visibility"], state["city"], state["topics"] = "review", "unlisted", "paris", []string{"news"}
	client.PostJSON("/admin/publishing", submission).AssertOK().AssertJSONMissingPath("errors")
	client.Get("/admin/publishing").AssertProp("page.schema.0.schema.0.props.state", state).
		AssertProp("page.schema.0.schema.0.schema.5.props.optionLabels.3", "Grace Hopper")
}

func TestPublishingReviewerChangesBelongToTheCurrentBrowser(t *testing.T) {
	client := tests.AsAdmin(t)
	for _, test := range []struct{ action, key, reviewer, name string }{
		{"createOption", "modal", "1", "Dorothy"},
		{"editOption", "editOption:4", "4", "Dorothy Vaughan"},
	} {
		client.PostJSON("/admin/publishing", map[string]any{
			"component": "publishing.reviewer.@suffixActions." + test.action, "method": "applySurface",
			"state": map[string]any{"reviewer": test.reviewer},
			"arguments": map[string]any{"surface": "modal", "key": test.key, "request": map[string]any{
				"component": "form", "method": "submit", "arguments": map[string]any{}, "state": map[string]any{"name": test.name},
			}},
		}).AssertOK().AssertJSONPath("schema.5.props.optionLabels.4", test.name)
	}
	search := map[string]any{
		"component": "publishing.reviewer", "method": "search", "arguments": map[string]any{"search": "Vaughan"},
	}
	client.PostJSON("/admin/publishing", search).AssertOK().AssertJSONPath("result.0.value", "4")
	tests.AnotherBrowser(client).PostJSON("/admin/publishing", search).AssertOK().AssertJSONPath("result", []any{})
}

func TestTeamsReloadTheirNestedMembers(t *testing.T) {
	client := tests.AsAdmin(t)
	client.Get("/admin/teams").AssertProp("page.schema.0.schema.0.props.state", map[string]any{
		"teams": []string{"0"}, "teams.0.name": "Engineering", "teams.0.members": []string{"0"},
		"teams.0.members.0.name": "Ada Lovelace", "teams.0.members.0.role": "lead",
	})
	client.PostJSON("/admin/teams", map[string]any{
		"component": "teams", "method": "submit",
		"state": map[string]any{
			"teams": []string{"design"}, "teams.design.name": "Design", "teams.design.members": []string{"new"},
			"teams.design.members.new.name": " Grace Hopper ", "teams.design.members.new.role": "member",
		},
	}).AssertOK().AssertJSONMissingPath("errors")
	client.Get("/admin/teams").AssertProp("page.schema.0.schema.0.props.state", map[string]any{
		"teams": []string{"0"}, "teams.0.name": "Design", "teams.0.members": []string{"0"},
		"teams.0.members.0.name": " Grace Hopper ", "teams.0.members.0.role": "member",
	})
}

func TestSiteNamesUpdateThePreviewAndOnlyGeneratedAddresses(t *testing.T) {
	client := tests.AsAdmin(t)
	client.Get("/admin/site").
		AssertProp("page.schema.0.schema.0.schema.3.props.label", "Preview").
		AssertProp("page.schema.0.schema.0.schema.3.props.state", "Acme Studio").
		AssertProp("page.schema.0.schema.0.schema.3.props.placeholder", "Your site").
		AssertProp("page.schema.0.schema.0.schema.3.expressions.state.entryState.0.state", "site_name")

	state := map[string]any{"site_name": "New Studio", "slug": "acme-studio", "support_email": "hello@example.com", "support_phone": ""}
	update := map[string]any{
		"component": "settings", "method": "afterStateUpdated", "state": state,
		"updated": []string{"site_name"}, "old": map[string]any{"site_name": "Acme Studio"},
	}
	client.PostJSON("/admin/site", update).AssertOK().
		AssertJSONPath("state.slug", "new-studio").
		AssertJSONPath("schema.3.props.state", "New Studio")

	state["slug"] = "custom"
	client.PostJSON("/admin/site", update).AssertOK().AssertJSONMissingPath("state.slug")
}

func TestSiteSettingsValidateTheAddressNameAndFallbackPhone(t *testing.T) {
	client := tests.AsAdmin(t)
	state := map[string]any{"site_name": "admin", "slug": "bad--slug", "support_email": "", "support_phone": ""}
	submission := map[string]any{"component": "settings", "method": "submit", "state": state}
	client.PostJSON("/admin/site", submission).AssertOK().
		AssertJSONPath("errors.slug", "Use lowercase letters, numbers and single dashes.").
		AssertJSONStructure(map[string]any{"errors": []string{"support_phone"}})

	state["slug"], state["support_phone"] = "studio", "0123456789"
	client.PostJSON("/admin/site", submission).AssertOK().AssertJSONPath("errors.site_name", "Choose a name other than admin.")
	client.Get("/admin/site").AssertProp("page.schema.0.schema.0.props.state.site_name", "Acme Studio").
		AssertProp("page.schema.0.schema.0.props.state.brand_color", "#2563eb").
		AssertProp("page.schema.0.schema.0.schema.6.props.presetColors.0", map[string]string{"color": "#2563eb", "label": "Blue"}).
		AssertProp("page.schema.0.schema.0.schema.4.props.hiddenLabel", true).
		AssertProp("page.schema.0.schema.0.schema.4.props.state", "Customers can contact you by email.").
		AssertProp("page.schema.0.schema.0.schema.4.props.placeholder", "Add a phone number so customers can reach you.").
		AssertProp("page.schema.0.schema.0.schema.4.expressions.state.entryState.0.if.0.filled.state", "support_email").
		AssertProp("page.schema.0.schema.0.schema.4.expressions.placeholder.if.0.filled.state", "support_phone")

	state["site_name"], state["brand_color"] = "Studio", "blue"
	client.PostJSON("/admin/site", submission).AssertOK().AssertJSONStructure(map[string]any{"errors": []string{"brand_color"}})

	state["brand_color"] = "#16a34a"
	client.PostJSON("/admin/site", submission).AssertOK().AssertJSONMissingPath("errors")
	client.Get("/admin/site").AssertProp("page.schema.0.schema.0.props.state.support_phone", "0123456789").
		AssertProp("page.schema.0.schema.0.props.state.brand_color", "#16a34a").
		AssertProp("page.schema.0.schema.0.props.state.support_email", nil).
		AssertProp("page.schema.0.schema.0.schema.4.props.state", nil).
		AssertProp("page.schema.0.schema.0.schema.4.props.placeholder", "Customers can contact you by phone.")
}
