package feature_test

import (
	"testing"

	"app/tests"
)

func TestSavingTeamsAndResettingTheDemoOnlyChangesThisSession(t *testing.T) {
	const page = "/admin/teams"
	const teams = "page.schema.0.schema.0.props.state.teams"
	client := tests.AsAdmin(t)
	client.Get(page).AssertOK().AssertProp(teams, []string{"0"})
	client.PostJSON(page, map[string]any{
		"component": "teams", "method": "submit", "state": map[string]any{"teams": []string{}},
	}).AssertOK().AssertJSONMissingPath("errors").AssertJSONPath("submitted.state.teams", []string{})
	client.Get(page).AssertProp(teams, []string{})
	tests.AnotherBrowser(client).Get(page).AssertProp(teams, []string{"0"})

	client.PostJSON(page, map[string]any{"component": "reset-teams", "method": "action"}).AssertOK()
	client.Get(page).AssertProp(teams, []string{"0"})
}

func TestTeamsPreviewsTheSubmittedEmailUnlessPreparingAnotherInvitation(t *testing.T) {
	const page = "/admin/teams"
	const review = "page.schema.0.schema.1.schema.0.schema.1."
	client := tests.AsAdmin(t)
	client.Get(page).AssertOK().AssertProp(review+"key", "shortcuts.tools.review").AssertProp(review+"props.hiddenTrigger", true).
		AssertProp(review+"surfaces.modal.props.heading", "Invitation preview").AssertPropMissing(review + "surfaces.modal.content")

	invite := func(arguments map[string]any) map[string]any {
		return map[string]any{
			"component": "shortcuts.tools.invite", "method": "applySurface",
			"arguments": map[string]any{
				"surface": "modal", "key": "modal", "mount": arguments,
				"request": map[string]any{
					"component": "form", "method": "submit", "arguments": arguments, "state": map[string]any{"email": "ada@example.com"},
				},
			},
		}
	}
	client.PostJSON(page, invite(map[string]any{"repeat": true})).AssertOK().
		AssertJSONPath("result.submitted.state.email", "ada@example.com").AssertJSONPath("result.result", "ada@example.com").
		AssertJSONMissingPath("result.replacement")
	client.PostJSON(page, invite(map[string]any{"email": "original@example.com"})).AssertOK().
		AssertJSONPath("result.replacement.action", "review").AssertJSONPath("result.replacement.arguments.email", "ada@example.com")
	client.PostJSON(page, map[string]any{
		"component": "shortcuts.tools.review", "method": "prepareSurface",
		"arguments": map[string]any{"surface": "modal", "mount": map[string]any{"email": "ada@example.com"}},
	}).AssertOK().AssertJSONPath("result.schema.0.props.content", "Prepared for ada@example.com")

	for _, arguments := range []map[string]any{{}, {"email": nil}, {"email": 42}} {
		client.PostJSON(page, map[string]any{
			"component": "shortcuts.tools.review", "method": "prepareSurface",
			"arguments": map[string]any{"surface": "modal", "mount": arguments},
		}).AssertOK().AssertJSONPath("result.schema.0.props.content", "No recipient selected.")
	}
}
