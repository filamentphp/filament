package pages

import (
	"fmt"
	"html"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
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
					ID("subscription").
					Description("Manage your plan and invoice details.").
					AfterHeader([]filament.Component{
						schemas.NewText(filament.When(filament.State("../plan").Is("annual"), "Annual plan · £240 per year", "Monthly plan · £24 per month")).
							Key("summary").
							Visible(filament.State("../plan").IsIn("monthly", "annual")),
					}).
					Schema([]filament.Component{
						forms.NewSelect("plan").
							ID("billing-plan").
							Options([][2]string{{"monthly", "Monthly"}, {"annual", "Annual"}}).
							PrefixIcon(filament.HeroiconOutlinedCalendarDays).InlinePrefix(true).
							Required(true),
						forms.NewTextInput("company").
							Label("Company name").
							Hint("Legal name").
							HintIcon(filament.HeroiconOutlinedInformationCircle).
							HintIconTooltip("Use the name on your tax records.").
							Required(true),
						forms.NewTextInput("email").
							ID("billing-email").
							Label("Billing email").
							Email().Required(true).
							PrefixIcon(filament.HeroiconOutlinedEnvelope).InlinePrefix(true).
							PrefixIconColor(filament.ColorPrimary).
							SuffixAction(actions.NewAction("editRecipient").
								Icon(filament.HeroiconPencil).
								Modal(schemas.NewModal().Heading("Edit recipient").Lazy(false).SubmitActionLabel("Apply")).
								FillForm(map[string]any{"email": filament.State("email")}).
								Schema([]filament.Component{forms.NewTextInput("email").Label("Recipient email").Email().Required(true)}).
								Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
									ctx.Set("email", data["email"])

									return nil, nil
								}))).
							HintAction(actions.NewAction("help").
								Label("Who gets invoices?").
								Modal(schemas.NewModal().Heading("Invoice delivery").Lazy(false)).
								Schema([]filament.Component{schemas.NewText("Only the billing email receives invoices. Changing it does not change your sign-in email.")})).
							ExtraAttributes(map[string]string{"data-contact": "billing"}).
							ExtraFieldWrapperAttributes(map[string]string{"data-field": "recipient"}).
							ExtraInputAttributes(map[string]string{"aria-describedby": "invoice-note"}).
							HelperText("Use an address your accounts team can access.").
							BelowContent(filament.Between([]filament.Component{
								schemas.NewText("Invoices arrive by email.").ID("invoice-note"),
								schemas.NewText("Annual billing").Visible(filament.State("plan").Is("annual")),
							})),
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
		forms.NewForm("invoices").
			SubmitActionLabel("Save invoice settings").
			FillUsing(fillFromSession("invoices", map[string]any{})).
			SubmitUsing(saveToSession("invoices")).
			Schema([]filament.Component{
				schemas.NewSection("Invoice settings").Columns(3).Schema([]filament.Component{
					forms.NewTextInput("symbol").Label("Currency symbol").Length(1),
					forms.NewTextInput("limit").Label("Spending limit").Numeric().Mask(forms.NewMoneyMask()).StripCharacters([]string{"$", ","}).Trim(true).MinValue(0),
					forms.NewTextInput("phone").Label("Billing phone").Tel().StripCharacters([]string{" ", "-"}).
						TelRegex(`^\+?[0-9]{8,15}$`).ValidationMessages(map[string]string{"regex": "Enter 8 to 15 digits."}),
					forms.NewTextInput("card_number").Label("Card number").Mask(forms.NewMask("cardNumber")).StripCharacters(" ").MinLength(15).MaxLength(16),
					forms.NewRepeater("references").ColumnSpanFull().AddActionLabel("Add reference").Schema([]filament.Component{
						forms.NewTextInput("code").StripCharacters("-").Trim(true).Distinct().
							ValidationMessages(map[string]string{"distinct": "Use a different reference."}),
					}),
				}),
			}),
	})
}
