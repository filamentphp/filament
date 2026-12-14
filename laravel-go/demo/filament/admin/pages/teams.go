package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Teams() *filament.Page {
	return filament.NewPage("teams").Title("Teams").Schema([]filament.Component{
		schemas.NewSection("Workspace teams").
			Description("Organize your teams and the people in each one.").
			Schema([]filament.Component{
				forms.NewForm("teams").
					SubmitActionLabel("Save teams").
					FillUsing(fillFromSession("workspace-teams", map[string]any{
						"teams": []map[string]any{{
							"name":    "Engineering",
							"members": []map[string]any{{"name": "Ada Lovelace", "role": "lead"}},
						}},
					})).
					SubmitUsing(saveToSession("workspace-teams")).
					Schema([]filament.Component{
						forms.NewRepeater("teams").AddActionLabel("Add team").ItemLimit(10).
							Schema([]filament.Component{
								forms.NewTextInput("name").Label("Team name").Required(true).MaxLength(80),
								forms.NewRepeater("members").AddActionLabel("Add member").ItemLimit(20).
									Table([]schemas.TableColumn{
										schemas.NewTableColumn("Member").MarkAsRequired(true),
										schemas.NewTableColumn("Role").MarkAsRequired(true),
									}).
									Schema([]filament.Component{
										forms.NewTextInput("name").Label("Member name").Required(true).MaxLength(80),
										forms.NewSelect("role").Required(true).Default("member").Options([]forms.SelectOption{
											forms.NewSelectOption("member", "Member"),
											forms.NewSelectOption("lead", "Team lead"),
										}),
									}),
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
					}),
			}),
	})
}
