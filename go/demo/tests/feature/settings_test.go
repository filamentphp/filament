package feature_test

import (
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"app/tests"
)

const (
	settingsPage    = "/admin/settings"
	settingsMethods = settingsPage + "/methods"
)

// submit calls the settings form's submit method with state, as the browser
// does when the user saves.
func submit(client *laraveltest.Client, state map[string]any) *webtest.Response {
	return client.PostJSON(settingsMethods, map[string]any{"component": "settings", "method": "submit", "state": state}).AssertOK()
}

func TestTheSettingsSaveAndShowTheirNewValues(t *testing.T) {
	client := tests.New(t)

	client.Get(settingsPage).AssertOK().AssertProp("page.schema.0.props.state.site_name", "Filament Demo")

	submit(client, map[string]any{
		"site_name":     " Acme ",
		"support_email": " help@acme.test ",
		"country":       "gb",
		"city":          "London",
		"owner":         "3",
		"tags":          []string{"news", "guides"},
	}).AssertJSONMissingPath("errors").AssertJSONPath("saved.state.site_name", "Acme")

	client.Get(settingsPage).
		AssertProp("page.schema.0.props.state", map[string]any{
			"site_name":     "Acme",
			"support_email": "help@acme.test",
			"country":       "gb",
			"city":          "London",
			"owner":         "3",
			"tags":          []string{"news", "guides"},
		}).
		AssertProp("page.schema.0.schema.2.schema.0.props.optionLabels", map[string]any{"3": "Grace Hopper"})

	// Empty optional fields save as nothing.
	submit(client, map[string]any{
		"site_name":     "Acme",
		"support_email": "",
		"country":       "fr",
		"city":          nil,
		"owner":         nil,
		"tags":          []string{},
	}).AssertJSONMissingPath("errors")

	client.Get(settingsPage).
		AssertProp("page.schema.0.props.state.support_email", nil).
		AssertProp("page.schema.0.props.state.owner", nil)
}

func TestEachAppHasItsOwnSettings(t *testing.T) {
	first := tests.New(t)

	submit(first, map[string]any{
		"site_name": "Changed",
		"country":   "fr",
	}).AssertJSONMissingPath("errors")

	first.Get(settingsPage).AssertProp("page.schema.0.props.state.site_name", "Changed")
	tests.New(t).Get(settingsPage).AssertProp("page.schema.0.props.state.site_name", "Filament Demo")
}

func TestTheSettingsReportEachInvalidField(t *testing.T) {
	client := tests.New(t)

	errors := submit(client, map[string]any{
		"site_name":     "",
		"support_email": "not-an-email",
		"country":       "fr",
		"city":          "London",
		"owner":         "99",
		"tags":          []string{"news", "nope"},
	}).AssertJSONMissingPath("saved").JSON[map[string]any]()["errors"].(map[string]any)

	for _, field := range []string{"site_name", "support_email", "city", "owner", "tags"} {
		if errors[field] == nil {
			t.Errorf("no error for %s in %v", field, errors)
		}
	}

	if errors["country"] != nil || len(errors) != 5 {
		t.Errorf("got the errors %v", errors)
	}

	submit(client, map[string]any{"site_name": "Acme"}).
		AssertJSONPath("errors", map[string]any{"country": "The country field is required."})
}

func TestChangingTheCountryClearsTheCityAndRendersItsCities(t *testing.T) {
	client := tests.New(t)
	update := func(state map[string]any) map[string]any {
		return map[string]any{"component": "settings", "method": "afterStateUpdated", "state": state, "updated": []string{"country"}}
	}

	client.PostJSON(settingsMethods, update(map[string]any{"country": "us", "city": "Paris"})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"city": nil}).
		AssertJSONPath("schema.1.schema.1.props.options", []map[string]any{
			{"value": "Chicago", "label": "Chicago"},
			{"value": "New York", "label": "New York"},
			{"value": "San Francisco", "label": "San Francisco"},
		})

	client.PostJSON(settingsMethods, update(nil)).AssertOK().AssertJSONPath("schema.1.schema.1.props.options", []any{})
}

func TestTheOwnerSearchFindsPeople(t *testing.T) {
	client := tests.New(t)

	client.PostJSON(settingsMethods, map[string]any{"component": "settings.owner", "method": "search", "arguments": map[string]any{"search": "GRACE"}}).
		AssertOK().
		AssertJSONPath("result", []map[string]any{{"value": "3", "label": "Grace Hopper"}})

	client.PostJSON(settingsMethods, map[string]any{"component": "settings.owner", "method": "search", "arguments": map[string]any{"search": "zzz"}}).AssertOK().AssertJSONPath("result", []any{})
}
