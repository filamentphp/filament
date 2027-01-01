package feature_test

import (
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"app/tests"
)

const (
	settingsPage    = "/admin/settings"
	settingsMethods = settingsPage
)

// submit calls the settings form's submit method with state, as the browser
// does when the user saves.
func submit(client *laraveltest.Client, state map[string]any) *webtest.Response {
	return client.PostJSON(settingsMethods, map[string]any{"component": "settings", "method": "submit", "state": state}).AssertOK()
}

func TestTheSettingsSaveAndShowTheirNewValues(t *testing.T) {
	client := tests.AsAdmin(t)

	client.Get(settingsPage).AssertOK().
		AssertProp("page.schema.0.schema.0.key", "settings.presence").
		AssertProp("page.schema.0.props.state.site_name", "Filament Demo").
		AssertProp("page.schema.0.props.state.contact_by", "email").
		AssertProp("page.schema.0.props.state.mail_authentication", "password")

	submit(client, map[string]any{
		"site_name":               " Acme ",
		"support_email":           " help@acme.test ",
		"keywords":                []string{" php ", "admin"},
		"satisfaction":            4,
		"contact_by":              "email",
		"contact":                 "hi@acme.test",
		"agency":                  "",
		"agency_contact":          "",
		"country":                 "gb",
		"city":                    "London",
		"owner":                   "3",
		"tags":                    []string{"news", "guides"},
		"members":                 []string{"k1", "k2"},
		"members.k1.name":         "Ada",
		"members.k1.role":         "admin",
		"members.k1.links":        []string{"l1"},
		"members.k1.links.l1.url": "https://ada.test",
		"members.k2.name":         "Grace",
		"members.k2.role":         nil,
		"members.k2.links":        []string{},
		"billing_type":            "company",
		"company_name":            "Acme Ltd",
		"vat_number":              "",
		"mail_authentication":     "token",
		"mail_secret":             "not saved",
	}).AssertJSONMissingPath("errors").AssertJSONPath("submitted.state.site_name", "Acme")

	client.Get(settingsPage).
		AssertProp("page.schema.0.props.state", map[string]any{
			"site_name":      "Acme",
			"support_email":  "help@acme.test",
			"keywords":       []string{"php", "admin"},
			"satisfaction":   4,
			"contact_by":     "email",
			"contact":        "hi@acme.test",
			"agency":         nil,
			"agency_contact": nil,
			"country":        "gb",
			"city":           "London",
			"owner":          "3",
			"tags":           []string{"news", "guides"},
			// Saved as a list, the members come back with the keys 0 and 1.
			"members":        []string{"0", "1"},
			"members.0.name": "Ada",
			"members.0.role": "admin",
			// So do the links inside them.
			"members.0.links":       []string{"0"},
			"members.0.links.0.url": "https://ada.test",
			"members.1.name":        "Grace",
			"members.1.role":        nil,
			"members.1.links":       []string{},
			"billing_type":          "company",
			"company_name":          "Acme Ltd",
			"vat_number":            nil,
			// The secret isn't one of the settings, so it's never filled.
			"mail_authentication": "token",
			"mail_secret":         "",
		}).
		AssertProp("page.schema.0.schema.4.schema.0.props.optionLabels", map[string]any{"3": "Grace Hopper"}).
		AssertProp("page.schema.0.schema.6.schema.1.key", "settings.billing.company_name")

	// Empty optional fields save as nothing.
	submit(client, map[string]any{
		"members":       []string{},
		"site_name":     "Acme",
		"support_email": "",
		"contact_by":    nil,
		"country":       "fr",
		"city":          nil,
		"owner":         nil,
		"tags":          []string{},
	}).AssertJSONMissingPath("errors")

	client.Get(settingsPage).
		AssertProp("page.schema.0.props.state.support_email", nil).
		AssertProp("page.schema.0.props.state.contact_by", nil).
		AssertProp("page.schema.0.props.state.owner", nil)
}

func TestEachAppHasItsOwnSettings(t *testing.T) {
	first := tests.AsAdmin(t)

	submit(first, map[string]any{
		"members":    []string{},
		"site_name":  "Changed",
		"contact_by": nil,
		"country":    "fr",
	}).AssertJSONMissingPath("errors")

	first.Get(settingsPage).AssertProp("page.schema.0.props.state.site_name", "Changed")
	tests.AsAdmin(t).Get(settingsPage).AssertProp("page.schema.0.props.state.site_name", "Filament Demo")
}

func TestTheSettingsReportEachInvalidField(t *testing.T) {
	client := tests.AsAdmin(t)

	errors := submit(client, map[string]any{
		"members":       []string{},
		"site_name":     "",
		"support_email": "not-an-email",
		"satisfaction":  9,
		"contact_by":    nil,
		"country":       "fr",
		"city":          "London",
		"owner":         "99",
		"tags":          []string{"news", "nope"},
	}).AssertJSONMissingPath("submitted").JSON[map[string]any]()["errors"].(map[string]any)

	for _, field := range []string{"site_name", "support_email", "satisfaction", "city", "owner", "tags"} {
		if errors[field] == nil {
			t.Errorf("no error for %s in %v", field, errors)
		}
	}

	if errors["country"] != nil || len(errors) != 6 {
		t.Errorf("got the errors %v", errors)
	}

	submit(client, map[string]any{"site_name": "Acme", "contact_by": nil, "members": []string{}}).
		AssertJSONPath("errors", map[string]any{"country": "The country field is required."})
}

func TestChangingTheCountryClearsTheCityAndRendersItsCities(t *testing.T) {
	client := tests.AsAdmin(t)
	update := func(state map[string]any) map[string]any {
		return map[string]any{"component": "settings", "method": "afterStateUpdated", "state": state, "updated": []string{"country"}}
	}

	// The browser sends every field it holds.
	client.PostJSON(settingsMethods, update(map[string]any{
		"site_name": "Filament Demo", "support_email": nil, "keywords": []string{}, "satisfaction": nil, "country": "us", "city": "Paris", "owner": nil, "tags": []string{},
		"members": []string{}, "billing_type": nil, "contact_by": nil, "contact": "", "agency": "", "agency_contact": "",
		"mail_authentication": "password", "mail_secret": "",
	})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"city": nil}).
		AssertJSONPath("schema.3.schema.1.props.options", []map[string]any{
			{"value": "Chicago", "label": "Chicago"},
			{"value": "New York", "label": "New York"},
			{"value": "San Francisco", "label": "San Francisco"},
		})

	client.PostJSON(settingsMethods, update(nil)).AssertOK().AssertJSONPath("schema.3.schema.1.props.options", []any{})
}

func TestTheOwnerSearchFindsPeople(t *testing.T) {
	client := tests.AsAdmin(t)

	client.PostJSON(settingsMethods, map[string]any{"component": "settings.owner", "method": "search", "arguments": map[string]any{"search": "GRACE"}}).
		AssertOK().
		AssertJSONPath("result", []map[string]any{{"value": "3", "label": "Grace Hopper"}})

	client.PostJSON(settingsMethods, map[string]any{"component": "settings.owner", "method": "search", "arguments": map[string]any{"search": "zzz"}}).AssertOK().AssertJSONPath("result", []any{})
}

func TestAMemberIsAddedAndTheBillingFieldsFollowTheBillingType(t *testing.T) {
	client := tests.AsAdmin(t)
	state := func(billingType any) map[string]any {
		return map[string]any{
			"site_name": "Filament Demo", "support_email": nil, "keywords": []string{}, "satisfaction": nil, "country": nil, "city": nil, "owner": nil, "tags": []string{},
			"members": []string{}, "billing_type": billingType, "contact_by": nil, "contact": "", "agency": "", "agency_contact": "",
			"mail_authentication": "password", "mail_secret": "",
		}
	}

	added := client.PostJSON(settingsMethods, map[string]any{
		"component": "settings.members", "method": "add", "arguments": map[string]any{}, "state": state(nil),
	}).AssertOK().JSON[map[string]any]()
	changes, _ := added["state"].(map[string]any)
	keys, _ := changes["members"].([]any)

	if len(keys) != 1 {
		t.Fatalf("added %v", changes)
	}

	if name, ok := changes["members."+keys[0].(string)+".name"]; !ok || name != "" {
		t.Fatalf("the new member's name is %v, want empty", name)
	}

	client.PostJSON(settingsMethods, map[string]any{
		"component": "settings", "method": "afterStateUpdated", "state": state("company"), "updated": []string{"billing_type"},
	}).AssertOK().
		AssertJSONPath("state", map[string]any{"company_name": "", "vat_number": ""}).
		AssertJSONPath("schema.6.schema.1.props.label", "Company name")
}
