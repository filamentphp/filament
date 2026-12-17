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
			Label(func(ctx *filament.Context) (filament.HTMLString, error) {
				if ctx.String("/mode") == "edit" {
					return "<strong>Contact</strong>", nil
				}

				return "<em>Updated contact</em>", nil
			}).
			Contained(func(ctx *filament.Context) (bool, error) {
				return ctx.String("/mode") == "edit", nil
			}).
			HiddenLabel(func(ctx *filament.Context) (bool, error) {
				return ctx.String("/mode") == "view", nil
			}).
			MarkAsRequired(func(ctx *filament.Context) (bool, error) {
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
					HiddenLabel(filament.State("/mode").Is("view")).
					MarkAsRequired(filament.State("/mode").Is("edit")).
					Schema([]filament.Component{
						forms.NewTextInput("city").Required(true).Default("Paris"),
					}),
			}),
		schemas.NewFieldset(filament.HTMLString("<strong>Defaults</strong>")).Key("defaults").
			HiddenLabel(filament.State("/mode").Is("view")).HiddenLabel(false).
			MarkAsRequired(filament.State("/mode").Is("edit")).MarkAsRequired(false).
			Schema([]filament.Component{
				schemas.NewText("Default columns"),
				schemas.NewFieldset("").Key("empty"),
			}),
		schemas.NewFieldset("Server hidden").Key("secret").Hidden(true).StatePath("secret").
			Schema([]filament.Component{forms.NewTextInput("token").Default("server")}),
	)})
}
