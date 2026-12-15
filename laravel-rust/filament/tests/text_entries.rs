//! Text entry formatting that Laravel Rust implements itself, and settings that replace each other.

mod common;

use std::time::{SystemTime, UNIX_EPOCH};

use filament::expression::state;
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::{Component, Responsive};
use filament::{Color, Context, Page, Panel, Schema};
use laravel::testing::prelude::*;
use serde_json::Value;

use common::PAGE;

async fn render(entries: Vec<Component>) -> Value {
    let page = Page::new("settings").content(Schema::new(entries));
    common::app([Panel::new("admin").pages([page])])
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["schema"]
        .clone()
}

async fn texts(entries: Vec<TextEntry>) -> Vec<Value> {
    render(entries.into_iter().map(Component::from).collect())
        .await
        .as_array()
        .expect("entries")
        .iter()
        .map(|entry| entry["props"]["items"][0]["text"].clone())
        .collect()
}

#[laravel::test]
async fn numbers_and_money_round_half_to_even_in_english_like_laravel() {
    let number = |state: Value| TextEntry::new("number").state(state);

    assert_eq!(
        texts(vec![
            number(json!(2.5)).numeric(0, None, None, None),
            number(json!(3.5)).numeric(0, None, None, None),
            number(json!(-0.0001)).numeric(2, None, None, None),
            number(json!(1234.5678)).numeric(None, None, None, None),
            number(json!(1234.5)).numeric(4, None, None, 1),
            number(json!(" 1e3")).numeric(None, None, None, None),
            number(json!(12_345_678_901_234_567_890_u64)).numeric(None, None, None, None),
            number(json!("n/a")).numeric(None, None, None, None),
            number(json!(-1234.5)).money("usd", 0, None),
            number(json!(1234.5)).money("jpy", 0, None),
            number(json!(1234.5)).money("chf", 0, None),
            number(json!(1234.5)).money("kwd", 0, None),
            number(json!(1234.5)).money("xof", 0, None),
            number(json!(1234.5)).money("usd", 0, 0),
            number(json!(true)).money("usd", 0, None),
        ])
        .await,
        [
            "2",
            "4",
            "0.00",
            "1,234.568",
            "1,234.5",
            "1,000",
            "12,345,678,901,234,567,000",
            "n/a",
            "-$1,234.50",
            "¥1,234",
            "CHF\u{a0}1,234.50",
            "KWD\u{a0}1,234.500",
            "F\u{202f}CFA\u{a0}1,234",
            "$1,234",
            "true",
        ]
    );
}

#[laravel::test]
async fn formatted_floats_and_booleans_read_like_php_strings() {
    let unchanged = |state: Value| {
        TextEntry::new("value")
            .state(state)
            .format_state_using(|_, state: Value| async move { Ok(state) })
    };

    assert_eq!(
        texts(vec![
            unchanged(json!(1234.5)),
            unchanged(json!(0.1 + 0.2)),
            unchanged(json!(1e13)),
            unchanged(json!(1e14)),
            unchanged(json!(0.000_01)),
            unchanged(json!(false)),
        ])
        .await,
        [
            "1234.5",
            "0.3",
            "10000000000000",
            "1.0E+14",
            "1.0E-5",
            "false"
        ]
    );
}

#[laravel::test]
async fn dates_parse_rfc_3339_strings_and_timestamps_in_the_entry_timezone() {
    let now = i64::try_from(
        SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .expect("time")
            .as_secs(),
    )
    .expect("seconds");
    let date = |state: Value| TextEntry::new("at").state(state);

    assert_eq!(
        texts(vec![
            date(json!("2026-03-04T05:06:07+02:00")).date_time(None, None),
            date(json!(1_709_528_767)).date(None, None),
            date(json!("2026-03-04 05:06:07"))
                .time(None, None)
                .timezone("Asia/Tokyo"),
            date(json!("2026-03-04 05:06:07")).time("%H:%M", "America/New_York"),
            date(json!("yesterday")).date(None, None),
            date(json!(now - 2 * 86_400 - 3_600)).since(None),
            date(json!(now + 8 * 86_400 + 3_600)).since(None),
        ])
        .await,
        [
            "Mar 4, 2026 03:06:07",
            "Mar 4, 2024",
            "14:06:07",
            "00:06",
            "yesterday",
            "2 days ago",
            "1 week from now",
        ]
    );
}

#[laravel::test]
async fn character_and_word_limits_trim_whitespace_and_skip_html() {
    let text = |state: &str| TextEntry::new("text").state(state);

    assert_eq!(
        texts(vec![
            text("Héllo wörld").limit(4, "..."),
            text("abc  def").limit(4, "~"),
            text("  The quick").words(1, "..."),
            text("a b").words(2, "..."),
            text("**Bold** text")
                .markdown(true)
                .limit(2, "...")
                .prefix("> "),
        ])
        .await,
        ["Héll...", "abc~", "  The...", "a b", "**Bold** text"]
    );
}

#[laravel::test]
async fn the_last_format_or_tooltip_replaces_earlier_ones() {
    let entry = || TextEntry::new("at").state("2026-03-04 05:06:07");
    let schema = render(vec![
        entry()
            .format_state_using(|_, _| async { Ok("Custom") })
            .date(None, None)
            .into(),
        entry()
            .date(None, None)
            .format_state_using(|_, _| async { Ok("Custom") })
            .into(),
        entry().date_tooltip(None, None).tooltip("Fixed").into(),
        entry().tooltip("Fixed").date_tooltip("%Y", None).into(),
    ])
    .await;

    assert_eq!(schema[0]["props"]["items"][0]["text"], "Mar 4, 2026");
    assert_eq!(schema[1]["props"]["items"][0]["text"], "Custom");
    assert_eq!(schema[2]["props"]["tooltip"], "Fixed");
    assert_eq!(schema[3]["props"]["tooltip"], "2026");
}

#[laravel::test]
async fn lists_drop_blank_values_and_reject_keyed_objects_and_nested_lists() {
    let schema = render(vec![
        TextEntry::new("tags")
            .state(json!(["red", "  ", "blue"]))
            .tooltip(|context: Context| async move { Ok(format!("Tag {}", context.entry_state())) })
            .into(),
    ])
    .await;
    let items = &schema[0]["props"]["items"];
    assert_eq!(schema[0]["props"]["state"], Value::Null);
    assert_eq!(schema[0]["props"]["tooltip"], Value::Null);
    assert_eq!(items[1]["text"], "blue");
    assert_eq!(items[1]["tooltip"], "Tag \"blue\"");
    assert_eq!(items.as_array().expect("items").len(), 2);

    for state in [json!({"secret": "Private"}), json!([["Private"]])] {
        let page =
            Page::new("settings").content(Schema::new([TextEntry::new("profile").state(state)]));
        common::app([Panel::new("admin").pages([page])])
            .get(PAGE)
            .await
            .assert_server_error();
    }
}

#[laravel::test]
async fn shortcuts_align_entries_and_fill_named_slots() {
    let schema = render(vec![
        TextEntry::new("name")
            .state("Ada")
            .align_end()
            .below_label([TextEntry::new("role").state("Admin")])
            .prefix_actions([TextEntry::new("edit").state("Edit")])
            .into(),
    ])
    .await;

    assert_eq!(schema[0]["props"]["alignment"], "end");
    assert_eq!(schema[0]["schema"][0]["props"]["slot"], "belowLabel");
    assert_eq!(schema[0]["schema"][1]["props"]["slot"], "prefixActions");
}

#[laravel::test]
async fn grid_callbacks_read_the_collection_and_reject_zero_columns() {
    let grid = |context: Context| async move {
        let count = context
            .entry_state()
            .as_object()
            .map_or(0, serde_json::Map::len);
        Ok(Responsive::from(count + 1))
    };
    let schema = render(vec![
        RepeatableEntry::new("teams")
            .state(json!({"north": {"name": "North"}, "south": {"name": "South"}}))
            .grid(grid)
            .schema([TextEntry::new("name")])
            .into(),
    ])
    .await;
    assert_eq!(schema[0]["schemaLayout"], json!({"columns": {"lg": 3}}));

    let page = Page::new("settings").content(Schema::new([RepeatableEntry::new("teams")
        .state(json!([{"name": "North"}]))
        .grid(|_| async { Ok(Responsive::from(0)) })
        .schema([TextEntry::new("name")])]));
    common::app([Panel::new("admin").pages([page])])
        .get(PAGE)
        .await
        .assert_server_error();
}

#[laravel::test]
async fn a_single_formatted_value_takes_its_decorations_from_the_entry() {
    let schema = render(vec![
        TextEntry::new("total")
            .state(2)
            .prefix("#")
            .color(Color::Success)
            .url("/totals")
            .tooltip(
                |context: Context| async move { Ok(format!("Total {}", context.entry_state())) },
            )
            .into(),
    ])
    .await;
    let props = &schema[0]["props"];

    assert_eq!(props["color"], "success");
    assert_eq!(props["url"], "/totals");
    assert_eq!(props["tooltip"], "Total 2");
    for decoration in ["color", "icon", "iconColor", "url", "tooltip"] {
        assert_eq!(props["items"][0][decoration], Value::Null, "{decoration}");
    }
}

#[laravel::test]
async fn copy_messages_default_to_copied_and_only_show_while_copying_can_be_on() {
    let entry = || TextEntry::new("code").state("A1");
    let schema = render(vec![
        entry().copyable(true).copy_message("  ").into(),
        entry().copyable(state("copy").is_true()).into(),
        entry().copy_message("Done").into(),
    ])
    .await;

    assert_eq!(schema[0]["props"]["copyMessage"], "Copied");
    assert_eq!(schema[1]["props"]["copyMessage"], "Copied");
    assert!(schema[2]["props"].get("copyMessage").is_none());
}
