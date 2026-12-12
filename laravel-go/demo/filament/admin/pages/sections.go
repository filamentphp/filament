package pages

import "github.com/filamentphp/filament-laravel-go"

func Sections() *filament.Page {
	headerless := filament.State("presentation").Is("headerless")

	return filament.NewPage("sections").Title("Sections").Schema([]filament.Component{
		filament.NewSection("General").
			Description("Your workspace details.").
			Schema([]filament.Component{filament.NewText("Standard sections keep their familiar card presentation.")}),
		filament.NewSection("").Schema([]filament.Component{
			filament.NewText("A headerless card keeps its content without an empty heading or separator."),
		}),
		filament.NewSection("").Description("Delivery notes").Schema([]filament.Component{
			filament.NewText("A description can stand on its own."),
		}),
		filament.NewForm("billing").
			SubmitActionLabel("Save billing").
			FillUsing(fillFromSession("sections-billing", map[string]any{})).
			SubmitUsing(saveToSession("sections-billing")).
			Schema([]filament.Component{
				filament.NewSelect("presentation").Options([]filament.SelectOption{
					filament.NewSelectOption("card", "Standard card"),
					filament.NewSelectOption("aside", "Aside"),
					filament.NewSelectOption("headerless", "Headerless"),
				}).Default("card"),
				filament.NewSection("Billing").
					Heading(filament.When(headerless, "", "Billing")).
					Description(filament.When(headerless, "", "Choose where invoices are sent.")).
					HeadingLevel(filament.HeadingLevelH2).
					Aside(filament.State("presentation").Is("aside")).
					Schema([]filament.Component{
						filament.NewTextInput("billing_email").Email().Default("billing@example.com"),
						filament.NewTextInput("reference").Default("ACME-2048"),
					}),
			}),
		filament.NewSection("Notifications").
			Description("Choose which workspace updates arrive in your inbox, including important billing and security notices.").
			Aside(true).
			Schema([]filament.Component{
				filament.NewText("Updates are sent to your notification address."),
				filament.NewSection("Delivery").HeadingLevel(filament.HeadingLevelH3).Schema([]filament.Component{
					filament.NewText("Nested sections keep their own heading semantics."),
				}),
			}),
	})
}
