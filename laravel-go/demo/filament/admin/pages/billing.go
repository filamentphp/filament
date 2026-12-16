package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Billing() *filament.Page {
	return filament.NewPage("billing").Title("Billing").Content([]filament.Component{
		forms.NewForm("billing").
			SubmitActionLabel("Save billing details").
			FillUsing(fillFromSession("billing", map[string]any{
				"plan": "monthly", "company": "Acme Studio", "email": "accounts@example.com",
			})).
			SubmitUsing(saveToSession("billing")).
			Schema([]filament.Component{
				schemas.NewSection("Subscription").
					Key("subscription").
					Description("Manage your plan and invoice details.").
					AfterHeader([]filament.Component{
						schemas.NewText(filament.When(filament.State("../plan").Is("annual"), "Annual plan · £240 per year", "Monthly plan · £24 per month")).
							Key("summary").
							Visible(filament.State("../plan").IsIn("monthly", "annual")),
					}).
					Schema([]filament.Component{
						forms.NewSelect("plan").Options([][2]string{
							{"monthly", "Monthly"},
							{"annual", "Annual"},
						}).Required(true),
						forms.NewTextInput("company").Label("Company name").Required(true),
						forms.NewTextInput("email").Label("Billing email").Email().Required(true),
					}).
					Footer([]filament.Component{
						schemas.NewText(filament.HTMLString(`<strong>Prices exclude tax.</strong> Check your <a href="/admin/contact">contact details</a> before ordering.`)),
					}),
			}),
	})
}
