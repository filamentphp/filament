package pages

import "github.com/filamentphp/filament-laravel-go"

func Teams() *filament.Page {
	return filament.NewPage("teams").Title("Teams").Schema([]filament.Component{
		filament.NewSection("Workspace teams").
			Description("Organize your teams and the people in each one.").
			Schema([]filament.Component{
				filament.NewForm("teams").
					SubmitActionLabel("Save teams").
					FillUsing(fillFromSession("workspace-teams", map[string]any{
						"teams": []map[string]any{{
							"name":    "Engineering",
							"members": []map[string]any{{"name": "Ada Lovelace", "role": "lead"}},
						}},
					})).
					SubmitUsing(saveToSession("workspace-teams")).
					Schema([]filament.Component{
						filament.NewRepeater("teams").AddActionLabel("Add team").ItemLimit(10).
							Schema([]filament.Component{
								filament.NewTextInput("name").Label("Team name").Required(true).MaxLength(80),
								filament.NewRepeater("members").AddActionLabel("Add member").ItemLimit(20).Columns(2).
									Schema([]filament.Component{
										filament.NewTextInput("name").Label("Member name").Required(true).MaxLength(80),
										filament.NewSelect("role").Required(true).Default("member").Options([]filament.SelectOption{
											filament.NewSelectOption("member", "Member"),
											filament.NewSelectOption("lead", "Team lead"),
										}),
									}),
							}),
					}),
			}),
	})
}
