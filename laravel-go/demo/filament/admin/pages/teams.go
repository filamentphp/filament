package pages

import "github.com/filamentphp/filament-laravel-go"

const teamsKey = "workspace-teams"

type teamMember struct {
	Name string `json:"name"`
	Role string `json:"role"`
}

type team struct {
	Name    string       `json:"name"`
	Members []teamMember `json:"members"`
}

type workspace struct {
	Teams []team `json:"teams"`
}

func Teams() *filament.Page {
	form := filament.NewForm("teams").
		FillUsing(func(ctx *filament.Context) (any, error) {
			if saved, ok := ctx.Request().Session().Value[workspace](teamsKey); ok {
				return saved, nil
			}

			return workspace{Teams: []team{{Name: "Engineering", Members: []teamMember{{Name: "Ada Lovelace", Role: "lead"}}}}}, nil
		}).
		Schema([]filament.Component{
			filament.NewRepeater("teams").AddActionLabel("Add team").MaxItems(10).Schema([]filament.Component{
				filament.NewTextInput("name").Label("Team name").Required(true).MaxLength(80),
				teamMembers(),
			}),
		}).
		SubmitActionLabel("Save teams").
		SubmitUsing(func(ctx *filament.Context, data workspace) error {
			ctx.Request().Session().Put(teamsKey, data)
			return nil
		})

	return filament.NewPage("teams").Title("Teams").Schema([]filament.Component{
		filament.NewSection("Workspace teams").Description("Organize your teams and the people in each one.").Schema([]filament.Component{
			form,
			filament.NewSection("Schema buttons").Schema(filament.NewSchema([]filament.Component{
				filament.NewAction("reset-teams").Label("Reset demo").
					ModalHeading("Reset the demo?").ModalDescription("Discard saved demo teams and reload this page to see the defaults.").
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.Request().Session().Forget(teamsKey)
						return nil, nil
					})),
				filament.NewAction("view-settings").Link().URL("/admin/settings"),
				filament.NewAction("open-dashboard").IconButton().Icon("arrow-right").URL("/admin/dashboard"),
			}).Columns(3)),
			filament.NewAction("team-drafts-help").Label("How team drafts work").
				Modal(filament.NewModal().Lazy(false)).ModalHeading("Working with team drafts").Schema([]filament.Component{
				filament.NewText("Member editors update only your unsaved team draft. The nested name editor updates only the member editor."),
				filament.NewText("Apply the member changes, then choose Save teams to keep them. Cancel an editor to leave its owner draft unchanged."),
			}),
		}),
	})
}

func teamMembers() *filament.Repeater {
	name := filament.NewTextInput("name").Label("Member name").Required(true).MaxLength(80)
	role := filament.NewSelect("role").Required(true).Default("member").Options([]filament.SelectOption{
		filament.NewSelectOption("member", "Member"), filament.NewSelectOption("lead", "Team lead"),
	})
	rename := filament.NewAction("editNameSeparately").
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
		Schema([]filament.Component{name, role, rename}).FillForm(map[string]any{"name": filament.State("name"), "role": filament.State("role")}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data teamMember) (any, error) {
			ctx.Set("name", data.Name)
			ctx.Set("role", data.Role)

			return nil, nil
		}))

	return filament.NewRepeater("members").AddActionLabel("Add member").AddBetween(true).MaxItems(20).
		AddActionUsing(func(action *filament.Action) *filament.Action {
			return action.Icon("plus").ModalHeading("Add a member?")
		}).
		AddBetweenActionUsing(func(action *filament.Action) *filament.Action {
			return action.Label("Insert member").Icon("plus").ModalHeading("Insert a member here?")
		}).
		MoveUpActionUsing(func(action *filament.Action) *filament.Action {
			return action.IconButton().Icon("arrow-up").ModalHeading("Move this member up?")
		}).
		MoveDownActionUsing(func(action *filament.Action) *filament.Action {
			return action.IconButton().Icon("arrow-down").ModalHeading("Move this member down?")
		}).
		DuplicateActionUsing(func(action *filament.Action) *filament.Action {
			return action.Icon("copy").ModalHeading("Duplicate this member?")
		}).
		DeleteActionUsing(func(action *filament.Action) *filament.Action {
			return action.Label("Remove").Color(filament.ColorDanger).Modal(filament.NewModal().Heading("Remove this member?").Lazy(false).
				Description(filament.When(filament.State("role").Is("lead"), "This removes a team lead. Save the form to apply the change.", "Save the form to apply the change.")).
				Schema([]filament.Component{filament.NewText("Only this member is removed. The rest of your unsaved team draft is kept.")}).
				Footer([]filament.Component{filament.NewAction("keep-member").Link().Close(), filament.NewAction("remove-member").Color(filament.ColorDanger).Submit()}))
		}).
		Schema(filament.NewSchema([]filament.Component{name, role, editor}).Columns(2))
}
