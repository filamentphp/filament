//! Read-only timed refreshes and native duration configuration.

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use filament::actions::Action;
use filament::expression::state;
use filament::forms::{Checkbox, Form, TextInput};
use filament::infolists::RepeatableEntry;
use filament::schemas::{Component, CustomComponent, DisplayItem, DisplayItems, Section, Text};
use filament::{Context, Page, Panel, Upload};
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::PAGE;

#[laravel::test]
async fn durations_replace_callbacks_and_support_the_full_millisecond_range() {
    let replaced = Text::new("Replaced")
        .key("replaced")
        .poll(|_: Context| async { panic!("the replaced interval callback ran") });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        Text::new("Off").key("off"),
        Text::new("Minimum")
            .key("minimum")
            .poll(Duration::from_millis(1)),
        Text::new("Maximum")
            .key("maximum")
            .poll(Duration::from_millis(2_147_483_647)),
        replaced.clone().poll(Duration::from_secs(10)),
        replaced.clone().key("removed").without_polling(),
        replaced
            .key("restored")
            .without_polling()
            .poll(Duration::from_millis(2)),
    ])])]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let schema = &page["props"]["page"]["schema"];
    assert!(schema[0].get("pollingInterval").is_none());
    assert_eq!(schema[1]["pollingInterval"], 1);
    assert_eq!(schema[2]["pollingInterval"], 2_147_483_647);
    assert_eq!(schema[3]["pollingInterval"], 10_000);
    assert!(schema[4].get("pollingInterval").is_none());
    assert_eq!(schema[5]["pollingInterval"], 2);

    for key in ["off", "removed", "missing"] {
        app.post(PAGE)
            .json(common::call(key, "filament:refresh", json!({}), json!({})))
            .await
            .assert_status(404);
    }
}

#[laravel::test]
async fn contextual_intervals_can_stop_without_removing_the_current_content() {
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        Text::new("Revenue")
            .key("total")
            .poll(|context: Context| async move {
                Ok(if context.request().header("x-paused").is_some() {
                    None
                } else {
                    Some(Duration::from_millis(250))
                })
            })
            .hidden(|context: Context| async move {
                Ok(context.request().header("x-hidden").is_some())
            }),
    ])])]);
    let read = || {
        app.post(PAGE).json(common::call(
            "total",
            "filament:refresh",
            json!({}),
            json!({}),
        ))
    };
    let active = read().await.assert_ok().json();
    assert_eq!(active["result"]["pollingInterval"], 250);
    assert_eq!(active.as_object().expect("response").len(), 1);

    let paused = read().header("x-paused", "1").await.assert_ok().json();
    assert_eq!(paused["result"]["props"]["content"], "Revenue");
    assert!(paused["result"].get("pollingInterval").is_none());
    assert_eq!(paused.as_object().expect("response").len(), 1);
    read().header("x-hidden", "1").await.assert_status(404);
}

#[laravel::test]
async fn refreshing_a_form_branch_reads_the_draft_without_hooks_saves_or_sibling_renders() {
    let writes = Arc::new(AtomicUsize::new(0));
    let updated = Arc::clone(&writes);
    let submitted = Arc::clone(&writes);
    let form = Form::new("filters")
        .schema((
            TextInput::new("period")
                .default("month")
                .after_state_updated(move |_| {
                    updated.fetch_add(1, Ordering::Relaxed);
                    async { Ok(()) }
                }),
            Section::new("Sales")
                .key("sales")
                .poll(|context: Context| async move {
                    let duration = if context.get_string("period").as_deref() == Some("year") {
                        30
                    } else {
                        5
                    };
                    context.set("period", "interval-only");
                    Ok(Some(Duration::from_secs(duration)))
                })
                .schema([Text::new(|context: Context| async move {
                    Ok(context.get_string("period").unwrap_or_default())
                })]),
            Text::new(|_: Context| async {
                Err::<String, _>(laravel::Error::msg("an unrelated component rendered"))
            }),
        ))
        .submit_using(move |_, _: Value| {
            submitted.fetch_add(1, Ordering::Relaxed);
            async { Ok(()) }
        });
    let app = common::form_app(form);
    let response = app
        .post(PAGE)
        .json(json!({
            "component": "filters.sales", "method": "filament:refresh",
            "state": { "period": "year" }, "updated": ["period"],
            "old": { "period": "month" }
        }))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["result"]["pollingInterval"], 30_000);
    assert_eq!(response["result"]["schema"][0]["props"]["content"], "year");
    assert_eq!(response.as_object().expect("response").len(), 1);
    assert_eq!(writes.load(Ordering::Relaxed), 0);
}

#[laravel::test]
async fn invalid_native_durations_are_rejected_without_evaluating_callbacks_at_startup() {
    for interval in [
        Duration::ZERO,
        Duration::from_nanos(1),
        Duration::from_micros(1_500),
        Duration::from_millis(2_147_483_648),
        Duration::MAX,
    ] {
        let app = common::app([Panel::new("admin").pages([
            Page::new("settings").content([Text::new("Invalid").key("total").poll(interval)])
        ])]);
        let error = app.boot().await.expect_err("invalid duration");
        assert!(error.to_string().contains("whole milliseconds"), "{error}");
    }

    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        Text::new("Invalid")
            .key("total")
            .poll(|_: Context| async { Ok(Some(Duration::ZERO)) }),
    ])])]);
    app.boot()
        .await
        .expect("the callback is not run at startup");
    app.post(PAGE)
        .json(common::call(
            "total",
            "filament:refresh",
            json!({}),
            json!({}),
        ))
        .await
        .assert_status(500);
}

#[laravel::test]
async fn polling_checks_keys_read_only_descendants_and_direct_submission_at_startup() {
    let summary = Section::new("Summary")
        .key("summary")
        .poll(Duration::from_secs(10));
    let write = CustomComponent::new("editor", ())
        .key("editor")
        .write_method("save", |_, _: Value| async { Ok(()) });
    let invalid: [Component; 11] = [
        Text::new("No key").poll(Duration::from_secs(10)).into(),
        Text::new("No key")
            .poll(|_: Context| async { panic!("the invalid target callback ran") })
            .into(),
        Form::new("edit")
            .schema([Text::new("Blank key")
                .key(" ")
                .poll(Duration::from_secs(10))])
            .into(),
        summary.clone().schema([TextInput::new("title")]).into(),
        summary.clone().schema([Form::new("edit")]).into(),
        summary.clone().schema([Action::new("save")]).into(),
        summary.clone().schema([write.clone()]).into(),
        summary.clone().after_header([write]).into(),
        summary
            .clone()
            .schema([
                RepeatableEntry::new("items").schema([CustomComponent::new("upload", ())
                    .key("upload")
                    .upload(Upload::new("documents"))]),
            ])
            .into(),
        RepeatableEntry::new("items")
            .schema([Text::new("Individual item")
                .key("item")
                .poll(Duration::from_secs(10))])
            .into(),
        Form::new("edit")
            .submit_directly(true)
            .schema([summary])
            .into(),
    ];
    for component in invalid {
        let app =
            common::app([Panel::new("admin").pages([Page::new("settings").content([component])])]);
        let error = app.boot().await.expect_err("invalid polling target");
        assert!(error.to_string().contains("polling"), "{error}");
    }
}

#[laravel::test]
async fn refreshes_recheck_dynamic_read_only_descendants_before_evaluating_the_interval() {
    let summary = Section::new("Summary")
        .key("summary")
        .poll(|_: Context| async { Err::<Option<Duration>, _>(laravel::abort(418)) })
        .schema(|_| async {
            Ok([CustomComponent::new("editor", ())
                .key("editor")
                .write_method("save", |_, _: Value| async { Ok(()) })])
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([summary])])]);
    app.post(PAGE)
        .json(common::call(
            "summary",
            "filament:refresh",
            json!({}),
            json!({}),
        ))
        .await
        .assert_status(500);
}

#[laravel::test]
async fn polling_and_realtime_reject_upload_owners_in_dynamic_display_items() {
    for refresh in ["polling", "realtime", "removed"] {
        for depth in 0..=2 {
            let mut projection = CustomComponent::new("rows", ())
                .display_items(DisplayItems::new("row", [DisplayItem::new("two", ())]))
                .schema(|context: Context| async move {
                    Ok(if context.request().header("x-upload").is_some() {
                        vec![
                            CustomComponent::new("upload", ())
                                .key("upload")
                                .upload(Upload::new("documents"))
                                .into(),
                        ]
                    } else {
                        vec![Component::from(Text::new("Revenue"))]
                    })
                });
            if depth == 2 {
                projection = CustomComponent::new("rows", ())
                    .display_items(DisplayItems::new("row", [DisplayItem::new("one", ())]))
                    .schema(move |_| {
                        let projection = projection.clone();
                        async move { Ok([projection]) }
                    });
            }
            let target = if depth == 0 {
                projection
            } else {
                CustomComponent::new("summary", ()).schema([projection])
            }
            .key("summary");
            let target = match refresh {
                "polling" => target.poll(Duration::from_secs(1)),
                "realtime" => target.realtime(|_: Context| async { Ok(false) }),
                _ => target
                    .poll(Duration::from_secs(1))
                    .without_polling()
                    .realtime(true)
                    .realtime(false),
            };
            let app =
                common::app([Panel::new("admin").pages([Page::new("settings").content([target])])]);
            app.get(PAGE).await.assert_ok();
            app.get(PAGE)
                .header("x-upload", "1")
                .await
                .assert_status(if refresh == "removed" { 200 } else { 500 });
            if refresh == "polling" {
                app.post(PAGE)
                    .header("x-upload", "1")
                    .json(common::call(
                        "summary",
                        "filament:refresh",
                        json!({}),
                        json!({}),
                    ))
                    .await
                    .assert_status(500);
            }
        }
    }
}

#[laravel::test]
async fn polling_keeps_intervals_for_expression_hidden_targets_and_ancestors() {
    let server_hidden = Text::new("Server hidden")
        .key("server")
        .poll(|_: Context| async { panic!("evaluated for server-hidden content") });
    let form = Form::new("filters").schema((
        Checkbox::new("show").default(false),
        Text::new("Own expression")
            .key("own")
            .hidden(state("show").is(false))
            .poll(|_: Context| async { Ok(Some(Duration::from_secs(1))) }),
        Section::new("Hidden ancestor")
            .hidden(state("show").is(false))
            .schema([Text::new("Inherited expression")
                .key("inherited")
                .poll(Duration::from_secs(1))]),
        server_hidden.clone().hidden(true),
        Section::new("Server ancestor")
            .hidden(|_: Context| async { Ok(true) })
            .schema([server_hidden.key("serverChild")]),
    ));
    let app = common::form_app(form);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let schema = &page["props"]["page"]["schema"][0]["schema"];
    assert_eq!(schema[1]["pollingInterval"], 1_000);
    assert_eq!(schema[2]["schema"][0]["pollingInterval"], 1_000);
    assert_eq!(schema[3]["hidden"], true);
    assert!(schema[3].get("pollingInterval").is_none());
    assert_eq!(schema[4]["hidden"], true);
    assert!(schema[4].get("schema").is_none());
}

#[laravel::test]
async fn polling_rejects_dynamic_targets_in_direct_submit_forms_before_visibility_and_callbacks() {
    for hidden in [false, true] {
        let form = Form::new("draft")
            .submit_directly(true)
            .schema([Section::new("Summary").schema(move |_| async move {
                Ok([Text::new("Revenue")
                    .key("total")
                    .hidden(hidden)
                    .poll(|_: Context| async { panic!("evaluated before validation") })])
            })]);
        let app = common::form_app(form);
        app.get(PAGE).await.assert_status(500);
        app.post(PAGE)
            .header("X-Filament-Form", "draft")
            .json(json!({}))
            .await
            .assert_status(500);
    }
}
