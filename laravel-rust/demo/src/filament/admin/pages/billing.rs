use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{Form, Mask, Repeater, Select, TextInput};
use filament::infolists::TextEntry;
use filament::schemas::{Method, Modal, Section, Text};
use filament::{Color, Context, Heroicon, HtmlString, Page, Schema};
use serde::Deserialize;
use serde_json::{Value, json};

#[derive(Deserialize)]
struct Recipient {
    email: String,
}

pub fn page() -> Page {
    let invoices = Schema::new([
        TextEntry::new("invoice_count").counts("invoices"),
        TextEntry::new("total")
            .sum("invoices", "amount")
            .money("EUR")
            .money_divide_by(100)
            .money_locale("de-DE")
            .copyable(true),
        TextEntry::new("issued_at")
            .label("Last issued")
            .timezone("America/New_York")
            .date()
            .date_time_tooltip(),
        TextEntry::new("reference")
            .label("Latest reference")
            .copyable(true)
            .format_state_using(|_, state| async move {
                let reference = state
                    .as_str()
                    .unwrap_or_default()
                    .replace('&', "&amp;")
                    .replace('<', "&lt;")
                    .replace('>', "&gt;");
                Ok(HtmlString::new(format!("<strong>{reference}</strong>")))
            }),
        TextEntry::new("services")
            .bulleted(true)
            .limit_list(2)
            .expandable_limited_list(true),
        TextEntry::new("terms")
            .state("**Due** in 30 days")
            .markdown(true)
            .copyable(true),
    ])
    .subject(json!({
        "invoices": [{"amount": 89_500}, {"amount": 33_950}],
        "reference": "INV-2048",
        "issued_at": "2026-03-04T00:30:00Z",
        "services": ["Hosting", "Support", "Storage"],
    }));

    let edit_recipient = Action::new("editRecipient")
        .icon(Heroicon::Pencil)
        .modal(
            Modal::new()
                .heading("Edit recipient")
                .lazy(false)
                .submit_action_label("Apply"),
        )
        .fill_form([("email", state("email"))])
        .schema([TextInput::new("email")
            .label("Recipient email")
            .email()
            .required(true)])
        .action(Method::write(
            |context: Context, data: Recipient| async move {
                context.set("email", data.email);
                Ok(())
            },
        ));
    let help = Action::new("help")
        .label("Who gets invoices?")
        .modal(Modal::new().heading("Invoice delivery").lazy(false))
        .schema([
            "Only the billing email receives invoices. Changing it does not change your sign-in email.",
        ]);

    Page::new("billing").title("Billing").content((
        Form::new("billing")
            .submit_action_label("Save billing details")
            .fill_using(|context| async move {
                let billing = context.request().session()?.get::<Value>("billing");
                Ok(billing.unwrap_or_else(|| {
                    json!({
                        "plan": "monthly",
                        "company": "Acme Studio",
                        "email": "accounts@example.com",
                    })
                }))
            })
            .submit_using(|context, data: Value| async move {
                context.request().session()?.put("billing", data);
                Ok(())
            })
            .schema([Section::new("Subscription")
                .key("subscription")
                .id("subscription")
                .description("Manage your plan and invoice details.")
                .after_header([Text::new(when(
                    state("../plan").is("annual"),
                    "Annual plan · £240 per year",
                    "Monthly plan · £24 per month",
                ))
                .key("summary")
                .visible(state("../plan").is_in(["monthly", "annual"]))])
                .schema((
                    Select::new("plan")
                        .id("billing-plan")
                        .options([("monthly", "Monthly"), ("annual", "Annual")])
                        .prefix_icon(Heroicon::OutlinedCalendarDays)
                        .inline_prefix(true)
                        .required(true),
                    TextInput::new("company")
                        .label("Company name")
                        .hint("Legal name")
                        .hint_icon(Heroicon::OutlinedInformationCircle)
                        .hint_icon_tooltip("Use the name on your tax records.")
                        .required(true),
                    TextInput::new("email")
                        .id("billing-email")
                        .label("Billing email")
                        .email()
                        .required(true)
                        .prefix_icon(Heroicon::OutlinedEnvelope)
                        .inline_prefix(true)
                        .prefix_icon_color(Color::Primary)
                        .suffix_action(edit_recipient)
                        .hint_action(help)
                        .extra_attributes([("data-contact", "billing")])
                        .extra_field_wrapper_attributes([("data-field", "recipient")])
                        .extra_input_attributes([("aria-describedby", "invoice-note")])
                        .helper_text("Use an address your accounts team can access.")
                        .below_content(Schema::between([
                            Text::new("Invoices arrive by email.").id("invoice-note"),
                            Text::new("Annual billing").visible(state("plan").is("annual")),
                        ])),
                ))
                .footer(HtmlString::new(
                    r#"<strong>Prices exclude tax.</strong> Check your <a href="/admin/contact">contact details</a> before ordering."#,
                ))]),
        Section::new("Recent invoices").columns(3).schema(invoices),
        invoice_settings(),
    ))
}

fn invoice_settings() -> Form {
    Form::new("invoices")
        .submit_action_label("Save invoice settings")
        .fill_using(
            |context| async move { Ok(context.request().session()?.get::<Value>("invoices")) },
        )
        .submit_using(|context, data: Value| async move {
            context.request().session()?.put("invoices", data);
            Ok(())
        })
        .schema([Section::new("Invoice settings").columns(3).schema((
            TextInput::new("symbol").label("Currency symbol").length(1),
            TextInput::new("limit")
                .label("Spending limit")
                .numeric()
                .mask(Mask::money())
                .strip_characters(["$", ","])
                .trim(true)
                .min_value(0),
            TextInput::new("phone")
                .label("Billing phone")
                .tel()
                .strip_characters([" ", "-"])
                .tel_regex(r"^\+?[0-9]{8,15}$")
                .validation_messages([("regex", "Enter 8 to 15 digits.")]),
            TextInput::new("card_number")
                .label("Card number")
                .mask(Mask::new("cardNumber"))
                .strip_characters(" ")
                .min_length(15)
                .max_length(16),
            Repeater::new("references")
                .column_span_full()
                .add_action_label("Add reference")
                .schema([TextInput::new("code")
                    .strip_characters("-")
                    .trim(true)
                    .distinct()
                    .validation_messages([("distinct", "Use a different reference.")])]),
        ))])
}
