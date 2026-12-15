package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Sections() *filament.Page {
	headerless := filament.State("presentation").Is("headerless")

	return filament.NewPage("sections").Title("Sections").Content([]filament.Component{
		schemas.NewSection("General").
			Description("Your workspace details.").
			Schema([]filament.Component{schemas.NewText("Standard sections keep their familiar card presentation.")}),
		schemas.NewSection("").Schema([]filament.Component{
			schemas.NewText("A headerless card keeps its content without an empty heading or separator."),
		}),
		schemas.NewSection("").Description("Delivery notes").Schema([]filament.Component{
			schemas.NewText("A description can stand on its own."),
		}),
		forms.NewForm("billing").
			SubmitActionLabel("Save billing").
			FillUsing(fillFromSession("sections-billing", map[string]any{})).
			SubmitUsing(saveToSession("sections-billing")).
			Schema([]filament.Component{
				forms.NewSelect("presentation").Options([]forms.SelectOption{
					forms.NewSelectOption("card", "Standard card"),
					forms.NewSelectOption("aside", "Aside"),
					forms.NewSelectOption("headerless", "Headerless"),
				}).Default("card"),
				schemas.NewSection("Billing").
					Heading(filament.When(headerless, "", "Billing")).
					Description(filament.When(headerless, "", "Choose where invoices are sent.")).
					HeadingLevel(schemas.HeadingLevelH2).
					Aside(filament.State("presentation").Is("aside")).
					Schema([]filament.Component{
						forms.NewTextInput("billing_email").Email().Default("billing@example.com"),
						forms.NewTextInput("reference").Default("ACME-2048"),
					}),
			}),
		schemas.NewSection("Notifications").
			Description("Choose which workspace updates arrive in your inbox, including important billing and security notices.").
			Aside(true).
			Schema([]filament.Component{
				schemas.NewText("Updates are sent to your notification address."),
				schemas.NewSection("Delivery").HeadingLevel(schemas.HeadingLevelH3).Schema([]filament.Component{
					schemas.NewText("Nested sections keep their own heading semantics."),
				}),
			}),
	})
}
