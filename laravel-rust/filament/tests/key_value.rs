//! Named values edited as rows of keys and values.

use crate::common;

use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::forms::{Form, KeyValue, Repeater, TextInput};
use filament::schemas::Modal;
use filament::{Context, Page, Panel};
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::{METHODS, PAGE, call, form_app};

async fn render(form: Form) -> Value {
    form_app(form)
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["schema"][0]
        .clone()
}

#[laravel::test]
async fn rows_fill_from_scalar_lists_objects_resembling_rows_and_large_integers() {
    let form = render(
        Form::new("form")
            .schema(vec![
                KeyValue::new("letters"),
                KeyValue::new("nested"),
                KeyValue::new("large"),
                KeyValue::new("empty"),
                KeyValue::new("defaulted").default(json!({ "z": 1, "a": 2 })),
            ])
            .fill_using(|_| async {
                Ok(json!({
                    "letters": ["A"],
                    "nested": { "key": "sku", "value": "ABC" },
                    "large": [{ "key": "id", "value": 9_007_199_254_740_993_u64 }],
                    "empty": {},
                }))
            }),
    )
    .await;
    let state = &form["props"]["state"];

    assert_eq!(state["letters.0.key"], "0");
    assert_eq!(state["letters.0.value"], "A");
    assert_eq!(state["nested.0.key"], "key");
    assert_eq!(state["nested.1.value"], "ABC");
    assert_eq!(state["large.0.value"], "9007199254740993");
    assert_eq!(state["empty"], json!(["0"]));
    assert_eq!(state["empty.0.key"], "");
    assert_eq!(state["defaulted.0.key"], "z");
    assert_eq!(state["defaulted.1.key"], "a");
}

#[laravel::test]
async fn state_that_is_not_named_values_fails_the_render() {
    let form = Form::new("form")
        .schema([KeyValue::new("meta")])
        .fill_using(|_| async { Ok(json!({ "meta": "{\"a\":1}" })) });

    form_app(form).get(PAGE).await.assert_server_error();
}

#[laravel::test]
async fn row_settings_resolve_beside_the_field_inside_a_repeater() {
    let form = render(
        Form::new("form")
            .schema([Repeater::new("products").schema((
                TextInput::new("name"),
                KeyValue::new("meta").value_placeholder(|context: Context| async move {
                    Ok(format!(
                        "{} in {}",
                        context.get_string("name").unwrap_or_default(),
                        context.parent_repeater_state_path().unwrap_or("nothing"),
                    ))
                }),
            ))])
            .fill_using(|_| async { Ok(json!({ "products": [{ "name": "Lamp" }] })) }),
    )
    .await;
    let value = &form["schema"][0]["schema"][0]["schema"][1]["schema"][0]["schema"][1];

    assert_eq!(value["key"], "form.products.0.meta.0.value");
    assert_eq!(value["props"]["placeholder"], "Lamp in products");
}

#[laravel::test]
async fn buttons_customize_like_other_actions() {
    let confirm = |action: Action| action.modal(Modal::new().heading("Confirm"));
    let form = || {
        Form::new("form")
            .schema([KeyValue::new("meta")
                .reorderable(true)
                .add_action(confirm)
                .delete_action(confirm)
                .reorder_action(confirm)])
            .fill_using(|_| async { Ok(json!({ "meta": { "a": "A", "b": "B" } })) })
    };
    let state = render(form()).await["props"]["state"].clone();

    for (component, arguments, keys) in [
        ("form.meta.@addButton.button", json!({}), vec!["a", "b", ""]),
        ("form.meta.0.@deleteButton.button", json!({}), vec!["b"]),
        (
            "form.meta.0.@reorderButton.button",
            json!({ "items": ["1", "0"] }),
            vec!["b", "a"],
        ),
    ] {
        let response = form_app(form())
            .post(METHODS)
            .json(call(component, "action", arguments, state.clone()))
            .await
            .assert_ok()
            .json()
            .clone();
        let mut changed = state.as_object().expect("state").clone();
        changed.extend(response["state"].as_object().expect("changes").clone());
        let received: Vec<_> = changed["meta"]
            .as_array()
            .expect("rows")
            .iter()
            .map(|row| changed[&format!("meta.{}.key", row.as_str().expect("key"))].clone())
            .collect();

        assert_eq!(json!(received), json!(keys), "{component}");
    }
}

#[laravel::test]
async fn hooks_read_a_map_and_the_submit_handler_reads_the_submitted_list() {
    let read = Arc::<Mutex<Vec<Value>>>::default();
    let (hooked, submitted) = (Arc::clone(&read), Arc::clone(&read));
    let app = form_app(
        Form::new("form")
            .schema((
                TextInput::new("source"),
                KeyValue::new("meta").submit_as_list(true),
            ))
            .after_state_updated(move |context: Context| {
                let read = Arc::clone(&hooked);
                async move {
                    read.lock().expect("lock").push(context.get("meta"));
                    context.set("meta", json!([{ "key": "b", "value": 1 }]));
                    read.lock().expect("lock").push(context.get("meta"));
                    context.set("meta", json!([true]));
                    read.lock().expect("lock").push(context.get("meta"));
                    Ok(())
                }
            })
            .submit_using(move |context: Context, _: Value| {
                let read = Arc::clone(&submitted);
                async move {
                    read.lock().expect("lock").push(context.get("meta"));
                    Ok(())
                }
            }),
    );
    let state = json!({
        "source": "a", "meta": ["x", "y"], "meta.x.key": "a", "meta.x.value": "A",
        "meta.y.key": "", "meta.y.value": "",
    });
    let mut hook = call("form", "afterStateUpdated", json!({}), state.clone());
    hook["updated"] = json!(["source"]);

    app.post(METHODS).json(hook).await.assert_ok();
    app.post(METHODS)
        .json(call("form", "submit", json!({}), state))
        .await
        .assert_ok();

    assert_eq!(
        *read.lock().expect("lock"),
        [
            json!({ "a": "A" }),
            json!({ "b": 1 }),
            json!({ "0": true }),
            json!([{ "key": "a", "value": "A" }]),
        ]
    );
}

#[laravel::test]
async fn a_button_given_false_fails_at_startup() {
    let page = Page::new("settings")
        .content([Form::new("form").schema([KeyValue::new("meta").delete_action(false)])]);
    let error = common::configure([Panel::new("admin").pages([page])])
        .create()
        .boot()
        .await
        .expect_err("booting fails")
        .to_string();

    assert!(error.contains("its delete_action() is false"), "{error}");
}
