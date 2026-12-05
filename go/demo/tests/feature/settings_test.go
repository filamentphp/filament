package feature_test

import (
	"testing"

	"app/tests"
)

const (
	settingsPage    = "/admin/settings"
	settingsForm    = "/admin/settings/forms/settings"
	settingsOptions = settingsForm + "/options"
)

func TestTheSettingsSaveAndShowTheirNewValues(t *testing.T) {
	client := tests.New(t)

	client.Get(settingsPage).AssertOK().AssertProp("page.schema.0.props.state.site_name", "Filament Demo")

	client.From(settingsPage).WithHeader("X-Inertia", "true").PostJSON(settingsForm, map[string]any{
		"site_name":     " Acme ",
		"support_email": " help@acme.test ",
		"country":       "gb",
		"city":          "London",
		"owner":         "3",
		"tags":          []string{"news", "guides"},
	}).AssertRedirectBack()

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
	client.From(settingsPage).WithHeader("X-Inertia", "true").PostJSON(settingsForm, map[string]any{
		"site_name":     "Acme",
		"support_email": "",
		"country":       "fr",
		"city":          nil,
		"owner":         nil,
		"tags":          []string{},
	}).AssertRedirectBack()

	client.Get(settingsPage).
		AssertProp("page.schema.0.props.state.support_email", nil).
		AssertProp("page.schema.0.props.state.owner", nil)
}

func TestEachAppHasItsOwnSettings(t *testing.T) {
	first := tests.New(t)

	first.From(settingsPage).WithHeader("X-Inertia", "true").PostJSON(settingsForm, map[string]any{
		"site_name": "Changed",
		"country":   "fr",
	}).AssertRedirectBack()

	first.Get(settingsPage).AssertProp("page.schema.0.props.state.site_name", "Changed")
	tests.New(t).Get(settingsPage).AssertProp("page.schema.0.props.state.site_name", "Filament Demo")
}

func TestTheSettingsReportEachInvalidField(t *testing.T) {
	client := tests.New(t)

	client.From(settingsPage).PostJSON(settingsForm, map[string]any{
		"site_name":     "",
		"support_email": "not-an-email",
		"country":       "fr",
		"city":          "London",
		"owner":         "99",
		"tags":          []string{"news", "nope"},
	}).AssertInvalid("site_name", "support_email", "city", "owner", "tags").AssertValid("country")

	client.From(settingsPage).PostJSON(settingsForm, map[string]any{"site_name": "Acme"}).AssertInvalid("country")
}

func TestTheCitiesFollowTheCountry(t *testing.T) {
	client := tests.New(t)

	client.PostJSON(settingsOptions, map[string]any{"field": "city", "state": map[string]any{"country": "us"}}).
		AssertOK().
		AssertJSONPath("options", []map[string]any{
			{"value": "Chicago", "label": "Chicago"},
			{"value": "New York", "label": "New York"},
			{"value": "San Francisco", "label": "San Francisco"},
		})

	client.PostJSON(settingsOptions, map[string]any{"field": "city"}).AssertOK().AssertJSONPath("options", []any{})
}

func TestTheOwnerSearchFindsPeople(t *testing.T) {
	client := tests.New(t)

	client.PostJSON(settingsOptions, map[string]any{"field": "owner", "search": "GRACE"}).
		AssertOK().
		AssertJSONPath("options", []map[string]any{{"value": "3", "label": "Grace Hopper"}})

	client.PostJSON(settingsOptions, map[string]any{"field": "owner", "search": "zzz"}).AssertOK().AssertJSONPath("options", []any{})
}
