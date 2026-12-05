package feature_test

import (
	"net/http"
	"testing"

	"app/tests"
)

const (
	settingsPage = "/admin/settings"
	settingsForm = "/admin/settings/forms/settings"
)

func TestAFormRendersItsFieldsWithTheirValuesAndOptions(t *testing.T) {
	client := tests.New(t)

	client.Get(settingsPage).
		AssertOK().
		AssertProp("page.schema.0.type", "form").
		AssertProp("page.schema.0.props.action", settingsForm).
		AssertProp("page.schema.0.schema.0.schema.0.type", "text-input").
		AssertProp("page.schema.0.schema.1.schema.0.props.options.0", map[string]any{"value": "fr", "label": "France"}).
		AssertProp("page.schema.0.schema.1.schema.1.props.dependsOn", []string{"country"})
}

func TestAFormReportsEachInvalidField(t *testing.T) {
	client := tests.New(t)

	client.From(settingsPage).PostJSON(settingsForm, map[string]any{
		"site_name":     "",
		"support_email": "not-an-email",
		"country":       "fr",
		"city":          "London",
		"owner":         "99",
		"tags":          []string{"news", "nope"},
	}).
		AssertStatus(http.StatusUnprocessableEntity).
		AssertJSONPath("errors.site_name.0", "The site name field is required.").
		AssertJSONPath("errors.support_email.0", "The support email field must be a valid email address.").
		AssertJSONPath("errors.city.0", "The selected city is invalid.").
		AssertJSONPath("errors.owner.0", "The selected owner is invalid.").
		AssertJSONPath("errors.tags.0", "The selected tags is invalid.")
}

func TestAValidSubmissionSavesAndShowsTheNewValues(t *testing.T) {
	client := tests.New(t)

	// Empty optional fields save as nothing.
	client.From(settingsPage).WithHeader("X-Inertia", "true").PostJSON(settingsForm, map[string]any{
		"site_name":     "Acme",
		"support_email": "",
		"country":       "fr",
		"city":          nil,
		"owner":         nil,
		"tags":          []string{},
	}).AssertRedirectBack()

	client.Get(settingsPage).AssertProp("page.schema.0.props.state.support_email", nil)

	client.From(settingsPage).WithHeader("X-Inertia", "true").PostJSON(settingsForm, map[string]any{
		"site_name":     "Acme",
		"support_email": " help@acme.test ",
		"country":       "gb",
		"city":          "London",
		"owner":         "3",
		"tags":          []string{"news", "guides"},
	}).AssertRedirectBack()

	client.Get(settingsPage).
		AssertProp("page.schema.0.props.state.site_name", "Acme").
		AssertProp("page.schema.0.props.state.support_email", "help@acme.test").
		AssertProp("page.schema.0.props.state.city", "London").
		AssertProp("page.schema.0.schema.1.schema.1.props.options.0", map[string]any{"value": "Edinburgh", "label": "Edinburgh"}).
		AssertProp("page.schema.0.schema.2.schema.0.props.optionLabels", map[string]any{"3": "Grace Hopper"})
}

func TestADependentSelectLoadsOptionsForTheCurrentValues(t *testing.T) {
	client := tests.New(t)

	client.PostJSON(settingsForm+"/options", map[string]any{"field": "city", "state": map[string]any{"country": "us"}}).
		AssertOK().
		AssertJSONPath("options.1", map[string]any{"value": "New York", "label": "New York"})

	client.PostJSON(settingsForm+"/options", map[string]any{"field": "city"}).AssertOK().AssertJSONPath("options", []any{})
}

func TestASelectSearchesTheServer(t *testing.T) {
	client := tests.New(t)

	client.PostJSON(settingsForm+"/options", map[string]any{"field": "owner", "search": "GRACE"}).
		AssertOK().
		AssertJSONPath("options", []map[string]any{{"value": "3", "label": "Grace Hopper"}})

	client.PostJSON(settingsForm+"/options", map[string]any{"field": "owner", "search": "zzz"}).AssertOK().AssertJSONPath("options", []any{})
	client.PostJSON(settingsForm+"/options", map[string]any{"field": "nope"}).AssertStatus(http.StatusNotFound)
}
