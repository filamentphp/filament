package pages

import "github.com/filamentphp/filament-laravel-go"

func Billing() *filament.Page {
	return filament.NewPage("billing").Title("Billing").Schema([]filament.Component{
		filament.NewForm("billing").
			SubmitActionLabel("Save billing details").
			FillUsing(fillFromSession("billing", map[string]any{
				"plan": "monthly", "company": "Acme Studio", "email": "accounts@example.com",
			})).
			SubmitUsing(saveToSession("billing")).
			Schema([]filament.Component{
				filament.NewSection("Subscription").
					Key("subscription").
					Description("Manage your plan and invoice details.").
					Header([]filament.Component{
						filament.NewText("").
							Content(filament.When(filament.State("../plan").Is("annual"), "Annual plan · £240 per year", "Monthly plan · £24 per month")).
							Key("summary").
							Visible(filament.State("../plan").IsIn("monthly", "annual")),
					}).
					Schema([]filament.Component{
						filament.NewSelect("plan").Options([]filament.SelectOption{
							filament.NewSelectOption("monthly", "Monthly"),
							filament.NewSelectOption("annual", "Annual"),
						}).Required(true),
						filament.NewTextInput("company").Label("Company name").Required(true),
						filament.NewTextInput("email").Label("Billing email").Email().Required(true),
					}).
					Footer([]filament.Component{
						filament.NewText("Prices exclude tax. Your invoice will show the final total."),
					}),
			}),
	})
}
