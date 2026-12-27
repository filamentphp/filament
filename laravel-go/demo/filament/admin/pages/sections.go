package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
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
				forms.NewSelect("presentation").Options([][2]string{
					{"card", "Standard card"},
					{"aside", "Aside"},
					{"headerless", "Headerless"},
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
				schemas.NewSection("Delivery").HeadingLevel(schemas.HeadingLevelH3).Compact(true).Secondary(true).Schema([]filament.Component{
					schemas.NewText("Nested sections keep their own heading semantics."),
				}),
			}),
		schemas.NewSection("Cart").
			Description("The items you have selected for purchase.").
			Icon(filament.HeroiconShoppingBag).
			IconColor(filament.ColorPrimary).
			AfterHeader([]filament.Component{actions.NewAction("clearCart").Link()}).
			Schema([]filament.Component{schemas.NewText("Your cart is empty.")}).
			Footer([]filament.Component{schemas.NewText("Prices exclude tax.")}),
		schemas.NewSection("Advanced").
			Key("advanced").
			Collapsed(true).
			PersistCollapsed(true).
			Schema([]filament.Component{schemas.NewText("Collapsed sections remember the choice in this browser.")}),
		schemas.NewSection("").
			Label("Shipping address").
			AfterLabel([]filament.Component{schemas.NewText("Optional").Badge(true)}).
			Contained(false).
			Divided(true).
			Schema([]filament.Component{
				schemas.NewText("12 Market Street"),
				schemas.NewText("Leeds, LS1 6DT"),
			}),
	})
}
