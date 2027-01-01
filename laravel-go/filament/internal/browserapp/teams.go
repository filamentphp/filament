package main

import (
	"maps"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

const teamsKey = "workspace-teams"

type teamMember struct {
	Name string `json:"name"`
	Role string `json:"role"`
}

// teams is the page the Teams browser test uses: nested repeaters, action groups and modals over a
// draft kept in the session.
func teams() *filament.Page {
	form := forms.NewForm("teams").
		SubmitActionLabel("Save teams").
		FillUsing(fillFromSession(teamsKey, map[string]any{
			"teams": []map[string]any{{
				"name":    "Engineering",
				"members": []map[string]any{{"name": "Ada Lovelace", "role": "lead"}},
			}},
		})).
		SubmitUsing(saveToSession(teamsKey)).
		Schema([]filament.Component{
			forms.NewRepeater("teams").AddActionLabel("Add team").Collapsible(true).Cloneable(true).MaxItemsForProcessing(10).Schema([]filament.Component{
				forms.NewTextInput("name").Label("Team name").Required(true).MaxLength(80),
				teamMembers(),
			}),
			schemas.NewSection("Directory preview").Schema(filament.NewSchema(
				infolists.NewRepeatableEntry("teams").HiddenLabel(true).Grid(2).Placeholder("No teams").
					Schema([]filament.Component{
						infolists.NewTextEntry("name").Label("Team").Placeholder("Untitled team"),
						infolists.NewRepeatableEntry("members").Placeholder("No members").
							Table([]schemas.TableColumn{
								schemas.NewTableColumn("Member"),
								schemas.NewTableColumn("Role"),
							}).
							Schema([]filament.Component{
								infolists.NewTextEntry("name").Label("Member").Placeholder("Unnamed member"),
								infolists.NewTextEntry("role").State(filament.Switch(filament.State("role"), "",
									filament.Case("member", "Member"),
									filament.Case("lead", "Team lead"),
								)),
							}),
					}),
			).FromState(true)),
		})

	return filament.NewPage("teams").Title("Teams").Content([]filament.Component{
		schemas.NewSection("Workspace teams").Description("Organize your teams and the people in each one.").Schema([]filament.Component{
			form,
			teamShortcuts(),
			schemas.NewSection("Controls").Columns(3).Schema([]filament.Component{
				actions.NewAction("reset-teams").Label("Reset teams").RequiresConfirmation(true).
					Modal(func(modal *schemas.Modal) *schemas.Modal {
						return modal.Heading("Reset the teams?").
							Description("Discard the saved teams and reload this page to see the defaults.")
					}).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.Request().Session().Forget(teamsKey)
						return nil, nil
					})),
				actions.NewAction("view-projects").Link().URL("/admin/projects"),
				actions.NewAction("open-dashboard").IconButton().Icon(filament.HeroiconArrowRight).URL("/admin/dashboard"),
			}),
			actions.NewAction("team-drafts-help").Label("How team drafts work").OpenFromURL(true).
				Modal(schemas.NewModal().Heading("Working with team drafts").Lazy(false)).
				Schema([]filament.Component{
					schemas.NewText("Member editors update only your unsaved team draft. The nested name editor updates only the member editor."),
					schemas.NewText("Apply the member changes, then choose Save teams to keep them. Cancel an editor to leave its owner draft unchanged."),
				}),
		}),
	})
}

func teamShortcuts() *actions.ActionGroup {
	return actions.NewActionGroup("shortcuts").Label("Shortcuts").ButtonGroup(true).Actions([]filament.Component{
		actions.NewActionGroup("tools").Label("Team tools").Button().Actions([]filament.Component{
			actions.NewAction("invite").Label("Invite member").Icon(filament.HeroiconPlus).OpenFromURL(true).
				Schema([]filament.Component{forms.NewTextInput("email").Label("Email").Email().Required(true)}).
				Modal(schemas.NewModal().Heading("Invite member").Width(filament.WidthLarge).StickyFooter(true).CloseButton(true).
					Description("Preview an invitation without sending an email.").
					Eyebrow("Team access").SubmitActionLabel("Invite").ExtraFooterActions(
					actions.NewAction("another").Label("Invite and add another").Submit().
						Arguments(map[string]any{"repeat": true}).ResetFormAfterSubmit(),
				)).
				SuccessNotificationTitle("Invitation prepared").
				Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
					if ctx.MountArguments()["repeat"] != true {
						ctx.ReplaceAction("review", map[string]any{"email": data["email"]})
					}

					return data["email"], nil
				})),
			actions.NewAction("review").HiddenTrigger(true).
				Modal(schemas.NewModal().Heading("Invitation preview").Icon(filament.HeroiconEnvelope)).
				Schema([]filament.Component{
					schemas.NewText(func(ctx *filament.Context) (string, error) {
						email, ok := ctx.MountArguments()["email"].(string)
						if !ok {
							return "No recipient selected.", nil
						}

						return "Prepared for " + email, nil
					}),
				}),
			actions.NewActionGroup("more").Label("More").Actions([]filament.Component{
				actions.NewAction("guide").Label("Team guide").Link().URL("/admin/teams?action=team-drafts-help").OpenURLInNewTab(true),
			}),
		}),
		actions.NewAction("help").Label("Help").Icon(filament.HeroiconArrowRight).
			Trigger(schemas.NewButton().Outlined(true).Size(filament.SizeSmall).Badge("New").
				IconPosition(filament.IconPositionAfter).Tooltip("View team help")).
			Modal(schemas.NewModal().Heading("View help?")).URL("/admin/teams?action=team-drafts-help").OpenURLInNewTab(true),
		actions.NewAction("home").Label("Home").Link().URL("/admin/dashboard"),
	})
}

func teamMembers() *forms.Repeater {
	name := forms.NewTextInput("name").Label("Member name").Required(true).MaxLength(80)
	role := forms.NewSelect("role").Required(true).Default("member").Options([][2]string{
		{"member", "Member"}, {"lead", "Team lead"},
	})
	rename := actions.NewAction("editNameSeparately").Link().
		Modal(schemas.NewModal().Heading("Edit member name").Lazy(false).FooterActions([]filament.Component{
			actions.NewAction("applyName").Submit(), actions.NewAction("cancel").Close(),
		})).
		Schema([]filament.Component{name}).FillForm(map[string]any{"name": filament.State("name")}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data struct {
			Name string `json:"name"`
		},
		) (any, error) {
			ctx.Set("name", data.Name)
			return nil, nil
		}))
	editor := actions.NewAction("editMember").
		Modal(schemas.NewModal().SlideOver(true).Description("Apply changes to this draft, then save the teams form.").
			UnsavedChangesAlert(true).Lazy(false).ExtraFooterActions(rename)).
		Schema([]filament.Component{name, role}).FillForm(map[string]any{"name": filament.State("name"), "role": filament.State("role")}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data teamMember) (any, error) {
			ctx.Set("name", data.Name)
			ctx.Set("role", data.Role)

			return nil, nil
		}))

	return forms.NewRepeater("members").AddActionLabel("Add member").AddBetween(true).Cloneable(true).
		ReorderableWithButtons(true).MaxItemsForProcessing(20).
		AddAction(func(action *actions.Action) *actions.Action {
			return action.Icon(filament.HeroiconPlus)
		}).
		AddBetweenAction(func(action *actions.Action) *actions.Action {
			return action.Label("Insert member").Icon(filament.HeroiconPlus)
		}).
		DeleteAction(func(action *actions.Action) *actions.Action {
			return action.Label("Remove").
				Modal(schemas.NewModal().Heading("Remove this member?").Lazy(false).
					Description(filament.When(filament.State("role").Is("lead"), "This removes a team lead. Save the form to apply the change.", "Save the form to apply the change.")).
					Schema([]filament.Component{schemas.NewText("Only this member is removed. The rest of your unsaved team draft is kept.")}).
					CancelActionLabel("Keep member").
					CancelAction(func(action *actions.Action) *actions.Action { return action.Link() }).
					SubmitActionLabel("Remove member"))
		}).
		Table([]schemas.TableColumn{
			schemas.NewTableColumn("Member").MarkAsRequired(true),
			schemas.NewTableColumn("Role").MarkAsRequired(true),
			schemas.NewTableColumn("Edit"),
		}).
		Schema([]filament.Component{name, role, editor})
}

func fillFromSession(key string, defaults map[string]any) func(*filament.Context) (map[string]any, error) {
	return func(ctx *filament.Context) (map[string]any, error) {
		values := maps.Clone(defaults)
		saved, _ := ctx.Request().Session().Value[map[string]any](key)
		maps.Copy(values, saved)

		return values, nil
	}
}

func saveToSession(key string) func(*filament.Context, map[string]any) error {
	return func(ctx *filament.Context, submitted map[string]any) error {
		ctx.Request().Session().Put(key, submitted)

		return nil
	}
}
