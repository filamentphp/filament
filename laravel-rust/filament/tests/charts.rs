//! Chart settings and the read-only plot's request scope.

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use filament::expression::state;
use filament::forms::{Form, TextInput};
use filament::schemas::{Chart, EmptyState};
use filament::{Color, Context, HtmlString, Page, Panel};
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::PAGE;

#[laravel::test]
async fn only_the_visible_plot_reads_data_once_and_shares_it_with_isolated_settings() {
    let reads = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&reads);
    let chart = Chart::new(|_: Context| async { Ok("line".to_owned()) })
        .heading("Sales")
        .state_path("report")
        .visible(
            |context: Context| async move { Ok(context.request().header("x-hidden").is_none()) },
        )
        .lazy_loaded(|context: Context| async move { Ok(context.get("period") == "year") })
        .lazy_loading_placeholder(|context: Context| async move {
            Ok(context
                .get_string("period")
                .map(|period| HtmlString::new(format!("<span>{period}</span>"))))
        })
        .poll(|context: Context| async move {
            Ok((context.get("period") == "year").then_some(Duration::from_secs(60)))
        })
        .data(move |context: Context| {
            let count = counter.fetch_add(1, Ordering::Relaxed) + 1;
            async move {
                assert_eq!(context.get("period"), "year");
                context.set("period", "month");
                Ok(json!({"datasets": [{"data": [count]}]}))
            }
        })
        .empty(|context: Context, data: Value| async move {
            assert_eq!(context.get("period"), "year");
            context.set("period", "month");
            Ok(data["datasets"][0]["data"][0] != 1)
        })
        .empty_state(|context: Context, default: EmptyState| async move {
            Ok(default.description(context.get_string("period").unwrap_or_default()))
        })
        .options(|context: Context, data: Value| async move {
            assert_eq!(context.get("period"), "year");
            let count = data["datasets"][0]["data"][0].as_u64().unwrap();
            assert_eq!(count, 1, "empty plots don't resolve options");
            Ok(json!({"scales": {"y": {"max": count * 2}}}))
        })
        .chart_assistive_content(|context: Context, data: Value| async move {
            assert_eq!(context.get("period"), "year");
            context.set("period", "month");
            let count = &data["datasets"][0]["data"][0];
            assert_eq!(count, 1, "empty plots don't resolve summaries");
            Ok(HtmlString::new(format!("Sold <strong>{count}</strong>")))
        });
    let app = common::form_app(
        Form::new("settings").schema((TextInput::new("period").default("year"), chart)),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let children = &page["props"]["page"]["schema"][0]["schema"][1]["schema"];
    let empty = &children[0]["schema"][0]["props"];
    assert_eq!(empty["heading"], "No data to display");
    assert_eq!(empty["icon"], "schemas::chart.empty-state");
    assert_eq!(empty["iconColor"], "gray");
    assert_eq!(empty["contained"], false);
    assert_eq!(empty["description"], "year");
    assert_eq!(
        children[1]["lazyLoaded"]["placeholder"],
        "<span>year</span>"
    );
    assert_eq!(reads.load(Ordering::Relaxed), 0);

    let read = |method| {
        app.post(PAGE).json(common::call(
            "settings.sales::report::chart.plot",
            method,
            json!({}),
            json!({"period":"year"}),
        ))
    };
    let loaded = read("filament:load").await.assert_ok().json();
    let plot = &loaded["result"];
    assert_eq!(plot["pollingInterval"], 60_000);
    assert_eq!(plot["props"]["data"]["datasets"][0]["data"][0], 1);
    assert_eq!(plot["props"]["options"]["scales"]["y"]["max"], 2);
    assert_eq!(plot["props"]["chartAssistiveContent"]["plain"], "Sold 1");
    assert_eq!(plot["props"]["placeholder"], "<span>year</span>");
    let refreshed = read("filament:refresh").await.assert_ok().json();
    assert_eq!(
        refreshed["result"]["props"],
        json!({"emptyStateHeading": "No data to display"})
    );
    read("filament:refresh")
        .header("x-hidden", "1")
        .await
        .assert_status(404);
    assert_eq!(reads.load(Ordering::Relaxed), 2);
}

#[laravel::test]
async fn replacing_settings_drops_callbacks_and_only_infers_keys_when_needed() {
    let base = Chart::new("bubble")
        .heading(|_: Context| async { Ok("Products".to_owned()) })
        .description(|_: Context| async { Ok("Products sold".to_owned()) })
        .collapsible(true)
        .lazy_loaded(true)
        .poll(Duration::from_secs(5))
        .lazy_loading_placeholder(HtmlString::new("Loading"))
        .empty_state(EmptyState::new("No products"))
        .empty(|_: Context| async { Ok(true) })
        .options(|_: Context| async { Ok(json!({"animation": false})) })
        .chart_assistive_content(|_: Context| async { Ok("Three products") })
        .color(Color::Info)
        .max_height(|_: Context| async { Ok("12rem".to_owned()) })
        .data(|_: Context| async { panic!("replaced data callback") });
    let eager = base
        .lazy_loaded(false)
        .without_polling()
        .without_lazy_loading_placeholder()
        .without_heading()
        .without_description()
        .without_max_height()
        .collapsible(false)
        .without_options()
        .without_chart_assistive_content()
        .without_empty_state()
        .data(json!({}))
        .empty(false);
    let rich = eager
        .clone()
        .key("explicit")
        .heading(HtmlString::new("<b>Products</b>"))
        .description(|_: Context| async { Ok(HtmlString::new("<em>Today</em>")) })
        .max_height("18rem")
        .options(json!({}))
        .chart_assistive_content("No sales")
        .poll(Duration::from_secs(1));
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        eager.clone(),
        eager.without_empty_condition(),
        rich,
    ])])]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let schema = &page["props"]["page"]["schema"];
    assert_eq!(
        schema[0],
        json!({
            "type": "chart", "props": {"heading": null, "description": null, "collapsible": false},
            "schema": [{"type": "chart-plot", "props": {
                "chartType": "bubble", "color": "info", "maxHeight": null,
                "options": null, "data": {}, "chartAssistiveContent": null
            }}]
        })
    );
    assert_eq!(
        schema[1]["schema"][0]["props"]["emptyStateHeading"],
        "No data to display"
    );
    assert_eq!(schema[2]["props"]["heading"]["plain"], "Products");
    assert_eq!(schema[2]["props"]["description"]["html"], "<em>Today</em>");
    let plot = &schema[2]["schema"][0];
    assert_eq!(plot["key"], "explicit.plot");
    assert_eq!(plot["pollingInterval"], 1000);
    assert_eq!(plot["props"]["maxHeight"], "18rem");
    assert_eq!(plot["props"]["options"], json!({}));
    assert_eq!(plot["props"]["chartAssistiveContent"], "No sales");
}

#[laravel::test]
async fn the_empty_state_and_its_slot_replace_and_remove_each_other_in_either_order() {
    let first = EmptyState::new("First");
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("period").default("Today"),
            Chart::new("line")
                .heading("Sales")
                .empty_state(first.clone())
                .slot("emptyState", [EmptyState::new("Second")]),
            Chart::new("bar")
                .heading("Orders")
                .slot("emptyState", [first.clone()])
                .empty_state(|context: Context, default: EmptyState| async move {
                    Ok(default.heading(context.get_string("period").unwrap_or_default()))
                })
                .state_path("report"),
            Chart::new("pie")
                .slot("emptyState", [first])
                .without_empty_state(),
        )),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let schema = &page["props"]["page"]["schema"][0]["schema"];
    for (index, heading) in [(1, "Second"), (2, "Today")] {
        let children = schema[index]["schema"].as_array().unwrap();
        assert_eq!(children.len(), 2);
        assert_eq!(children[0]["schema"][0]["props"]["heading"], heading);
        assert_eq!(children[1]["type"], "chart-plot");
    }
    assert!(schema[3].get("key").is_none());
    assert_eq!(schema[3]["schema"][0]["type"], "chart-plot");
}

#[laravel::test]
async fn charts_validate_keys_settings_and_empty_state_fields_without_calling_the_heading() {
    for (chart, problem) in [
        (
            Chart::new("pie")
                .heading(|_: Context| async {
                    Err::<String, _>(laravel::Error::msg("heading evaluated"))
                })
                .lazy_loaded(true),
            "key() or a fixed heading",
        ),
        (
            Chart::new("line")
                .heading("!!!")
                .poll(Duration::from_secs(1)),
            "key() or a fixed heading",
        ),
        (
            Chart::new("line").heading("Orders").poll(Duration::ZERO),
            "a polling interval must be between",
        ),
        (
            Chart::new("line")
                .heading("Orders")
                .lazy_loaded(state("defer").is(true)),
            "lazy_loaded() does not accept an expression",
        ),
        (
            Chart::new("bar").collapsible(state("collapse").is(true)),
            "chart settings do not accept expressions",
        ),
        (
            Chart::new("bar")
                .heading("Orders")
                .empty_state(EmptyState::new("No orders").footer([TextInput::new("note")])),
            "field [note] cannot bind to the surrounding form",
        ),
    ] {
        let form = Form::new("settings").schema([chart]);
        let error =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
                .create()
                .boot()
                .await
                .expect_err("invalid chart")
                .to_string();
        assert!(error.contains(problem), "{error}");
    }
}

#[laravel::test]
async fn invalid_plot_inputs_and_dynamic_empty_state_fields_fail_the_request() {
    for chart in [
        Chart::new(|_: Context| async { Ok("unknown".to_owned()) })
            .data(|_: Context| async { panic!("invalid type must fail before reading data") }),
        Chart::new("line").data(json!([1, 2])),
        Chart::new("line")
            .empty(false)
            .options(json!("not an object")),
        Chart::new("line").heading("Orders").empty_state(
            |_: Context, default: EmptyState| async move {
                Ok(default.footer([TextInput::new("note")]))
            },
        ),
    ] {
        let app = common::form_app(Form::new("settings").schema([chart]));
        app.get(PAGE).await.assert_server_error();
    }
}
