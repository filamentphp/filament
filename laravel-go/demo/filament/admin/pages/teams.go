package pages

import (
	"github.com/filamentphp/filament-laravel-go"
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
			forms.NewRepeater("teams").AddActionLabel("Add team").ItemLimit(10).Schema([]filament.Component{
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

	return filament.NewPage("teams").Title("Teams").Schema([]filament.Component{
		schemas.NewSection("Workspace teams").Description("Organize your teams and the people in each one.").Schema([]filament.Component{
			form,
			teamShortcuts(),
			schemas.NewSection("Demo controls").Columns(3).Schema([]filament.Component{
				schemas.NewAction("reset-teams").Label("Reset demo").RequiresConfirmation(true).
					Modal(func(modal *schemas.Modal) *schemas.Modal {
						return modal.Heading("Reset the demo?").
							Description("Discard saved demo teams and reload this page to see the defaults.")
					}).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.Request().Session().Forget(teamsKey)
						return nil, nil
					})),
				schemas.NewAction("view-projects").Link().URL("/admin/projects"),
				schemas.NewAction("open-dashboard").IconButton().Icon(filament.HeroiconArrowRight).URL("/admin/dashboard"),
			}),
			schemas.NewAction("team-drafts-help").Label("How team drafts work").OpenFromURL(true).
				Modal(schemas.NewModal().Heading("Working with team drafts").Lazy(false)).
				Schema([]filament.Component{
					schemas.NewText("Member editors update only your unsaved team draft. The nested name editor updates only the member editor."),
					schemas.NewText("Apply the member changes, then choose Save teams to keep them. Cancel an editor to leave its owner draft unchanged."),
				}),
		}),
	})
}

func teamShortcuts() *schemas.ActionGroup {
	return schemas.NewActionGroup("shortcuts").Label("Shortcuts").ButtonGroup(true).Schema([]filament.Component{
		schemas.NewActionGroup("tools").Label("Team tools").Schema([]filament.Component{
			schemas.NewAction("invite").Label("Invite member").Icon(filament.HeroiconPlus).OpenFromURL(true).
				Schema([]filament.Component{forms.NewTextInput("email").Label("Email").Email().Required(true)}).
				Modal(schemas.NewModal().Heading("Invite member").Width("lg").StickyFooter(true).CloseButton(true).
					Description("Preview an invitation without sending an email.").
					Eyebrow("Team access").SubmitActionLabel("Invite").ExtraFooterActions(
					schemas.NewAction("another").Label("Invite and add another").Submit().ResetFormAfterSubmit([]string{}),
				)).
				SuccessNotificationTitle("Invitation prepared").
				Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
					ctx.ReplaceAction("review", map[string]any{"email": data["email"]})

					return nil, nil
				})),
			schemas.NewAction("review").HiddenTrigger(true).
				Modal(schemas.NewModal().Heading("Invitation preview").Icon(filament.HeroiconEnvelope)).
				Schema([]filament.Component{
					schemas.NewText("").Content(func(ctx *filament.Context) (string, error) {
						email, _ := ctx.MountArguments()["email"].(string)

						return "Prepared for " + email, nil
					}),
				}),
			schemas.NewActionGroup("more").Label("More").Schema([]filament.Component{
				schemas.NewAction("guide").Label("Team guide").Link().URL("/admin/teams?action=team-drafts-help").OpenURLInNewTab(true),
			}),
		}),
		schemas.NewAction("help").Label("Help").Outlined(true).Size("sm").Badge("New").
			Icon(filament.HeroiconArrowRight).IconPosition("after").Tooltip("View team help").
			Modal(schemas.NewModal().Heading("View help?")).URL("/admin/teams?action=team-drafts-help").OpenURLInNewTab(true),
		schemas.NewAction("home").Label("Home").Link().URL("/admin/dashboard"),
	})
}

func teamMembers() *forms.Repeater {
	name := forms.NewTextInput("name").Label("Member name").Required(true).MaxLength(80)
	role := forms.NewSelect("role").Required(true).Default("member").Options([]forms.SelectOption{
		forms.NewSelectOption("member", "Member"), forms.NewSelectOption("lead", "Team lead"),
	})
	rename := schemas.NewAction("editNameSeparately").Link().
		Modal(schemas.NewModal().Heading("Edit member name").Lazy(false).Footer([]filament.Component{
			schemas.NewAction("applyName").Submit(), schemas.NewAction("cancel").Close(),
		})).
		Schema([]filament.Component{name}).FillForm(map[string]any{"name": filament.State("name")}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data struct {
			Name string `json:"name"`
		},
		) (any, error) {
			ctx.Set("name", data.Name)
			return nil, nil
		}))
	editor := schemas.NewAction("editMember").
		Modal(schemas.NewModal().SlideOver(true).Description("Apply changes to this draft, then save the teams form.").
			UnsavedChangesAlert(true).Lazy(false).ExtraFooterActions(rename)).
		Schema([]filament.Component{name, role}).FillForm(map[string]any{"name": filament.State("name"), "role": filament.State("role")}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data teamMember) (any, error) {
			ctx.Set("name", data.Name)
			ctx.Set("role", data.Role)

			return nil, nil
		}))

	return forms.NewRepeater("members").AddActionLabel("Add member").AddBetween(true).ItemLimit(20).
		ModifyAddActionUsing(func(action *schemas.Action) *schemas.Action {
			return action.Icon(filament.HeroiconPlus).Modal(schemas.NewModal().Heading("Add a member?"))
		}).
		ModifyAddBetweenActionUsing(func(action *schemas.Action) *schemas.Action {
			return action.Label("Insert member").Icon(filament.HeroiconPlus).Modal(schemas.NewModal().Heading("Insert a member here?"))
		}).
		ModifyMoveUpActionUsing(func(action *schemas.Action) *schemas.Action {
			return action.IconButton().Icon(filament.HeroiconArrowUp).Modal(schemas.NewModal().Heading("Move this member up?"))
		}).
		ModifyMoveDownActionUsing(func(action *schemas.Action) *schemas.Action {
			return action.IconButton().Icon(filament.HeroiconArrowDown).Modal(schemas.NewModal().Heading("Move this member down?"))
		}).
		ModifyDuplicateActionUsing(func(action *schemas.Action) *schemas.Action {
			return action.Icon(filament.HeroiconDocumentDuplicate).Modal(schemas.NewModal().Heading("Duplicate this member?"))
		}).
		ModifyDeleteActionUsing(func(action *schemas.Action) *schemas.Action {
			return action.Label("Remove").Color(filament.ColorDanger).
				Modal(schemas.NewModal().Heading("Remove this member?").Lazy(false).
					Description(filament.When(filament.State("role").Is("lead"), "This removes a team lead. Save the form to apply the change.", "Save the form to apply the change.")).
					Schema([]filament.Component{schemas.NewText("Only this member is removed. The rest of your unsaved team draft is kept.")}).
					CancelActionLabel("Keep member").
					ModifyCancelActionUsing(func(action *schemas.Action) *schemas.Action { return action.Link() }).
					SubmitActionLabel("Remove member"))
		}).
		Table([]schemas.TableColumn{
			schemas.NewTableColumn("Member").MarkAsRequired(true),
			schemas.NewTableColumn("Role").MarkAsRequired(true),
			schemas.NewTableColumn("Edit"),
		}).
		Schema([]filament.Component{name, role, editor})
}
