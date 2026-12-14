package pages

import "github.com/filamentphp/filament-laravel-go"

const teamsKey = "workspace-teams"

type teamMember struct {
	Name string `json:"name"`
	Role string `json:"role"`
}

func Teams() *filament.Page {
	form := filament.NewForm("teams").
		SubmitActionLabel("Save teams").
		FillUsing(fillFromSession(teamsKey, map[string]any{
			"teams": []map[string]any{{
				"name":    "Engineering",
				"members": []map[string]any{{"name": "Ada Lovelace", "role": "lead"}},
			}},
		})).
		SubmitUsing(saveToSession(teamsKey)).
		Schema([]filament.Component{
			filament.NewRepeater("teams").AddActionLabel("Add team").ItemLimit(10).Schema([]filament.Component{
				filament.NewTextInput("name").Label("Team name").Required(true).MaxLength(80),
				teamMembers(),
			}),
		})

	return filament.NewPage("teams").Title("Teams").Schema([]filament.Component{
		filament.NewSection("Workspace teams").Description("Organize your teams and the people in each one.").Schema([]filament.Component{
			form,
			teamShortcuts(),
			filament.NewSection("Demo controls").Columns(3).Schema([]filament.Component{
				filament.NewAction("reset-teams").Label("Reset demo").RequiresConfirmation(true).
					ModalHeading("Reset the demo?").ModalDescription("Discard saved demo teams and reload this page to see the defaults.").
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.Request().Session().Forget(teamsKey)
						return nil, nil
					})),
				filament.NewAction("view-projects").Link().URL("/admin/projects"),
				filament.NewAction("open-dashboard").IconButton().Icon(filament.HeroiconArrowRight).URL("/admin/dashboard"),
			}),
			filament.NewAction("team-drafts-help").Label("How team drafts work").OpenFromURL(true).
				Modal(filament.NewModal().Lazy(false)).ModalHeading("Working with team drafts").Schema([]filament.Component{
				filament.NewText("Member editors update only your unsaved team draft. The nested name editor updates only the member editor."),
				filament.NewText("Apply the member changes, then choose Save teams to keep them. Cancel an editor to leave its owner draft unchanged."),
			}),
		}),
	})
}

func teamShortcuts() *filament.ActionGroup {
	return filament.NewActionGroup("shortcuts").Label("Shortcuts").ButtonGroup(true).Schema([]filament.Component{
		filament.NewActionGroup("tools").Label("Team tools").Schema([]filament.Component{
			filament.NewAction("invite").Label("Invite member").Icon(filament.HeroiconPlus).OpenFromURL(true).
				Schema([]filament.Component{filament.NewTextInput("email").Label("Email").Email().Required(true)}).
				Modal(filament.NewModal().Heading("Invite member").Width("lg").StickyFooter(true).CloseButton(true).
					Description("Preview an invitation without sending an email.").
					Eyebrow("Team access").SubmitActionLabel("Invite").ExtraFooterActions(
					filament.NewAction("another").Label("Invite and add another").Submit().CreateAnother([]string{}),
				)).
				SuccessNotificationTitle("Invitation prepared").
				Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
					ctx.ReplaceAction("review", map[string]any{"email": data["email"]})

					return nil, nil
				})),
			filament.NewAction("review").Trigger(false).
				Modal(filament.NewModal().Heading("Invitation preview").Icon(filament.HeroiconEnvelope)).
				Schema([]filament.Component{
					filament.NewText("").Content(func(ctx *filament.Context) (string, error) {
						email, _ := ctx.MountArguments()["email"].(string)

						return "Prepared for " + email, nil
					}),
				}),
			filament.NewActionGroup("more").Label("More").Schema([]filament.Component{
				filament.NewAction("guide").Label("Team guide").Link().URL("/admin/teams?action=team-drafts-help").OpenURLInNewTab(true),
			}),
		}),
		filament.NewAction("help").Label("Help").Outlined(true).Size("sm").Badge("New").
			Icon(filament.HeroiconArrowRight).IconPosition("after").Tooltip("View team help").
			RequiresConfirmation(true).ModalHeading("View help?").URL("/admin/teams?action=team-drafts-help").OpenURLInNewTab(true),
		filament.NewAction("home").Label("Home").Link().URL("/admin/dashboard"),
	})
}

func teamMembers() *filament.Repeater {
	name := filament.NewTextInput("name").Label("Member name").Required(true).MaxLength(80)
	role := filament.NewSelect("role").Required(true).Default("member").Options([]filament.SelectOption{
		filament.NewSelectOption("member", "Member"), filament.NewSelectOption("lead", "Team lead"),
	})
	rename := filament.NewAction("editNameSeparately").Link().
		Modal(filament.NewModal().Heading("Edit member name").Lazy(false).Footer([]filament.Component{
			filament.NewAction("applyName").Submit(), filament.NewAction("cancel").Close(),
		})).
		Schema([]filament.Component{name}).FillForm(map[string]any{"name": filament.State("name")}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data struct {
			Name string `json:"name"`
		}) (any, error) {
			ctx.Set("name", data.Name)
			return nil, nil
		}))
	editor := filament.NewAction("editMember").
		Modal(filament.NewModal().SlideOver(true).Description("Apply changes to this draft, then save the teams form.").UnsavedChangesAlert(true).Lazy(false)).
		ExtraModalFooterActions(rename).
		Schema([]filament.Component{name, role}).FillForm(map[string]any{"name": filament.State("name"), "role": filament.State("role")}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data teamMember) (any, error) {
			ctx.Set("name", data.Name)
			ctx.Set("role", data.Role)

			return nil, nil
		}))

	return filament.NewRepeater("members").AddActionLabel("Add member").AddBetween(true).ItemLimit(20).
		AddActionUsing(func(action *filament.Action) *filament.Action {
			return action.Icon(filament.HeroiconPlus).ModalHeading("Add a member?")
		}).
		AddBetweenActionUsing(func(action *filament.Action) *filament.Action {
			return action.Label("Insert member").Icon(filament.HeroiconPlus).ModalHeading("Insert a member here?")
		}).
		MoveUpActionUsing(func(action *filament.Action) *filament.Action {
			return action.IconButton().Icon(filament.HeroiconArrowUp).ModalHeading("Move this member up?")
		}).
		MoveDownActionUsing(func(action *filament.Action) *filament.Action {
			return action.IconButton().Icon(filament.HeroiconArrowDown).ModalHeading("Move this member down?")
		}).
		DuplicateActionUsing(func(action *filament.Action) *filament.Action {
			return action.Icon(filament.HeroiconDocumentDuplicate).ModalHeading("Duplicate this member?")
		}).
		DeleteActionUsing(func(action *filament.Action) *filament.Action {
			return action.Label("Remove").Icon(filament.HeroiconTrash).Color(filament.ColorDanger).Modal(filament.NewModal().Heading("Remove this member?").Lazy(false).
				Description(filament.When(filament.State("role").Is("lead"), "This removes a team lead. Save the form to apply the change.", "Save the form to apply the change.")).
				Schema([]filament.Component{filament.NewText("Only this member is removed. The rest of your unsaved team draft is kept.")})).
				ModalCancelActionLabel("Keep member").
				ModalCancelActionUsing(func(action *filament.Action) *filament.Action { return action.Link() }).
				ModalSubmitActionLabel("Remove member")
		}).
		Columns(2).Schema([]filament.Component{name, role, editor})
}
