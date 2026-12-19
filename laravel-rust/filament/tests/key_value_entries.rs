//! Named values displayed as rows of keys and values.

mod common;

use filament::expression::{state, when};
use filament::infolists::KeyValueEntry;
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
