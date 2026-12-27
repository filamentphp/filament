use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{Form, Select, TextInput};
use filament::schemas::{HeadingLevel, Section, Text};
use filament::{Color, Heroicon, Page};
use serde_json::{Value, json};

pub fn page() -> Page {
    Page::new("sections").title("Sections").content((
        Section::new("General")
            .description("Your workspace details.")
            .schema([Text::new(
                "Standard sections keep their familiar card presentation.",
            )]),
        Section::new("").schema([Text::new(
            "A headerless card keeps its content without an empty heading or separator.",
        )]),
        Section::new("")
            .description("Delivery notes")
            .schema([Text::new("A description can stand on its own.")]),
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
            .schema((
                Select::new("presentation")
                    .options([
                        ("card", "Standard card"),
                        ("aside", "Aside"),
                        ("headerless", "Headerless"),
                    ])
                    .default("card"),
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
                    ]),
            )),
        Section::new("Notifications")
            .description(
                "Choose which workspace updates arrive in your inbox, including important \
                billing and security notices.",
            )
            .aside(true)
            .schema((
                Text::new("Updates are sent to your notification address."),
                Section::new("Delivery")
                    .heading_level(HeadingLevel::H3)
                    .compact(true)
                    .secondary(true)
                    .schema([Text::new(
                        "Nested sections keep their own heading semantics.",
                    )]),
            )),
        Section::new("Cart")
            .description("The items you have selected for purchase.")
            .icon(Heroicon::ShoppingBag)
            .icon_color(Color::Primary)
            .after_header([Action::new("clearCart").link()])
            .schema([Text::new("Your cart is empty.")])
            .footer([Text::new("Prices exclude tax.")]),
        Section::new("Advanced")
            .key("advanced")
            .collapsed(true)
            .persist_collapsed(true)
            .schema([Text::new(
                "Collapsed sections remember the choice in this browser.",
            )]),
        Section::new("")
            .label("Shipping address")
            .after_label([Text::new("Optional").badge(true)])
            .contained(false)
            .divided(true)
            .schema([Text::new("12 Market Street"), Text::new("Leeds, LS1 6DT")]),
    ))
}
