package pages

import (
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

func Teams() *filament.Page {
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
			forms.NewRepeater("teams").AddActionLabel("Add team").MaxItemsForProcessing(10).Schema([]filament.Component{
				forms.NewTextInput("name").Label("Team name").Required(true).MaxLength(80),
				teamMembers(),
			}),
			schemas.NewSection("Directory preview").Schema(filament.NewSchema([]filament.Component{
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
			}).FromState(true)),
		})

	return filament.NewPage("teams").Title("Teams").Content([]filament.Component{
		schemas.NewSection("Workspace teams").Description("Organize your teams and the people in each one.").Schema([]filament.Component{
			form,
			teamShortcuts(),
			schemas.NewSection("Demo controls").Columns(3).Schema([]filament.Component{
				actions.NewAction("reset-teams").Label("Reset demo").RequiresConfirmation(true).
					Modal(func(modal *actions.Modal) *actions.Modal {
						return modal.Heading("Reset the demo?").
							Description("Discard saved demo teams and reload this page to see the defaults.")
					}).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.Request().Session().Forget(teamsKey)
						return nil, nil
					})),
				actions.NewAction("view-projects").Link().URL("/admin/projects"),
				actions.NewAction("open-dashboard").IconButton().Icon(filament.HeroiconArrowRight).URL("/admin/dashboard"),
			}),
			actions.NewAction("team-drafts-help").Label("How team drafts work").OpenFromURL(true).
				Modal(actions.NewModal().Heading("Working with team drafts").Lazy(false)).
				Schema([]filament.Component{
					schemas.NewText("Member editors update only your unsaved team draft. The nested name editor updates only the member editor."),
					schemas.NewText("Apply the member changes, then choose Save teams to keep them. Cancel an editor to leave its owner draft unchanged."),
				}),
		}),
	})
}

func teamShortcuts() *actions.ActionGroup {
	return actions.NewActionGroup("shortcuts").Label("Shortcuts").ButtonGroup(true).Actions([]filament.Component{
		actions.NewActionGroup("tools").Label("Team tools").Actions([]filament.Component{
			actions.NewAction("invite").Label("Invite member").Icon(filament.HeroiconPlus).OpenFromURL(true).
				Schema([]filament.Component{forms.NewTextInput("email").Label("Email").Email().Required(true)}).
				Modal(actions.NewModal().Heading("Invite member").Width("lg").StickyFooter(true).CloseButton(true).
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

					return nil, nil
				})),
			actions.NewAction("review").HiddenTrigger(true).
				Modal(actions.NewModal().Heading("Invitation preview").Icon(filament.HeroiconEnvelope)).
				Schema([]filament.Component{
					schemas.NewText(func(ctx *filament.Context) (string, error) {
						email, _ := ctx.MountArguments()["email"].(string)

						return "Prepared for " + email, nil
					}),
				}),
			actions.NewActionGroup("more").Label("More").Actions([]filament.Component{
				actions.NewAction("guide").Label("Team guide").Link().URL("/admin/teams?action=team-drafts-help").OpenURLInNewTab(true),
			}),
		}),
		actions.NewAction("help").Label("Help").Outlined(true).Size(filament.SizeSmall).Badge("New").
			Icon(filament.HeroiconArrowRight).IconPosition(filament.IconPositionAfter).Tooltip("View team help").
			Modal(actions.NewModal().Heading("View help?")).URL("/admin/teams?action=team-drafts-help").OpenURLInNewTab(true),
		actions.NewAction("home").Label("Home").Link().URL("/admin/dashboard"),
	})
}

func teamMembers() *forms.Repeater {
	name := forms.NewTextInput("name").Label("Member name").Required(true).MaxLength(80)
	role := forms.NewSelect("role").Required(true).Default("member").Options([]forms.SelectOption{
		forms.NewSelectOption("member", "Member"), forms.NewSelectOption("lead", "Team lead"),
	})
	rename := actions.NewAction("editNameSeparately").Link().
		Modal(actions.NewModal().Heading("Edit member name").Lazy(false).FooterActions([]filament.Component{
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
		Modal(actions.NewModal().SlideOver(true).Description("Apply changes to this draft, then save the teams form.").
			UnsavedChangesAlert(true).Lazy(false).ExtraFooterActions(rename)).
		Schema([]filament.Component{name, role}).FillForm(map[string]any{"name": filament.State("name"), "role": filament.State("role")}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data teamMember) (any, error) {
			ctx.Set("name", data.Name)
			ctx.Set("role", data.Role)

			return nil, nil
		}))

	return forms.NewRepeater("members").AddActionLabel("Add member").AddBetween(true).MaxItemsForProcessing(20).
		ModifyAddActionUsing(func(action *actions.Action) *actions.Action {
			return action.Icon(filament.HeroiconPlus)
		}).
		ModifyAddBetweenActionUsing(func(action *actions.Action) *actions.Action {
			return action.Label("Insert member").Icon(filament.HeroiconPlus)
		}).
		ModifyMoveUpActionUsing(func(action *actions.Action) *actions.Action {
			return action.IconButton().Icon(filament.HeroiconArrowUp)
		}).
		ModifyMoveDownActionUsing(func(action *actions.Action) *actions.Action {
			return action.IconButton().Icon(filament.HeroiconArrowDown)
		}).
		ModifyDuplicateActionUsing(func(action *actions.Action) *actions.Action {
			return action.Icon(filament.HeroiconDocumentDuplicate)
		}).
		ModifyDeleteActionUsing(func(action *actions.Action) *actions.Action {
			return action.Label("Remove").Color(filament.ColorDanger).
				Modal(actions.NewModal().Heading("Remove this member?").Lazy(false).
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
