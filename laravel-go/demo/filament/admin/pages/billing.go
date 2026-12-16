package pages

import (
	"fmt"
	"html"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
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
		schemas.NewSection("Recent invoices").Columns(3).
			Schema(filament.NewSchema(
				infolists.NewTextEntry("invoice_count").Counts("invoices"),
				infolists.NewTextEntry("total").Sum("invoices", "amount").Money("EUR").MoneyDivideBy(100).MoneyLocale("de-DE").Copyable(true),
				infolists.NewTextEntry("issued_at").Label("Last issued").Timezone("America/New_York").Date().DateTimeTooltip(),
				infolists.NewTextEntry("reference").Label("Latest reference").Copyable(true).
					FormatStateUsing(func(_ *filament.Context, state any) (filament.HTMLString, error) {
						return filament.HTMLString("<strong>" + html.EscapeString(fmt.Sprint(state)) + "</strong>"), nil
					}),
				infolists.NewTextEntry("services").Bulleted(true).LimitList(2).ExpandableLimitedList(true),
				infolists.NewTextEntry("terms").State("**Due** in 30 days").Markdown(true).Copyable(true),
			).Subject(filament.NewMapSubject(map[string]any{
				"invoices":  []map[string]any{{"amount": 89500}, {"amount": 33950}},
				"reference": "INV-2048",
				"issued_at": "2026-03-04T00:30:00Z",
				"services":  []string{"Hosting", "Support", "Storage"},
			}))),
	})
}
