package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Contact() *filament.Page {
	return filament.NewPage("contact").Title("Contact").Content([]filament.Component{
		forms.NewForm("contact").
			SubmitActionLabel("Save contact").
			FillUsing(fillFromSession("contact", map[string]any{
				"first_name": "Ada", "last_name": "Lovelace", "email": "ada@example.com",
			})).
			SubmitUsing(saveToSession("contact")).
			Schema([]filament.Component{
				schemas.NewSection("Contact details").
					Description("Who should receive updates about this workspace?").
					Schema([]filament.Component{
						schemas.NewFlex([]filament.Component{
							forms.NewTextInput("first_name").Required(true),
							forms.NewTextInput("last_name").Required(true).Grow(false),
						}).From(filament.BreakpointMd),
						forms.NewTextInput("email").Email().Required(true),
					}),
			}),
	})
}
