use filament::expression::{state, when};
use filament::forms::{Form, Select, TextInput};
use filament::infolists::TextEntry;
use filament::schemas::{Section, Text};
use filament::{HtmlString, Page, Schema};
use serde_json::{Value, json};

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
                        .options([("monthly", "Monthly"), ("annual", "Annual")])
                        .required(true),
                    TextInput::new("company")
                        .label("Company name")
                        .required(true),
                    TextInput::new("email")
                        .label("Billing email")
                        .email()
                        .required(true),
                ))
                .footer([Text::new(HtmlString::new(
                    r#"<strong>Prices exclude tax.</strong> Check your <a href="/admin/contact">contact details</a> before ordering."#,
                ))])]),
        Section::new("Recent invoices").columns(3).schema(invoices),
    ))
}
