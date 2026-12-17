package filament_test

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func fieldsetsConformancePage() *filament.Page {
	return filament.NewPage("fieldsets").Content([]filament.Component{recordingConformanceForm("fieldsets",
		forms.NewTextInput("mode").Default("edit").Live(true),
		schemas.NewFieldset("Replaced").
			Label(func(ctx *filament.Context) (string, error) {
				if ctx.String("/mode") == "edit" {
					return "Contact", nil
				}

				return "Updated contact", nil
			}).
			Contained(func(ctx *filament.Context) (bool, error) {
				return ctx.String("/mode") == "edit", nil
			}).
			Key("contact").StatePath("contact").
			Columns(filament.Columns{"default": 1, "md": 3}).
			Disabled(filament.State("/mode").Is("locked")).
			Hidden(filament.State("/mode").Is("hidden")).
			Schema([]filament.Component{
				forms.NewTextInput("name").Required(true).Default("Ada"),
				infolists.NewTextEntry("plan").State("Team"),
				schemas.NewFieldset(filament.When(filament.State("/mode").Is("edit"), "Address", "Location")).
					Key("address").StatePath("address").Contained(false).Columns(1).
					Schema([]filament.Component{
						forms.NewTextInput("city").Required(true).Default("Paris"),
					}),
			}),
		schemas.NewFieldset("Defaults").Key("defaults").Schema([]filament.Component{
			schemas.NewText("Default columns"),
		}),
		schemas.NewFieldset("Server hidden").Key("secret").Hidden(true).StatePath("secret").
			Schema([]filament.Component{forms.NewTextInput("token").Default("server")}),
	)})
}
