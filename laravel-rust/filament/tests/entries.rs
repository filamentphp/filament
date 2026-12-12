//! Entry value resolution, presentation and subject scopes.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::expression::{state, when};
use filament::forms::{Alignment, Form, Repeater, TextInput};
use filament::props::{Prop, Props};
use filament::schema::{Component, CustomComponent, Entry, Section, Text};
use filament::{Context, Subject};
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;
use serde_json::Value;

use common::{METHODS, PAGE};

struct Company {
    name: &'static str,
    contact: &'static str,
}

struct Contact(&'static str);

#[laravel::test]
async fn entries_read_the_current_and_parent_subjects_of_each_item_without_affecting_siblings() {
    let company = Subject::of::<Company>().resolve_using(|context: Context| async move {
        match context.get_string("_record").as_deref() {
            Some("a") => Ok(Company {
                name: "Acme",
                contact: "Ada",
            }),
            Some("b") => Ok(Company {
                name: "Bright",
                contact: "Bea",
            }),
            _ => Err(laravel::abort(403)),
        }
    });
    let contact = Subject::of::<Contact>().resolve_using(|context: Context| async move {
        let company = context.subject::<Company>()?.expect("company");
        Ok(Contact(company.contact))
    });
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({ "companies": [{ "_record": "a" }, { "_record": "b" }] }))
            })
            .schema([Repeater::new("companies").record_identity(true).schema([
                Component::from(TextInput::new("name").default("Editable")),
                Section::new("Company")
                    .subject(company)
                    .schema([
                        Entry::new("contact")
                            .subject(contact)
                            .value(|context: Context| async move {
                                let contact = context.subject::<Contact>()?.expect("contact");
                                Ok(json!(contact.0))
                            })
                            .tooltip(|context: Context| async move {
                                let company =
                                    context.parent_subject::<Company>()?.expect("company");
                                Ok(format!(
                                    "{} at {}",
                                    context.entry_value().as_str().expect("name"),
                                    company.name
                                ))
                            }),
                        Entry::new("name").value(|context: Context| async move {
                            assert!(context.entry_value().is_null());
                            Ok(json!(context.subject::<Company>()?.expect("company").name))
                        }),
                    ])
                    .into(),
            ])]),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.0.schema.1.schema.0.props.tooltip",
            "Ada at Acme",
        )
        .equals(
            "page.schema.0.schema.0.schema.0.schema.1.schema.1.props.value",
            "Acme",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.schema.0.props.tooltip",
            "Bea at Bright",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.schema.1.props.value",
            "Bright",
        );
}

#[laravel::test]
async fn custom_entries_reuse_one_value_across_settings_and_keep_component_methods_and_children() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counting = Arc::clone(&calls);
    let score = CustomComponent::new("score", |context: Context| async move {
        let maximum: Prop<u8> = when(state("scale").is("large"), 10, 5).into();
        Props::new()
            .insert("passed", context.entry_value() == 4)
            .prop("maximum", &maximum, &context)
            .await
    })
    .key("score")
    .method("scale", |context: Context, _: IgnoredAny| async move {
        Ok(context.get("scale"))
    })
    .schema([Text::new("Details")]);
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(TextInput::new("scale").default("small")),
            Entry::custom("rating", score)
                .value(move |context: Context| {
                    counting.fetch_add(1, Ordering::SeqCst);
                    context.set("scale", "large");
                    async { Ok(Value::Null) }
                })
                .data(|_| async { Err(laravel::Error::msg("overridden data evaluated")) })
                .default(when(state("scale").is("large"), 8, 4))
                .tooltip(|context: Context| async move {
                    Ok(format!("Score: {}", context.entry_value()))
                })
                .slot("afterContent", [Text::new("Verified")])
                .into(),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.1.type", "score")
        .equals("page.schema.0.schema.1.props.passed", true)
        .equals("page.schema.0.schema.1.props.tooltip", "Score: 4")
        .equals("page.schema.0.schema.1.props.maximum", 5)
        .equals(
            "page.schema.0.schema.1.expressions",
            json!({"maximum": {"if": [
                {"eq": [{"state": "scale"}, {"value": "large"}]}, {"value": 10}, {"value": 5}
            ]}}),
        )
        .equals("page.schema.0.schema.1.schema.0.props.slot", "afterContent")
        .equals("page.schema.0.schema.1.schema.1.props.content", "Details");
    assert_eq!(calls.load(Ordering::SeqCst), 1);

    let response = app
        .post(METHODS)
        .json(common::call(
            "settings.score",
            "scale",
            json!({}),
            json!({"scale": "large"}),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["result"], "large");
}

#[laravel::test]
async fn large_integers_remain_numbers_in_callbacks_and_reach_the_browser_without_rounding() {
    let app = common::form_app(
        Form::new("settings").schema([
            Entry::new("identifier")
                .data(json!({"identifier": u64::MAX}))
                .tooltip(|context: Context| async move {
                    let number = context.entry_value().as_u64().expect("integer");
                    Ok(number.to_string())
                }),
            Entry::new("balance").default(i64::MIN),
            Entry::new("boundary").value(-9_007_199_254_740_991_i64),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.value", u64::MAX.to_string())
        .equals("page.schema.0.schema.0.props.tooltip", u64::MAX.to_string())
        .equals("page.schema.0.schema.1.props.value", i64::MIN.to_string())
        .equals(
            "page.schema.0.schema.2.props.value",
            -9_007_199_254_740_991_i64,
        );
}

#[laravel::test]
async fn value_expressions_stay_on_the_server_while_presentation_follows_the_form() {
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(TextInput::new("mode").default("compact")),
            Entry::new("profile.displayName")
                .value(|_| async { Err(laravel::Error::msg("replaced value evaluated")) })
                .value(when(state("mode").is("compact"), "", "Customer"))
                .default("No customer")
                .label("   ")
                .placeholder("")
                .url("")
                .alignment(when(
                    state("mode").is("compact"),
                    Alignment::End,
                    Alignment::Center,
                ))
                .inline_label(true)
                .inline_label(false)
                .into(),
        ]),
    );

    app.get(PAGE).await.assert_ok().assert_inertia()
        .equals("page.schema.0.schema.1.props", json!({
            "label": "Display name", "value": "", "alignment": "end", "hiddenLabel": false,
            "inlineLabel": false, "placeholder": null, "tooltip": null, "url": null, "openUrlInNewTab": false,
        }))
        .equals("page.schema.0.schema.1.expressions", json!({"alignment": {"if": [
            {"eq": [{"state": "mode"}, {"value": "compact"}]}, {"value": "end"}, {"value": "center"}
        ]}}));
}

#[laravel::test]
async fn entries_reject_containers_and_custom_props_that_replace_the_displayed_value() {
    for entry in [
        Entry::new("customer").data(json!({"customer": {"secret": "private"}})),
        Entry::new("customer").default(json!(["private"])),
        Entry::custom(
            "customer",
            CustomComponent::new("card", json!({"value": 1})),
        ),
    ] {
        let app = common::form_app(Form::new("settings").schema([entry]));
        app.get(PAGE).await.assert_server_error();
    }
}
