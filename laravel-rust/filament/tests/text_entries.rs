//! Text entry formatting that Laravel Rust implements itself, and settings that replace each other.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::{SystemTime, UNIX_EPOCH};

use filament::expression::{state, when};
use filament::forms::{Form, TextInput};
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::{CustomComponent, Responsive};
use filament::{Color, Context, HtmlString, Page, Panel, Schema, Subject};
use jiff::Timestamp;
use laravel::testing::prelude::*;
use serde_json::Value;
use tokio::task;

use common::PAGE;

async fn render(entries: impl Into<Schema>) -> Value {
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
    render(entries)
        .await
        .as_array()
        .expect("entries")
        .iter()
        .map(|entry| entry["props"]["items"][0]["text"].clone())
        .collect()
}

#[laravel::test]
async fn removing_limits_restores_browser_updates_but_zero_keeps_server_formatting() {
    let entry =
        |name| TextEntry::new(name).state(when(state("active").is_filled(), "Two words", "None"));
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("active").default("yes"),
            entry("full")
                .limit(1)
                .words(1)
                .without_limit()
                .without_words(),
            entry("characters").limit(0),
            entry("words").words(0),
            entry("formatted")
                .format_state_using(|_, _| async { Ok("Custom") })
                .without_format_state_using(),
            entry("amount").money("EUR").without_format_state_using(),
        )),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.1.props.state", "Two words")
        .has("page.schema.0.schema.1.expressions.state")
        .missing("page.schema.0.schema.2.expressions.state")
        .missing("page.schema.0.schema.3.expressions.state")
        .has("page.schema.0.schema.4.expressions.state")
        .missing("page.schema.0.schema.4.props.items")
        .has("page.schema.0.schema.5.expressions.state");
}

#[laravel::test]
async fn numbers_and_money_round_half_to_even_in_english_like_laravel() {
    let number = |state: Value| TextEntry::new("number").state(state);

    assert_eq!(
        texts(vec![
            number(json!(2.5)).numeric().numeric_decimal_places(0),
            number(json!(3.5)).numeric_decimal_places(0).numeric(),
            number(json!(-0.0001)).numeric().numeric_decimal_places(2),
            number(json!(1234.5678)).numeric(),
            number(json!(1234.5))
                .numeric()
                .numeric_decimal_places(4)
                .numeric_max_decimal_places(1),
            number(json!(" 1e3")).numeric(),
            number(json!(12_345_678_901_234_567_890_u64)).numeric(),
            number(json!(9_007_199_254_740_993_u64))
                .numeric()
                .numeric_thousands_separator(" "),
            number(json!(9_007_199_254_740_993_u64))
                .money("EUR")
                .money_divide_by(100),
            number(json!("n/a")).numeric(),
            number(json!(-1234.5)).money("usd"),
            number(json!(1234.5)).money("jpy"),
            number(json!(1234.5)).money("chf"),
            number(json!(1234.5)).money("kwd"),
            number(json!(1234.5)).money("xof"),
            number(json!(1234.5)).money("usd").money_decimal_places(0),
            number(json!(true)).money("usd"),
        ])
        .await,
        [
            "2",
            "4",
            "0.00",
            "1,234.568",
            "1,234.5",
            "1,000",
            "12,345,678,901,234,567,890",
            "9 007 199 254 740 993",
            "€90,071,992,547,409.93",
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
async fn summaries_use_the_current_subject_and_the_last_state_declaration() {
    struct Account {
        paid: Value,
        column: String,
    }

    let account = Subject::of::<Account>().resolve_using(|_| async {
        Ok(Account {
            paid: json!([{"price": "0.10"}, {"price": null}, {"price": "0.20"}]),
            column: "price".to_owned(),
        })
    });
    let schema = render(Schema::new([
        TextEntry::new("total")
            .subject(account)
            .state(99)
            .sum(
                |context: Context| async move {
                    Ok(context.subject::<Account>()?.expect("account").paid.clone())
                },
                |context: Context| async move {
                    Ok(context.subject::<Account>()?.expect("account").column.clone())
                },
            ),
        TextEntry::new("count")
            .counts(|_| async { Err(laravel::Error::msg("unused source")) })
            .state(15),
        TextEntry::new("replaced")
            .sum("orders", when(state("draft").is_true(), "amount", "price"))
            .state(8),
        TextEntry::new("orders_count").counts("orders").subject(json!({"orders": null})),
        TextEntry::new("quantity").sum("orders", "quantity").default(42),
        TextEntry::new("subtotal")
            .sum(|_| async { Ok(json!("orders")) }, "price")
            .money("EUR")
            .money_divide_by(100)
            .money_locale("de-DE"),
    ]).subject(json!({
        "orders": {"a": {"price": 9_007_199_254_740_992_u64, "quantity": null}, "b": {"price": 1, "quantity": null}},
        "orders_count": 30,
    }))).await;

    assert_eq!(schema[0]["props"]["state"], 0.3);
    assert_eq!(schema[1]["props"]["state"], 15);
    assert_eq!(schema[2]["props"]["state"], 8);
    assert_eq!(schema[3]["props"]["state"], Value::Null);
    assert_eq!(schema[4]["props"]["state"], 42);
    assert_eq!(schema[5]["props"]["items"][0]["text"], "90071992547409.93");
    assert!(!schema.to_string().contains("9007199254740992"));
}

#[laravel::test]
async fn summaries_keep_precise_fractions_for_formatting_and_ordinary_averages_numeric() {
    let entries = Schema::new([
        TextEntry::new("subtotal")
            .sum("orders", "price")
            .money("EUR")
            .money_locale("de-DE"),
        TextEntry::new("lowest").min("orders", "price"),
        TextEntry::new("highest").max("orders", "price"),
        TextEntry::new("average").avg("orders", "quantity"),
        TextEntry::new("mean_price").avg("orders", "price"),
    ])
    .subject(json!({
        "orders": [
            {"price": "9007199254740992.25", "quantity": 1},
            {"price": "9007199254740992.50", "quantity": 0},
            {"price": null, "quantity": 0}
        ]
    }));
    let schema = render(entries).await;

    assert_eq!(
        schema[0]["props"]["items"][0]["text"],
        "18014398509481984.75"
    );
    assert_eq!(schema[1]["props"]["state"], "9007199254740992.25");
    assert_eq!(schema[2]["props"]["state"], "9007199254740992.5");
    assert_eq!(schema[3]["props"]["state"], 1.0 / 3.0);
    assert_eq!(schema[4]["props"]["state"], "9007199254740992.375");
}

#[laravel::test]
async fn summaries_reject_incomplete_rows_and_invalid_numbers() {
    for row in [
        json!({}),
        json!({"price": false}),
        json!({"price": "unknown"}),
        json!({"price": "1e999"}),
    ] {
        let page = Page::new("settings").content([TextEntry::new("total")
            .subject(json!({"orders": [{"price": 4}, row]}))
            .sum("orders", "price")]);
        common::app([Panel::new("admin").pages([page])])
            .get(PAGE)
            .await
            .assert_server_error();
    }
}

#[laravel::test]
async fn localized_numbers_send_only_rounded_digits_and_resolve_each_items_locale() {
    let schema = render([
        TextEntry::new("stock")
            .state(json!([9_007_199_254_740_993_u64, "1234.565", "n/a"]))
            .numeric()
            .numeric_decimal_places(2)
            .numeric_locale(|context: Context| async move {
                Ok(if context.entry_state().is_number() {
                    "en-IN"
                } else {
                    "fr-FR"
                }
                .to_owned())
            }),
        TextEntry::new("price")
            .state(-123_450)
            .money("eur")
            .money_divide_by(100)
            .money_locale(|context: Context| async move {
                assert_eq!(context.entry_state(), -123_450);
                Ok("de-DE".to_owned())
            })
            .limit(8),
        TextEntry::new("amount")
            .state("123456.789")
            .money("USD")
            .money_locale("de-DE")
            .limit(3),
    ])
    .await;

    let numbers = &schema[0]["props"]["items"];
    assert_eq!(numbers[0]["text"], "9007199254740993.00");
    assert_eq!(numbers[0]["numberLocale"], "en-IN");
    assert!(numbers[0].get("currency").is_none());
    assert_eq!(numbers[1]["text"], "1234.56");
    assert_eq!(numbers[1]["numberLocale"], "fr-FR");
    assert_eq!(numbers[2]["text"], "n/a");
    assert!(numbers[2].get("numberLocale").is_none());
    let money = &schema[1]["props"]["items"][0];
    assert_eq!(money["text"], "-1234.50");
    assert_eq!(money["numberLocale"], "de-DE");
    assert_eq!(money["currency"], "EUR");
    let shortened = &schema[2]["props"]["items"][0];
    assert_eq!(shortened["text"], "123...");
    assert!(shortened.get("numberLocale").is_none());
    assert!(shortened.get("currency").is_none());
    for original in ["1234.565", "-123450", "123456"] {
        assert!(!schema.to_string().contains(original));
    }
}

#[laravel::test]
async fn custom_separators_and_locale_resets_leave_formatting_on_the_server() {
    let unused = |_| async { Err(laravel::Error::msg("unused locale")) };
    let entry = || TextEntry::new("amount").state(1234);
    let schema = render([
        entry()
            .numeric()
            .numeric_locale(unused)
            .numeric_thousands_separator(" "),
        entry()
            .numeric()
            .numeric_locale(unused)
            .without_numeric_locale(),
        entry()
            .money("EUR")
            .money_locale(unused)
            .without_money_locale(),
        entry().numeric().numeric_locale(unused).money("JPY"),
    ])
    .await;

    for (index, expected) in ["1 234", "1,234", "€1,234.00", "¥1,234"].iter().enumerate() {
        let item = &schema[index]["props"]["items"][0];
        assert_eq!(item["text"], *expected);
        assert!(item.get("numberLocale").is_none());
        assert!(item.get("currency").is_none());
    }
}

#[laravel::test]
async fn clearing_both_separator_overrides_restores_localization() {
    let amount = TextEntry::new("amount")
        .state(1234.5)
        .numeric()
        .numeric_locale("de-DE")
        .numeric_decimal_separator(":")
        .numeric_thousands_separator(" ");
    let schema = render([
        amount.clone().without_numeric_decimal_separator(),
        amount.clone().without_numeric_thousands_separator(),
        amount
            .without_numeric_decimal_separator()
            .without_numeric_thousands_separator(),
    ])
    .await;

    assert_eq!(schema[0]["props"]["items"][0]["text"], "1 234.5");
    assert_eq!(schema[1]["props"]["items"][0]["text"], "1,234:5");
    assert_eq!(schema[2]["props"]["items"][0]["text"], "1234.5");
    assert_eq!(schema[2]["props"]["items"][0]["numberLocale"], "de-DE");
}

#[laravel::test]
async fn markdown_resolves_once_for_both_limits_and_rendering() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&calls);
    let schema = render([TextEntry::new("description")
        .state("**Full** text")
        .limit(1)
        .markdown(move |_| {
            let first = counter.fetch_add(1, Ordering::Relaxed) == 0;
            async move { Ok(first) }
        })])
    .await;

    assert_eq!(calls.load(Ordering::Relaxed), 1);
    assert_eq!(schema[0]["props"]["markdown"], true);
    assert_eq!(schema[0]["props"]["items"][0]["text"], "**Full** text");
}

#[laravel::test]
async fn custom_text_entries_keep_their_props_and_format_html_without_sending_the_source() {
    let schema = render([TextEntry::custom(
        "status",
        CustomComponent::new("order-status", json!({"highlight": true})),
    )
    .state("private-status")
    .limit(1)
    .words(1)
    .format_state_using(|context, state| async move {
        assert_eq!(context.entry_state(), &state);
        Ok(HtmlString::new("<strong>Ready &amp; paid</strong>"))
    })])
    .await;

    assert_eq!(schema[0]["type"], "order-status");
    let props = &schema[0]["props"];
    assert_eq!(props["highlight"], true);
    assert_eq!(props["state"], Value::Null);
    assert_eq!(
        props["items"][0]["text"],
        json!({"html": "<strong>Ready &amp; paid</strong>", "plain": "Ready & paid"})
    );
    assert!(!schema.to_string().contains("private-status"));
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
            date(json!("2026-03-04T05:06:07+02:00")).date_time(),
            date(json!(1_709_528_767)).date(),
            date(json!("2026-03-04 05:06:07"))
                .time()
                .timezone("Asia/Tokyo"),
            date(json!("2026-03-04 05:06:07"))
                .time()
                .time_format("%H:%M")
                .timezone("America/New_York"),
            date(json!("yesterday")).date(),
            date(json!(now - 2 * 86_400 - 3_600)).since(),
            date(json!(now + 8 * 86_400 + 3_600)).since(),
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
async fn date_callbacks_keep_jiff_literals_and_offsets_while_names_follow_the_request() {
    let page = Page::new("settings").content([
        TextEntry::new("at")
            .state("2026-03-01T01:30:45Z")
            .timezone(|context: Context| async move {
                assert_eq!(context.entry_state(), "2026-03-01T01:30:45Z");
                task::yield_now().await;
                Ok("America/New_York".to_owned())
            })
            .time()
            .time_format(|_| async { Ok("%-I:%M %p %:z %Q".to_owned()) })
            .date_tooltip()
            .date_tooltip_format(|_| async { Ok("Saturday %%B %a %h %^B %F".to_owned()) }),
        TextEntry::new("later")
            .state(json!(Timestamp::now().as_second() + 25 * 3600))
            .since(),
    ]);
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([page])]);

    app.get(PAGE)
        .header("X-Locale", "ja")
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.items.0.text",
            "8:30 午後 -05:00 America/New_York",
        );
    app.get(PAGE)
        .header("X-Locale", "fr-FR")
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.tooltip",
            "Saturday %B sam. févr. FÉVRIER 2026-02-28",
        )
        .equals("page.schema.1.props.items.0.text", "dans 1 jour");

    app.get(PAGE)
        .header("X-Locale", "ar_EG")
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.items.0.text",
            "8:30 م -05:00 America/New_York",
        )
        .equals("page.schema.1.props.items.0.text", "خلال يوم واحد");

    for locale in [None, Some("en_US"), Some("unknown"), Some("zz_ZZ")] {
        let mut request = app.get(PAGE);
        if let Some(locale) = locale {
            request = request.header("X-Locale", locale);
        }
        request
            .await
            .assert_ok()
            .assert_inertia()
            .equals(
                "page.schema.0.props.items.0.text",
                "8:30 PM -05:00 America/New_York",
            )
            .equals(
                "page.schema.0.props.tooltip",
                "Saturday %B Sat Feb FEBRUARY 2026-02-28",
            )
            .equals("page.schema.1.props.items.0.text", "1 day from now");
    }

    let (japanese, french) = tokio::join!(
        async { app.get(PAGE).header("X-Locale", "ja").await },
        async { app.get(PAGE).header("X-Locale", "fr").await },
    );
    japanese.assert_ok().assert_inertia().equals(
        "page.schema.0.props.items.0.text",
        "8:30 午後 -05:00 America/New_York",
    );
    french.assert_ok().assert_inertia().equals(
        "page.schema.0.props.tooltip",
        "Saturday %B sam. févr. FÉVRIER 2026-02-28",
    );
}

#[laravel::test]
async fn localized_dates_keep_native_numeric_directives_and_textual_flags() {
    let numeric = "%_d|%-I:%M|%.3f|%:z|%Q";
    let at = || {
        TextEntry::new("at")
            .state("2026-03-01T01:30:45.123456789Z")
            .timezone("America/New_York")
            .date()
    };
    let page = Page::new("settings").content([
        at().date_format(numeric),
        at().date_format("%A|%h|%^B|%#B|%p|%P|%#p"),
        at().date_format("%c|%r|Saturday %%B %%%B"),
        TextEntry::new("ancient")
            .state("0000-01-01T00:00:00Z")
            .date()
            .date_format("%^A %F"),
        TextEntry::new("month")
            .state("2026-03-02T12:00:00Z")
            .date()
            .date_format("%F | %b %Y | %-d %b"),
    ]);
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([page])]);
    let english = app.get(PAGE).header("X-Inertia", "true").await;
    english.assert_ok();
    let french = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .header("X-Locale", "fr_FR")
        .await;
    french.assert_ok();
    let english = &english.json()["props"]["page"]["schema"];
    let french = &french.json()["props"]["page"]["schema"];
    assert_eq!(
        french[0]["props"]["items"][0]["text"],
        english[0]["props"]["items"][0]["text"]
    );
    assert_eq!(
        french[1]["props"]["items"][0]["text"],
        "samedi|févr.|FÉVRIER|février|PM|pm|pm"
    );
    assert_eq!(
        english[2]["props"]["items"][0]["text"],
        "2026 M02 28, Sat 20:30:45|8:30:45 PM|Saturday %B %February"
    );
    assert_eq!(
        french[2]["props"]["items"][0]["text"],
        "2026 M02 28, sam. 20:30:45|8:30:45 PM|Saturday %B %février"
    );
    assert_eq!(french[3]["props"]["items"][0]["text"], "SAMEDI 0000-01-01");
    app.get(PAGE)
        .header("X-Locale", "ru")
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.4.props.items.0.text",
            "2026-03-02 | март 2026 | 2 мар.",
        );
    app.get(PAGE)
        .header("X-Locale", "tr_TR")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.3.props.items.0.text", "CUMARTESİ 0000-01-01");
}

#[laravel::test]
async fn character_and_word_limits_trim_whitespace_and_skip_html() {
    let text = |state: &str| TextEntry::new("text").state(state);

    assert_eq!(
        texts(vec![
            text("Héllo wörld").limit(4),
            text("abc  def").limit(4).limit_end("~"),
            text("  The quick").words(1),
            text("a b").words(2),
            text("**Bold** text").markdown(true).limit(2).prefix("> "),
        ])
        .await,
        ["Héll...", "abc~", "  The...", "a b", "**Bold** text"]
    );
}

#[laravel::test]
async fn the_last_format_or_tooltip_replaces_earlier_ones() {
    let entry = || TextEntry::new("at").state("2026-03-04 05:06:07");
    let schema = render((
        entry()
            .format_state_using(|_, _| async { Ok("Custom") })
            .date(),
        entry()
            .date()
            .format_state_using(|_, _| async { Ok("Custom") }),
        entry().date_tooltip().tooltip("Fixed"),
        entry()
            .tooltip("Fixed")
            .date_tooltip()
            .date_tooltip_format("%Y"),
    ))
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
            .tooltip(
                |context: Context| async move { Ok(format!("Tag {}", context.entry_state())) },
            ),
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
            .prefix_actions([TextEntry::new("edit").state("Edit")]),
    ])
    .await;

    assert_eq!(schema[0]["props"]["alignment"], "end");
    assert_eq!(schema[0]["schema"][0]["props"]["slot"], "belowLabel");
    assert_eq!(schema[0]["schema"][1]["props"]["slot"], "prefixActions");
}

#[laravel::test]
async fn entry_slots_replace_or_remove_content_and_keep_callback_alignment() {
    let schema = render((
        TextEntry::new("name")
            .key("name")
            .below_label("Office")
            .above_content(|_| async { Ok("unused") })
            .without_above_content()
            .after_label(HtmlString::new("<b>New</b>"))
            .below_label(|_| async { Ok(vec!["0", "Office"]) })
            .below_content(|_| async {
                Ok(Schema::end(("Hours", HtmlString::new("<b>9–5</b>"))))
            }),
        RepeatableEntry::new("teams")
            .above_label("Old")
            .without_above_label()
            .below_label(|_| async { Ok("Directory") }),
    ))
    .await;

    let slots = &schema[0]["schema"];
    assert_eq!(slots.as_array().expect("slots").len(), 3);
    assert_eq!(slots[0]["props"]["slot"], "belowLabel");
    assert_eq!(slots[0]["schema"][0]["props"]["content"], "0");
    assert_eq!(slots[0]["schema"][1]["props"]["content"], "Office");
    assert_eq!(
        slots[1]["schema"][0]["props"]["content"]["html"],
        "<b>New</b>"
    );
    assert_eq!(slots[2]["schemaLayout"]["alignment"], "end");
    assert_eq!(slots[2]["schema"][1]["props"]["content"]["plain"], "9–5");
    assert_eq!(
        schema[1]["schema"][0]["schema"][0]["props"]["content"],
        "Directory"
    );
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
            .schema([TextEntry::new("name")]),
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
            ),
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
    let schema = render((
        entry().copyable(true).copy_message("  "),
        entry().copyable(state("copy").is_true()),
        entry().copy_message("Done"),
    ))
    .await;

    assert_eq!(schema[0]["props"]["copyMessage"], "Copied");
    assert_eq!(schema[1]["props"]["copyMessage"], "Copied");
    assert!(schema[2]["props"].get("copyMessage").is_none());
}
