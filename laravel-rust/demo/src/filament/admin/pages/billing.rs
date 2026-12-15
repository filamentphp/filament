use filament::Page;
use filament::expression::{state, when};
use filament::forms::{Form, Select, TextInput};
use filament::schemas::{Component, Section, Text};
use serde_json::{Value, json};

pub fn page() -> Page {
    Page::new("billing")
        .title("Billing")
        .content([Form::new("billing")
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
                .after_header([Text::new("")
                    .content(when(
                        state("../plan").is("annual"),
                        "Annual plan · £240 per year",
                        "Monthly plan · £24 per month",
                    ))
                    .key("summary")
                    .visible(state("../plan").is_in(["monthly", "annual"]))])
                .schema([
                    Component::from(
                        Select::new("plan")
                            .options([("monthly", "Monthly"), ("annual", "Annual")])
                            .required(true),
                    ),
                    TextInput::new("company")
                        .label("Company name")
                        .required(true)
                        .into(),
                    TextInput::new("email")
                        .label("Billing email")
                        .email()
                        .required(true)
                        .into(),
                ])
                .footer([Text::new(
                    "Prices exclude tax. Your invoice will show the final total.",
                )])])])
}
