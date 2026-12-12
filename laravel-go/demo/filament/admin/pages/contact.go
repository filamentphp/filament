package pages

import "github.com/filamentphp/filament-laravel-go"

func Contact() *filament.Page {
	return filament.NewPage("contact").Title("Contact").Schema([]filament.Component{
		filament.NewForm("contact").
			SubmitActionLabel("Save contact").
			FillUsing(fillFromSession("contact", map[string]any{
				"first_name": "Ada", "last_name": "Lovelace", "email": "ada@example.com",
			})).
			SubmitUsing(saveToSession("contact")).
			Schema([]filament.Component{
				filament.NewSection("Contact details").
					Description("Who should receive updates about this workspace?").
					Columns(filament.Columns{"md": 2}).
					Schema([]filament.Component{
						filament.NewTextInput("first_name").Required(true),
						filament.NewTextInput("last_name").Required(true),
						filament.NewTextInput("email").Email().Required(true).ColumnSpanFull(),
					}),
			}),
	})
}
