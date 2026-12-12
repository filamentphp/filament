use std::sync::Arc;

use filament::expression::{state, when};
use filament::forms::{Alignment, TextInput};
use filament::schema::{Component, CustomComponent, Entry, Text};
use filament::{Context, Page};
use serde_json::{Value, json};

pub(super) fn page() -> Page {
    let received = Arc::default();
    let form = super::recording_into(
        "edit",
        vec![
            TextInput::new("city").into(),
            Entry::new("summary")
                .value(|context: Context| async move {
                    let city = context.get_string("city").unwrap_or_default();
                    Ok(json!(format!("City: {city}")))
                })
                .label(when(state("city").is("York"), "Office", "Location"))
                .into(),
        ],
        Arc::clone(&received),
    )
    .fill_using(move |_| {
        let values = received.lock().expect("lock").clone();
        async move { Ok(values.unwrap_or_else(|| json!({ "city": "Bath" }))) }
    });

    let customer = Entry::new("customer.contacts.0.display_name")
        .key("customer")
        .data(json!({
            "customer": { "contacts": [{ "display_name": "Ada" }], "secret": "Private" }
        }))
        .default(|_| async { Err(laravel::Error::msg("unused default evaluated")) })
        .inline_label(true)
        .alignment(Alignment::End)
        .tooltip(|context: Context| async move {
            let name = context.entry_value().as_str().expect("customer");
            Ok(format!("Customer: {name}"))
        })
        .url("/customers/42")
        .open_url_in_new_tab(true)
        .slot("belowLabel", [Text::new("Primary contact")]);

    Page::new("entries").schema([
        Component::from(customer),
        Entry::new("count")
            .value(0)
            .default(9)
            .placeholder("Unknown")
            .hidden_label(true)
            .into(),
        Entry::new("enabled").value(false).default(true).into(),
        Entry::new("plan")
            .data(json!({"plan": "Private"}))
            .value(Value::Null)
            .default("Standard")
            .tooltip(|context: Context| async move {
                let plan = context.entry_value().as_str().expect("plan");
                Ok(format!("Plan: {plan}"))
            })
            .into(),
        Entry::new("missing")
            .data(json!({}))
            .placeholder("Not provided")
            .into(),
        Entry::new("secret")
            .key("secret")
            .hidden(true)
            .value(|_| async { Err(laravel::Error::msg("hidden value evaluated")) })
            .slot("belowContent", |_| async {
                Err::<Vec<Component>, _>(laravel::Error::msg("hidden slot evaluated"))
            })
            .into(),
        Entry::custom(
            "rating",
            CustomComponent::new("score", json!({"maximum": 5})),
        )
        .value(4)
        .into(),
        Entry::new("boundary")
            .value(9_007_199_254_740_991_i64)
            .into(),
        Entry::new("identifier")
            .value(9_007_199_254_740_993_u64)
            .into(),
        Entry::new("negative")
            .default(-9_007_199_254_740_993_i64)
            .into(),
        form.into(),
    ])
}
