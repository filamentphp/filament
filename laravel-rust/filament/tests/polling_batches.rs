//! Native batch limits, error statuses and request-local resolution.

use crate::common;

use std::io;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use filament::forms::{Form, TextInput};
use filament::schemas::{CustomComponent, Section, Text};
use filament::{Context, Page, Panel};
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::PAGE;

#[laravel::test]
async fn malformed_batches_fail_before_rendering_and_limits_count_utf8_bytes() {
    let renders = Arc::new(AtomicUsize::new(0));
    let count = Arc::clone(&renders);
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        Text::new(move |_| {
            count.fetch_add(1, Ordering::Relaxed);
            async { Ok("Revenue".to_owned()) }
        })
        .key("total")
        .poll(Duration::from_secs(1)),
    ])])]);
    let oversized = std::iter::once("total".to_owned())
        .chain((1..=50).map(|index| format!("missing{index}")))
        .collect::<Vec<_>>();
    for components in [
        Value::Null,
        json!("total"),
        json!({ "0": "total" }),
        json!([]),
        json!(oversized),
        json!(["total", ""]),
        json!(["total", " \t\n"]),
        json!(["total", null]),
        json!(["total", false]),
        json!(["total", 7]),
        json!(["total", ["other"]]),
        json!(["total", "x".repeat(1025)]),
        json!(["total", format!("{}x", "é".repeat(512))]),
    ] {
        app.post(PAGE)
            .json(common::call(
                "total",
                "filament:refresh",
                json!({ "components": components }),
                json!({}),
            ))
            .await
            .assert_status(422);
    }
    assert_eq!(renders.load(Ordering::Relaxed), 0);

    let response = app
        .post(PAGE)
        .json(common::call(
            "total",
            "filament:refresh",
            json!({ "components": ["total"] }),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["result"].as_array().expect("batch results").len(),
        1
    );
    assert_eq!(response["result"][0]["status"], 200);

    let components = std::iter::once("total".to_owned())
        .chain(std::iter::once("é".repeat(512)))
        .chain((2..50).map(|index| format!("missing{index}")))
        .collect::<Vec<_>>();
    let response = app
        .post(PAGE)
        .json(common::call(
            "total",
            "filament:refresh",
            json!({ "components": components }),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    let results = response["result"].as_array().expect("batch results");
    assert_eq!(results.len(), 50);
    assert_eq!(results[0]["status"], 200);
    for result in &results[1..] {
        assert_eq!(result["status"], 404);
        assert_eq!(result["result"], Value::Null);
    }
    assert_eq!(renders.load(Ordering::Relaxed), 2);
}

#[laravel::test]
async fn batches_preserve_native_statuses_and_application_mappings_without_error_details() {
    let reports = Arc::new(AtomicUsize::new(0));
    let count = Arc::clone(&reports);
    let mut components = vec![
        Text::new("Revenue")
            .key("total")
            .poll(Duration::from_secs(1)),
        Text::new(|_| async {
            Err::<String, laravel::Error>(io::Error::other("private mapped failure").into())
        })
        .key("mapped")
        .poll(Duration::from_secs(1)),
        Text::new(|_| async {
            Err::<String, _>(laravel::Error::new(
                307,
                io::Error::other("private explicit redirect"),
            ))
        })
        .key("redirect")
        .poll(Duration::from_secs(1)),
    ];
    let mut keys = vec![
        "total".to_owned(),
        "mapped".to_owned(),
        "redirect".to_owned(),
    ];
    for status in [403, 409, 422, 429, 500, 503] {
        let key = format!("status{status}");
        keys.push(key.clone());
        components.push(
            Text::new(move |_| async move {
                Err::<String, _>(laravel::abort_with(status, "private status failure"))
            })
            .key(key)
            .poll(Duration::from_secs(1)),
        );
    }
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content(components)])])
            .with_errors(move |errors, _| {
                errors.status::<io::Error>(425).report_all(move |_| {
                    count.fetch_add(1, Ordering::Relaxed);
                });
            })
            .create();
    let response = app
        .post(PAGE)
        .json(common::call(
            "total",
            "filament:refresh",
            json!({ "components": keys }),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    let results = response["result"].as_array().expect("batch results");
    assert_eq!(results[0]["status"], 200);
    for (index, status) in [425, 307, 403, 409, 422, 429, 500, 503]
        .into_iter()
        .enumerate()
    {
        assert_eq!(
            results[index + 1],
            json!({ "component": keys[index + 1], "status": status, "result": null })
        );
    }
    assert_eq!(response.as_object().expect("response").len(), 1);
    assert_eq!(reports.load(Ordering::Relaxed), 2);
}

#[laravel::test]
async fn a_target_panic_does_not_discard_healthy_results_or_skip_later_access_refusals() {
    let reports = Arc::new(AtomicUsize::new(0));
    let count = Arc::clone(&reports);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content((
        Text::new("Revenue")
            .key("total")
            .poll(Duration::from_secs(1)),
        Text::new("Pending").key("interval").poll(
            async |_: Context| -> laravel::Result<Option<Duration>> {
                panic!("private interval panic")
            },
        ),
        Text::new(async |_: Context| -> laravel::Result<String> { panic!("private render panic") })
            .key("content")
            .poll(Duration::from_secs(1)),
        Text::new(|_| async { Err::<String, _>(laravel::abort(403)) })
            .key("denied")
            .poll(Duration::from_secs(1)),
    ))])])
    .with_errors(move |errors, _| {
        errors.report_all(move |_| {
            count.fetch_add(1, Ordering::Relaxed);
        });
    })
    .create();
    let response = app
        .post(PAGE)
        .json(common::call(
            "total",
            "filament:refresh",
            json!({ "components": ["total", "interval", "content", "denied"] }),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["result"][0]["result"]["props"]["content"],
        "Revenue"
    );
    for (index, (component, status)) in [("interval", 500), ("content", 500), ("denied", 403)]
        .into_iter()
        .enumerate()
    {
        assert_eq!(
            response["result"][index + 1],
            json!({ "component": component, "status": status, "result": null })
        );
    }
    assert_eq!(reports.load(Ordering::Relaxed), 2);
}

#[laravel::test]
async fn batches_reuse_the_resolved_tree_and_keep_every_target_on_the_same_isolated_draft() {
    let resolutions = Arc::new(AtomicUsize::new(0));
    let count = Arc::clone(&resolutions);
    let form = Form::new("filters")
        .fill_using(|_| async { Err::<Value, _>(laravel::Error::msg("polling filled the form")) })
        .submit_using(|_, _: Value| async {
            Err::<(), _>(laravel::Error::msg("polling submitted the form"))
        })
        .schema((
            TextInput::new("period")
                .after_state_updated(|_| async { panic!("polling ran a field update hook") }),
            Section::new("").schema(move |_: Context| {
                let resolution = count.fetch_add(1, Ordering::Relaxed) + 1;
                async move {
                    Ok((
                        CustomComponent::new("summary", move |context: Context| async move {
                            let period = context.get_string("period").unwrap_or_default();
                            context.set("period", "render-only");
                            Ok(json!({ "period": period, "resolution": resolution }))
                        })
                        .key("first")
                        .poll(|context: Context| async move {
                            context.set("period", "interval-only");
                            Ok(Some(Duration::from_secs(1)))
                        })
                        .method("load", |_, _: Value| async {
                            Err::<(), _>(laravel::Error::msg(
                                "polling invoked an arbitrary reading method",
                            ))
                        }),
                        CustomComponent::new("summary", move |context: Context| async move {
                            Ok(json!({
                                "period": context.get_string("period").unwrap_or_default(),
                                "resolution": resolution,
                            }))
                        })
                        .key("second")
                        .poll(Duration::from_secs(1)),
                        CustomComponent::new("writer", ())
                            .key("writer")
                            .write_method("save", |_, _: Value| async {
                                Err::<(), _>(laravel::Error::msg(
                                    "polling invoked a writing method",
                                ))
                            }),
                    ))
                }
            }),
        ));
    let app = common::form_app(form);
    app.post(PAGE)
        .json(common::call(
            "filters.first",
            "filament:refresh",
            json!({}),
            json!({ "period": "year" }),
        ))
        .await
        .assert_ok();
    // Resolving the form may take several passes to settle its submitted values.
    let single_resolutions = resolutions.swap(0, Ordering::Relaxed);
    assert!(single_resolutions > 0);

    let response = app
        .post(PAGE)
        .json(json!({
            "component": "filters.first", "form": "filters", "method": "filament:refresh",
            "arguments": {
                "components": ["filters.first", "filters.second", "filters.writer"],
                "method": "save",
            },
            "state": { "period": "year" }, "updated": ["period"],
            "old": { "period": "month" },
        }))
        .await
        .assert_ok()
        .json();
    assert_eq!(resolutions.load(Ordering::Relaxed), single_resolutions);
    for index in 0..2 {
        assert_eq!(response["result"][index]["status"], 200);
        assert_eq!(
            response["result"][index]["result"]["props"],
            json!({ "period": "year", "resolution": single_resolutions })
        );
    }
    assert_eq!(
        response["result"][2],
        json!({ "component": "filters.writer", "status": 404, "result": null })
    );
    assert_eq!(response.as_object().expect("response").len(), 1);
}
