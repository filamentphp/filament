use filament::Page;
use filament::expression::{state, when};
use filament::forms::{Form, Select, TextInput};
use filament::schemas::{Component, HeadingLevel, Section, Text};
use serde_json::{Value, json};

pub fn page() -> Page {
    Page::new("sections").title("Sections").content([
        Component::from(
            Section::new("General")
                .description("Your workspace details.")
                .schema([Text::new(
                    "Standard sections keep their familiar card presentation.",
                )]),
        ),
        Section::new("")
            .schema([Text::new(
                "A headerless card keeps its content without an empty heading or separator.",
            )])
            .into(),
        Section::new("")
            .description("Delivery notes")
            .schema([Text::new("A description can stand on its own.")])
            .into(),
        Form::new("billing")
            .submit_action_label("Save billing")
            .fill_using(|context| async move {
                let billing = context
                    .request()
                    .session()?
                    .get::<Value>("sections-billing");
                Ok(billing.unwrap_or_else(|| json!({})))
            })
            .submit_using(|context, data: Value| async move {
                context.request().session()?.put("sections-billing", data);
                Ok(())
            })
            .schema([
                Component::from(
                    Select::new("presentation")
                        .options([
                            ("card", "Standard card"),
                            ("aside", "Aside"),
                            ("headerless", "Headerless"),
                        ])
                        .default("card"),
                ),
                Section::new("Billing")
                    .heading(when(state("presentation").is("headerless"), "", "Billing"))
                    .description(when(
                        state("presentation").is("headerless"),
                        "",
                        "Choose where invoices are sent.",
                    ))
                    .heading_level(HeadingLevel::H2)
                    .aside(state("presentation").is("aside"))
                    .schema([
                        TextInput::new("billing_email")
                            .email()
                            .default("billing@example.com"),
                        TextInput::new("reference").default("ACME-2048"),
                    ])
                    .into(),
            ])
            .into(),
        Section::new("Notifications")
            .description(
                "Choose which workspace updates arrive in your inbox, including important \
                billing and security notices.",
            )
            .aside(true)
            .schema([
                Component::from(Text::new("Updates are sent to your notification address.")),
                Section::new("Delivery")
                    .heading_level(HeadingLevel::H3)
                    .schema([Text::new(
                        "Nested sections keep their own heading semantics.",
                    )])
                    .into(),
            ])
            .into(),
    ])
}
