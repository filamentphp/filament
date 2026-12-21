//! Named values displayed as rows of keys and values.

mod common;

use filament::expression::{state, when};
use filament::infolists::KeyValueEntry;
use filament::schemas::CustomComponent;
use filament::{Page, Panel, Schema};
use laravel::testing::prelude::*;
use serde_json::Value;

use common::PAGE;

async fn render(entries: Vec<KeyValueEntry>) -> Value {
    let page = Page::new("settings").content(Schema::new(entries));
    common::app([Panel::new("admin").pages([page])])
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["schema"]
        .clone()
}

#[laravel::test]
async fn rows_keep_list_order_plain_text_and_large_numbers_exact() {
    let schema = render(vec![
        KeyValueEntry::new("meta")
            .state(json!([
                { "key": "<b>z</b>", "value": 9_007_199_254_740_993_u64 },
                { "key": "a", "value": ["Ä", "x/y"] }
            ]))
            .key_label(when(state("missing").is_filled(), "Unused", " ")),
        KeyValueEntry::new("letters").state(json!(["a", "b"])),
    ])
    .await;

    assert_eq!(
        schema[0]["props"]["rows"],
        json!([
            { "key": "<b>z</b>", "value": "9007199254740993" },
            { "key": "a", "value": "[\"Ä\",\"x/y\"]" }
        ])
    );
    assert_eq!(schema[0]["props"]["keyLabel"], "Key");
    assert_eq!(
        schema[1]["props"]["rows"],
        json!([{ "key": "0", "value": "a" }, { "key": "1", "value": "b" }])
    );
}

#[laravel::test]
async fn custom_entries_keep_their_props_and_normalize_named_values() {
    let schema = render(vec![
        KeyValueEntry::custom(
            "meta",
            CustomComponent::new("product-details", json!({ "highlight": true })),
        )
        .state(json!({ "stock": 0, "tags": ["sale"] }))
        .key_label("Property")
        .value_label("Setting"),
        KeyValueEntry::custom("empty", CustomComponent::new("product-details", ())),
    ])
    .await;

    assert_eq!(schema[0]["type"], "product-details");
    let props = &schema[0]["props"];
    assert_eq!(props["highlight"], true);
    assert_eq!(props["state"], Value::Null);
    assert_eq!(props["keyLabel"], "Property");
    assert_eq!(props["valueLabel"], "Setting");
    assert_eq!(
        props["rows"],
        json!([
            { "key": "stock", "value": 0 },
            { "key": "tags", "value": "[\"sale\"]" }
        ])
    );
    assert_eq!(schema[1]["props"]["rows"], json!([]));
    assert_eq!(schema[1]["props"]["placeholder"], "No entries");
}

#[laravel::test]
async fn values_that_are_not_named_fail_the_render() {
    for state in [
        json!("meta"),
        json!([{ "value": "A" }]),
        json!([{ "key": 1.5, "value": "A" }]),
    ] {
        let page = Page::new("settings").content([KeyValueEntry::new("meta").state(state)]);
        common::app([Panel::new("admin").pages([page])])
            .get(PAGE)
            .await
            .assert_server_error();
    }
}
