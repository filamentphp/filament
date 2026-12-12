package feature_test

import (
	"testing"

	"app/tests"
)

func TestSavingTeamsAndResettingTheDemoOnlyChangesThisSession(t *testing.T) {
	const page = "/admin/teams"
	const teams = "page.schema.0.schema.0.props.state.teams"
	client := tests.New(t)
	client.Get(page).AssertOK().AssertProp(teams, []string{"0"})
	client.PostJSON(page, map[string]any{
		"component": "teams", "method": "submit", "state": map[string]any{"teams": []string{}},
	}).AssertOK().AssertJSONMissingPath("errors").AssertJSONPath("submitted.state.teams", []string{})
	client.Get(page).AssertProp(teams, []string{})
	tests.New(t).Get(page).AssertProp(teams, []string{"0"})

	client.PostJSON(page, map[string]any{"component": "reset-teams", "method": "action"}).AssertOK()
	client.Get(page).AssertProp(teams, []string{"0"})
}
