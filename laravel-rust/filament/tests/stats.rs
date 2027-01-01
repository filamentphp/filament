//! Stat values, formats, placeholders, trends and refreshes.

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::time::Duration;

use filament::schemas::Stat;
use filament::{Color, Context, HtmlString, Page, Panel, Schema};
use laravel::testing::prelude::*;
use serde_json::Value;

const STATS: &str = "/admin/stats";

fn stats_app(stats: impl Into<Schema>) -> laravel::Application {
    common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("stats").content(stats)])])
}

async fn rendered(app: &laravel::Application, locale: &str) -> Vec<Value> {
    let page = app
        .get(STATS)
        .header("X-Inertia", "true")
        .header("X-Locale", locale)
        .await
        .assert_ok()
        .json();
    page["props"]["page"]["schema"]
        .as_array()
        .expect("schema")
        .iter()
        .map(|component| component["props"].clone())
        .collect()
}

#[laravel::test]
async fn zero_and_other_filled_values_show_and_blank_ones_show_a_translated_placeholder() {
    let app = stats_app((
        Stat::new("Zero", 0),
        Stat::new("Zero text", "0"),
        Stat::new("False", false),
        Stat::new("None", ()),
        Stat::new("Empty", "").placeholder(" "),
        Stat::new("Whitespace", "   ").placeholder("Unknown"),
        Stat::new("Missing", None::<i64>).suffix("%"),
        Stat::new("Bold", HtmlString::new("<b>5</b>")),
    ));

    let stats = rendered(&app, "ar").await;
    let values: Vec<&Value> = stats.iter().map(|stat| &stat["value"]).collect();
    assert_eq!(
        values,
        [
            &json!("0"),
            &json!("0"),
            &json!("false"),
            &Value::Null,
            &Value::Null,
            &Value::Null,
            &Value::Null,
            &json!({"html": "<b>5</b>", "plain": "5"}),
        ]
    );
    assert_eq!(stats[3]["placeholder"], "لا توجد بيانات");
    assert_eq!(stats[4]["placeholder"], "لا توجد بيانات");
    assert_eq!(stats[5]["placeholder"], "Unknown");
    assert_eq!(stats[6]["suffix"], Value::Null);
}

#[laravel::test]
async fn the_last_of_numeric_money_and_format_state_using_formats_the_value_and_keeps_its_unit() {
    let stat = || Stat::new("Revenue", 1234.5).suffix(" net");
    let app = stats_app((
        stat().money("eur").numeric().numeric_decimal_places(1),
        stat()
            .value(123_456)
            .numeric()
            .money("eur")
            .money_divide_by(100),
        stat()
            .money("eur")
            .format_state_using(|_: Context, state: Value| async move { Ok(format!("~{state}")) }),
        Stat::new("Refunds", 0).money("gbp").prefix("-"),
        stat().money("eur").without_format_state_using(),
        stat().format_state_using(|_: Context, _: Value| async move { Ok(Value::Null) }),
    ));

    let stats = rendered(&app, "en").await;
    let units: Vec<[&Value; 3]> = stats
        .iter()
        .map(|stat| [&stat["prefix"], &stat["value"], &stat["suffix"]])
        .collect();
    assert_eq!(
        units,
        [
            [&Value::Null, &json!("1,234.5"), &json!(" net")],
            [&Value::Null, &json!("€1,234.56"), &json!(" net")],
            [&Value::Null, &json!("~1234.5"), &json!(" net")],
            [&json!("-"), &json!("£0.00"), &Value::Null],
            [&Value::Null, &json!("1234.5"), &json!(" net")],
            [&Value::Null, &Value::Null, &Value::Null],
        ]
    );
}

#[laravel::test]
async fn a_number_formatted_for_a_locale_sends_rounded_digits_with_its_locale_and_currency() {
    let stat = || Stat::new("Revenue", 1234.5);
    let app = stats_app((
        stat().numeric().numeric_locale("de-DE"),
        stat()
            .value(123_456)
            .money("eur")
            .money_divide_by(100)
            .money_locale(|_: Context| async { Ok(laravel::lang::locale()) }),
        stat()
            .numeric()
            .numeric_locale("de-DE")
            .numeric_decimal_separator(",")
            .numeric_thousands_separator("."),
        stat()
            .numeric()
            .numeric_locale("de-DE")
            .without_numeric_locale(),
        stat()
            .money("eur")
            .money_locale("de-DE")
            .without_money_locale(),
        stat()
            .money_locale("de-DE")
            .money("eur")
            .format_state_using(|_: Context, state: Value| async move { Ok(state) }),
        Stat::new("Missing", ()).numeric().numeric_locale("de-DE"),
        Stat::new("Bold", HtmlString::new("<b>5</b>"))
            .numeric()
            .numeric_locale("de-DE"),
        Stat::new("Unknown", "n/a")
            .money("eur")
            .money_locale("de-DE"),
    ));

    let stats = rendered(&app, "ar").await;
    let localized: Vec<[Option<&Value>; 3]> = stats
        .iter()
        .map(|stat| {
            [
                stat.get("value"),
                stat.get("numberLocale"),
                stat.get("currency"),
            ]
        })
        .collect();
    assert_eq!(
        localized,
        [
            [Some(&json!("1234.5")), Some(&json!("de-DE")), None],
            [
                Some(&json!("1234.56")),
                Some(&json!("ar")),
                Some(&json!("EUR"))
            ],
            [Some(&json!("1.234,5")), None, None],
            [Some(&json!("1,234.5")), None, None],
            [Some(&json!("€1,234.50")), None, None],
            [Some(&json!("1234.5")), None, None],
            [Some(&Value::Null), None, None],
            [Some(&json!({"html": "<b>5</b>", "plain": "5"})), None, None],
            [Some(&json!("n/a")), None, None],
        ]
    );
}

#[laravel::test]
async fn a_chart_describes_its_trend_only_when_the_developer_gives_no_description() {
    let app = stats_app((
        Stat::new("Up", 1).chart(vec![Some(2), None, Some(5)]),
        Stat::new("Flat", 1).chart([4, 1, 4]),
        Stat::new("Single", 1).chart([None, Some(4.5)]),
        Stat::new("Described", 1)
            .chart([("Mon", 5), ("Tue", 2)])
            .description("Fewer returns"),
        Stat::new("Down", 1).chart([("Mon", Some(5)), ("Tue", None), ("Wed", Some(2))]),
        Stat::new("Removed", 1).chart([1, 2]).without_chart(),
        Stat::new("Empty", 1).chart(Vec::<i32>::new()),
    ));

    let stats = rendered(&app, "ar").await;
    let descriptions: Vec<&Value> = stats.iter().map(|stat| &stat["description"]).collect();
    assert_eq!(
        descriptions,
        [
            &json!("ارتفاع إجمالي"),
            &json!("لا تغيير إجمالي"),
            &Value::Null,
            &json!("Fewer returns"),
            &json!("انخفاض إجمالي"),
            &Value::Null,
            &Value::Null,
        ]
    );
    assert_eq!(
        stats[0]["chart"],
        json!({"values": [2, null, 5], "labels": null})
    );
    assert_eq!(
        stats[2]["chart"],
        json!({"values": [null, 4.5], "labels": null})
    );
    assert_eq!(
        stats[4]["chart"],
        json!({"values": [5, null, 2], "labels": ["Mon", "Tue", "Wed"]})
    );
    assert_eq!(stats[5]["chart"], Value::Null);
    assert_eq!(stats[6]["chart"], Value::Null);
}

#[laravel::test]
async fn colors_fall_back_to_the_stat_color_and_links_and_icons_follow_their_settings() {
    let app = stats_app((
        Stat::new("Orders", 3)
            .color(Color::Success)
            .chart_color(Color::Danger)
            .icon("heroicon-o-shopping-cart")
            .description_icon("heroicon-m-arrow-trending-up")
            .url("/admin/orders")
            .open_url_in_new_tab(true),
        Stat::new("Plain", 3)
            .description_color(Color::Info)
            .description_icon("heroicon-m-arrow-trending-up")
            .without_description_icon()
            .url(" ")
            .icon("heroicon-o-shopping-cart")
            .without_icon(),
    ));

    let stats = rendered(&app, "en").await;
    assert!(stats[0].get("color").is_none());
    assert_eq!(stats[0]["descriptionColor"], "success");
    assert_eq!(stats[0]["chartColor"], "danger");
    assert_eq!(stats[0]["icon"], "heroicon-o-shopping-cart");
    assert_eq!(stats[0]["descriptionIcon"], "heroicon-m-arrow-trending-up");
    assert_eq!(stats[0]["url"], "/admin/orders");
    assert_eq!(stats[0]["openUrlInNewTab"], true);
    assert_eq!(stats[1]["descriptionColor"], "info");
    assert_eq!(stats[1]["chartColor"], Value::Null);
    assert_eq!(stats[1]["descriptionIcon"], Value::Null);
    assert_eq!(stats[1]["url"], Value::Null);
    assert!(stats[1].get("icon").is_none());
}

#[laravel::test]
async fn a_stat_reads_its_value_and_trend_on_each_load_and_refresh_until_it_is_hidden() {
    let reads = Arc::new(AtomicUsize::new(0));
    let visible = Arc::new(AtomicBool::new(true));
    let (counter, charted, colored, shown) = (
        Arc::clone(&reads),
        Arc::clone(&reads),
        Arc::clone(&reads),
        Arc::clone(&visible),
    );
    let app = stats_app([Stat::new("Orders", move |_: Context| {
        let count = counter.fetch_add(1, Ordering::Relaxed) + 1;
        async move { Ok(count) }
    })
    .chart(move |_: Context| {
        let count = charted.load(Ordering::Relaxed);
        async move { Ok([count, count * 2]) }
    })
    .color(move |_: Context| {
        let count = colored.load(Ordering::Relaxed);
        async move {
            Ok(if count > 1 {
                Color::Danger
            } else {
                Color::Success
            })
        }
    })
    .visible(move |_: Context| {
        let shown = shown.load(Ordering::Relaxed);
        async move { Ok(shown) }
    })
    .lazy_loaded(true)
    .poll(Duration::from_secs(5))]);

    let page = app
        .get(STATS)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let stat = &page["props"]["page"]["schema"][0];
    assert_eq!(stat["key"], "orders::stat");
    assert_eq!(stat["lazyLoaded"]["target"], "component");
    assert_eq!(reads.load(Ordering::Relaxed), 0);

    let call = |method: &str| {
        app.post(STATS)
            .json(json!({"component": "orders::stat", "method": method}))
    };
    let loaded = call("filament:load").await.assert_ok().json();
    assert_eq!(loaded["result"]["props"]["value"], "1");
    assert_eq!(loaded["result"]["props"]["chart"]["values"], json!([1, 2]));
    assert_eq!(loaded["result"]["props"]["chartColor"], "success");
    let refreshed = call("filament:refresh").await.assert_ok().json();
    assert_eq!(refreshed["result"]["props"]["value"], "2");
    assert_eq!(refreshed["result"]["props"]["chartColor"], "danger");

    visible.store(false, Ordering::Relaxed);
    call("filament:refresh").await.assert_status(404);
    assert_eq!(reads.load(Ordering::Relaxed), 2);
}

#[laravel::test]
async fn a_refreshed_stat_needs_a_stable_key_without_evaluating_its_label() {
    let stat = Stat::new(
        |_: Context| async { Err::<String, _>(laravel::Error::msg("label evaluated")) },
        1,
    )
    .realtime(true);
    let error =
        common::configure([Panel::new("admin").pages([Page::new("stats").content([stat])])])
            .create()
            .boot()
            .await
            .expect_err("a stat without a key")
            .to_string();
    assert!(
        error.contains("a stat needs key() or a fixed label"),
        "{error}"
    );
}
