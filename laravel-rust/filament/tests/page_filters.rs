//! Page filters, which stats and charts read, and chart filters.
#![cfg(feature = "database")]

use crate::common;

use std::sync::{Arc, Mutex};
use std::time::Duration;

use filament::forms::{Select, SelectOption, TextInput};
use filament::schemas::{Chart, Section, Stat, Text};
use filament::tables::FiltersLayout;
use filament::{Context, Page, Panel};
use laravel::auth;
use laravel::hash::PasswordHash;
use laravel::model::{Users, model};
use laravel::testing::prelude::*;
use serde_json::Value;

const SALES: &str = "/admin/sales";

#[model]
#[derive(Default, auth::Authenticatable)]
struct Viewer {
    id: u64,
    email: String,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<auth::RememberToken>,
}

fn viewer(id: u64) -> Viewer {
    Viewer {
        id,
        ..Viewer::default()
    }
}

async fn region(context: &Context) -> laravel::Result<Option<String>> {
    Ok(context
        .page_filters()
        .await?
        .get("region")
        .and_then(Value::as_str)
        .map(ToOwned::to_owned))
}

fn region_stat() -> Stat {
    Stat::new("Region", |context: Context| async move {
        let filters = context.page_filters().await?;
        Ok(filters
            .get("region")
            .and_then(Value::as_str)
            .unwrap_or("all")
            .to_owned())
    })
}

fn filtered_sales() -> Page {
    Page::new("sales")
        .filters_form((
            Select::new("region")
                .options([("north", "North"), ("south", "South")])
                .default("north")
                .required(true),
            TextInput::new("minimum").integer().min_value(0),
        ))
        .content([region_stat()])
}

fn app(page: Page) -> laravel::Application {
    common::configure([Panel::new("admin").pages([page])])
        .with_auth(|auth, _| {
            auth.session::<Users<Viewer>>();
        })
        .create()
}

fn refresh(component: &str, field: &str, state: Value) -> Value {
    let mut body = json!({ "component": component, "method": "filament:refresh" });
    body[field] = state;
    body
}

fn apply(filters: Value) -> Value {
    let mut body = json!({ "component": "filament:pageFilters", "method": "apply" });
    body["arguments"]["filters"] = filters;
    body
}

async fn page(app: &laravel::Application) -> Value {
    app.get(SALES)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]
        .take()
}

#[laravel::test]
async fn shows_the_default_filters_marks_the_stats_that_read_them_and_refreshes_them_with_the_applied_values()
 {
    let app = app(filtered_sales());

    let page = page(&app).await;
    let filters = &page["filters"];
    assert_eq!(
        filters["applied"],
        json!({ "region": "north", "minimum": null })
    );
    assert_eq!(filters["columns"], json!({ "md": 2, "xl": 3, "2xl": 4 }));
    for absent in ["layout", "deferred", "triggerAction"] {
        assert!(filters.get(absent).is_none(), "{absent}");
    }
    let stat = &page["schema"][0];
    assert_eq!(stat["key"], "region::stat");
    assert_eq!(stat["pageState"], json!(["pageFilters"]));
    assert_eq!(stat["props"]["value"], "north");

    app.post(SALES)
        .json(refresh(
            "region::stat",
            "pageFilters",
            json!({ "region": "south", "minimum": "5" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.props.value", "south");
    app.post(SALES)
        .json(refresh(
            "region::stat",
            "pageFilters",
            json!({ "region": "west" }),
        ))
        .await
        .assert_status(422);
    app.post(SALES)
        .json(refresh(
            "region::stat",
            "pageFilters",
            json!({ "minimum": "-1" }),
        ))
        .await
        .assert_status(422)
        .assert_invalid(&["filters.minimum"]);
    // Valid defaults mean an empty input was cleared, not left unapplied.
    app.post(SALES)
        .json(refresh("region::stat", "pageFilters", json!({})))
        .await
        .assert_status(422)
        .assert_invalid(&["filters.region"]);
}

#[laravel::test]
async fn remembers_applied_filters_per_user_until_they_reset_them() {
    let app = app(filtered_sales());
    let first = viewer(1);
    let session = app.get(SALES).acting_as(&first).await;
    session.assert_ok();
    let post = |body: Value, user: &Viewer| {
        app.post(SALES)
            .acting_as(user)
            .with_cookies_from(&session)
            .json(body)
    };
    let value = async |user: &Viewer| {
        app.get(SALES)
            .acting_as(user)
            .with_cookies_from(&session)
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json()["props"]["page"]["schema"][0]["props"]["value"]
            .take()
    };

    post(apply(json!({ "region": "west" })), &first)
        .await
        .assert_status(422);
    post(apply(json!({ "minimum": "many" })), &first)
        .await
        .assert_status(422)
        .assert_invalid(&["filters.minimum"]);
    assert_eq!(value(&first).await, "north");

    post(apply(json!({ "region": "south", "minimum": "3" })), &first)
        .await
        .assert_ok()
        .assert_exact_json(
            json!({ "result": { "filters": { "region": "south", "minimum": "3" } } }),
        );
    assert_eq!(value(&first).await, "south");
    assert_eq!(value(&viewer(2)).await, "north");

    post(
        json!({ "component": "filament:pageFilters", "method": "reset" }),
        &first,
    )
    .await
    .assert_ok()
    .assert_exact_json(json!({ "result": { "filters": { "region": "north", "minimum": null } } }));
    assert_eq!(value(&first).await, "north");
}

#[laravel::test]
async fn keeps_filters_for_one_visit_only_when_the_page_does_not_persist_them() {
    let app = app(filtered_sales()
        .persist_filters_in_session(false)
        .filters_layout(FiltersLayout::Modal)
        .defer_filters(true));

    let session = app
        .post(SALES)
        .json(apply(json!({ "region": "south" })))
        .await;
    session.assert_ok();
    let filters = app
        .get(SALES)
        .with_cookies_from(&session)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["filters"]
        .take();

    assert_eq!(filters["applied"]["region"], "north");
    assert_eq!(filters["layout"], "modal");
    assert_eq!(filters["columns"], json!({ "lg": 1 }));
    assert_eq!(filters["deferred"], true);
    let trigger = &filters["triggerAction"];
    assert_eq!(trigger["props"]["label"], "Filter");
    assert_eq!(
        trigger["props"]["icon"],
        "panels::pages.dashboard.actions.filter"
    );
    assert_eq!(trigger["modal"]["props"]["slideOver"], true);
    assert_eq!(trigger["modal"]["props"]["width"], "md");
    assert_eq!(trigger["modal"]["props"]["cancelActionLabel"], "Cancel");
}

#[laravel::test]
async fn sends_the_filters_form_columns_as_breakpoints_and_rejects_other_filter_methods() {
    let dropdown = app(filtered_sales().filters_layout(FiltersLayout::Dropdown));
    assert_eq!(
        page(&dropdown).await["filters"]["columns"],
        json!({ "lg": 1 })
    );
    let app = app(filtered_sales()
        .filters_layout(FiltersLayout::Modal)
        .filters_form_columns(2));

    assert_eq!(page(&app).await["filters"]["columns"], json!({ "lg": 2 }));
    app.post(SALES)
        .json(json!({ "component": "filament:pageFilters", "method": "remove" }))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn removes_inherited_page_filter_columns_and_trigger_customization_without_changing_the_original()
 {
    let inherited = filtered_sales()
        .filters_layout(FiltersLayout::Modal)
        .filters_form_columns(4)
        .filters_trigger_action(|action| action.label("Date range"));
    let original = app(inherited.clone());
    let original_filters = page(&original).await["filters"].take();
    assert_eq!(original_filters["columns"], json!({ "lg": 4 }));
    assert_eq!(
        original_filters["triggerAction"]["props"]["label"],
        "Date range"
    );

    let removed = app(inherited
        .without_filters_form_columns()
        .without_filters_trigger_action());
    let removed_filters = page(&removed).await["filters"].take();
    assert_eq!(removed_filters["columns"], json!({ "lg": 1 }));
    assert_eq!(removed_filters["triggerAction"]["props"]["label"], "Filter");
    assert_eq!(
        removed_filters["triggerAction"]["modal"]["props"]["cancelActionLabel"],
        "Cancel"
    );
    assert_eq!(
        page(&original).await["filters"]["columns"],
        json!({ "lg": 4 })
    );
}

#[laravel::test]
async fn removes_inherited_chart_filter_settings_independently_without_changing_the_original() {
    let inherited = Chart::new("bar")
        .heading("Orders")
        .filters([("week", "Last week")])
        .filter("week")
        .filters_form([TextInput::new("limit").integer().default("3")])
        .filters_trigger_action(|action| action.label("Date range"))
        .data(json!({ "datasets": [{ "data": [1] }] }));
    let app = app(Page::new("sales").content([
        inherited.clone().key("original"),
        inherited.clone().key("without-choice").without_filters(),
        inherited.clone().key("without-form").without_filters_form(),
        inherited
            .clone()
            .key("without-trigger")
            .without_filters_trigger_action(),
        inherited
            .clone()
            .key("without-both")
            .without_filters()
            .without_filters_form()
            .without_filters_trigger_action(),
        inherited.key("without-default").without_filter(),
    ]));

    let schema = page(&app).await["schema"].take();
    assert_eq!(schema[0]["props"]["filter"]["value"], "week");
    assert_eq!(
        schema[0]["props"]["filter"]["options"],
        json!([{ "value": "week", "label": "Last week" }])
    );
    assert_eq!(schema[0]["props"]["filtersForm"]["applied"]["limit"], 3);
    assert_eq!(
        schema[0]["props"]["filtersForm"]["triggerAction"]["props"]["label"],
        "Date range"
    );
    assert!(schema[1]["props"].get("filter").is_none());
    assert_eq!(schema[1]["props"]["filtersForm"]["applied"]["limit"], 3);
    assert_eq!(schema[2]["props"]["filter"]["value"], "week");
    assert!(schema[2]["props"].get("filtersForm").is_none());
    assert_eq!(
        schema[3]["props"]["filtersForm"]["triggerAction"]["props"]["label"],
        "Filter"
    );
    assert!(schema[4]["props"].get("filter").is_none());
    assert!(schema[4]["props"].get("filtersForm").is_none());
    assert_eq!(
        schema[5]["props"]["filter"],
        json!({ "options": [{ "value": "week", "label": "Last week" }], "value": null })
    );
    assert_eq!(schema[5]["props"]["filtersForm"]["applied"]["limit"], 3);
    assert_eq!(
        schema[5]["props"]["filtersForm"]["triggerAction"]["props"]["label"],
        "Date range"
    );
}

#[laravel::test]
async fn rejects_a_component_that_reads_page_filters_without_a_key() {
    let app = app(
        filtered_sales().content([Text::new(|context: Context| async move {
            let filters = context.page_filters().await?;
            Ok(filters
                .get("region")
                .and_then(Value::as_str)
                .unwrap_or_default()
                .to_owned())
        })]),
    );

    app.get(SALES)
        .header("X-Inertia", "true")
        .await
        .assert_server_error()
        .assert_see("needs a key()");
}

#[laravel::test]
async fn refreshes_a_keyed_parent_for_page_filters_its_children_read() {
    let app = app(
        filtered_sales().content([Section::new("Summary").key("summary").schema([Text::new(
            |context: Context| async move {
                let filters = context.page_filters().await?;
                Ok(format!(
                    "Region: {}",
                    filters
                        .get("region")
                        .and_then(Value::as_str)
                        .unwrap_or_default()
                ))
            },
        )])]),
    );

    assert_eq!(
        page(&app).await["schema"][0]["pageState"],
        json!(["pageFilters"])
    );
    app.post(SALES)
        .json(refresh(
            "summary",
            "pageFilters",
            json!({ "region": "south" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.props.content", "Region: south");
}

#[laravel::test]
async fn gives_chart_callbacks_a_validated_choice_and_filters_form_and_refreshes_the_plot_with_them()
 {
    let app = app(Page::new("sales").content([Chart::new("bar")
        .heading("Orders")
        .filters([("week", "Last week"), ("month", "Last month")])
        .filter("week")
        .filters_form([TextInput::new("limit")
            .integer()
            .required(true)
            .default("3")])
        .defer_filters(|_: Context| async { Ok(true) })
        .data(|context: Context| async move {
            let label = format!(
                "{}:{}",
                context.chart_filter().unwrap_or_default(),
                context.chart_filters()["limit"]
            );
            Ok(json!({ "datasets": [{ "label": label, "data": [1] }] }))
        })]));

    let chart = page(&app).await["schema"][0].take();
    assert_eq!(chart["key"], "orders::chart");
    assert_eq!(chart["props"]["filter"]["value"], "week");
    let options: Vec<&Value> = chart["props"]["filter"]["options"]
        .as_array()
        .expect("options")
        .iter()
        .map(|option| &option["value"])
        .collect();
    assert_eq!(options, [&json!("week"), &json!("month")]);
    assert_eq!(
        chart["props"]["filtersForm"]["applied"],
        json!({ "limit": 3 })
    );
    assert_eq!(chart["props"]["filtersForm"]["deferred"], true);
    assert_eq!(
        chart["props"]["filtersForm"]["triggerAction"]["props"]["icon"],
        "widgets::chart-widget.filter"
    );
    let plot = &chart["schema"][0];
    assert_eq!(plot["key"], "orders::chart.plot");
    assert_eq!(plot["pageState"], json!(["chartFilters.orders::chart"]));
    assert_eq!(plot["props"]["data"]["datasets"][0]["label"], "week:3");

    let filters = |state: Value| json!({ "orders::chart": state });
    app.post(SALES)
        .json(refresh(
            "orders::chart.plot",
            "chartFilters",
            filters(json!({ "filter": "month", "filters": { "limit": "7" } })),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.props.data.datasets.0.label", "month:7");
    app.post(SALES)
        .json(refresh(
            "orders::chart.plot",
            "chartFilters",
            filters(json!({ "filter": "year" })),
        ))
        .await
        .assert_status(422)
        .assert_invalid(&["filter"]);
    let apply = |arguments: Value| {
        app.post(SALES).json(common::call(
            "orders::chart",
            "applyFilters",
            arguments,
            json!({}),
        ))
    };
    apply(json!({ "filters": { "limit": "x" } }))
        .await
        .assert_status(422)
        .assert_invalid(&["filters.limit"]);
    apply(json!({ "filters": [] }))
        .await
        .assert_status(422)
        .assert_invalid(&["filters.limit"]);
    app.post(SALES)
        .json(refresh(
            "orders::chart.plot",
            "chartFilters",
            filters(json!({ "filters": [] })),
        ))
        .await
        .assert_status(422)
        .assert_invalid(&["filters.limit"]);
    apply(json!({ "reset": true }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": { "filters": { "limit": 3 } } }));
}

#[laravel::test]
async fn shows_defaults_that_fail_validation_without_applying_them_so_later_reads_still_work() {
    let app = app(Page::new("sales")
        .filters_form([Select::new("region")
            .options([("north", "North")])
            .required(true)])
        .content((
            region_stat(),
            Chart::new("bar")
                .heading("Orders")
                .filters([("week", "Last week"), ("month", "Last month")])
                .filters_form([TextInput::new("limit").integer().required(true)])
                .data(|context: Context| async move {
                    let limit = context
                        .chart_filters()
                        .get("limit")
                        .map_or_else(|| "none".to_owned(), ToString::to_string);
                    let label = format!("{}:{limit}", context.chart_filter().unwrap_or_default());
                    Ok(json!({ "datasets": [{ "label": label, "data": [1] }] }))
                }),
        )));

    let page = page(&app).await;
    assert_eq!(page["filters"]["applied"], json!({}));
    assert_eq!(page["filters"]["drafts"], json!({ "region": null }));
    assert_eq!(page["schema"][0]["props"]["value"], "all");
    assert_eq!(
        page["schema"][1]["props"]["filtersForm"]["applied"],
        json!({})
    );

    app.post(SALES)
        .json(refresh("region::stat", "pageFilters", json!({})))
        .await
        .assert_ok()
        .assert_json_path("result.props.value", "all");
    app.post(SALES)
        .json(json!({ "component": "filament:pageFilters", "method": "reset" }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": { "filters": {}, "drafts": { "region": null } } }));
    app.post(SALES)
        .json(common::call(
            "orders::chart",
            "applyFilters",
            json!({ "filter": "month", "filters": [] }),
            json!({}),
        ))
        .await
        .assert_ok();
    app.post(SALES)
        .json(refresh(
            "orders::chart.plot",
            "chartFilters",
            json!({ "orders::chart": { "filter": "month", "filters": [] } }),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.props.data.datasets.0.label", "month:none");
}

#[laravel::test]
async fn forgets_stored_filters_that_no_longer_pass_validation() {
    let regions = Arc::new(Mutex::new(vec![("north", "North"), ("south", "South")]));
    let options = Arc::clone(&regions);
    let app = app(filtered_sales().filters_form([Select::new("region")
        .options(move |_: Context| {
            let options: Vec<SelectOption> = options
                .lock()
                .unwrap()
                .iter()
                .map(|&(value, label)| SelectOption::new(value, label))
                .collect();
            async move { Ok(options) }
        })
        .default("north")]));

    let session = app
        .post(SALES)
        .json(apply(json!({ "region": "south" })))
        .await;
    session.assert_ok();
    let applied = async || {
        app.get(SALES)
            .with_cookies_from(&session)
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json()["props"]["page"]["filters"]["applied"]
            .take()
    };

    regions.lock().unwrap().truncate(1);
    assert_eq!(applied().await, json!({ "region": "north" }));
    regions.lock().unwrap().push(("south", "South"));
    assert_eq!(applied().await, json!({ "region": "north" }));
}

#[laravel::test]
async fn shows_hides_and_builds_components_from_page_filters() {
    let app = app(filtered_sales().content((
        Stat::new("South only", 1)
            .key("south")
            .visible(|context: Context| async move {
                Ok(region(&context).await?.as_deref() == Some("south"))
            }),
        Section::new("Regions")
            .key("regions")
            .schema(|context: Context| async move {
                let region = region(&context).await?.unwrap_or_else(|| "all".to_owned());
                Ok(vec![Text::new(format!("Showing {region}"))])
            }),
    )));

    let schema = page(&app).await["schema"].take();
    assert_eq!(schema[0]["key"], "south");
    assert_eq!(schema[0]["hidden"], true);
    assert_eq!(schema[0]["pageState"], json!(["pageFilters"]));
    assert_eq!(schema[1]["pageState"], json!(["pageFilters"]));

    app.post(SALES)
        .json(refresh(
            "south",
            "pageFilters",
            json!({ "region": "south" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.props.value", "1");
    // A component the filters hide again stays in place, following them.
    app.post(SALES)
        .json(refresh(
            "south",
            "pageFilters",
            json!({ "region": "north" }),
        ))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": {
            "type": "stat",
            "key": "south",
            "hidden": true,
            "props": {},
            "pageState": ["pageFilters"],
        } }));
    app.post(SALES)
        .json(refresh(
            "regions",
            "pageFilters",
            json!({ "region": "south" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.props.content", "Showing south");
}

#[laravel::test]
async fn keeps_a_hidden_component_following_page_filters_when_its_visibility_was_already_resolved()
{
    // A field makes the page withhold hidden state, which resolves visibility up front.
    let app = app(filtered_sales().content((
        TextInput::new("note"),
        Stat::new("South only", 1)
            .key("south")
            .visible(|context: Context| async move {
                Ok(region(&context).await?.as_deref() == Some("south"))
            }),
    )));

    let schema = page(&app).await["schema"].take();
    assert_eq!(schema[1]["hidden"], true);
    assert_eq!(schema[1]["pageState"], json!(["pageFilters"]));
    app.post(SALES)
        .json(refresh(
            "south",
            "pageFilters",
            json!({ "region": "north" }),
        ))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": {
            "type": "stat",
            "key": "south",
            "hidden": true,
            "props": {},
            "pageState": ["pageFilters"],
        } }));
}

#[laravel::test]
async fn keeps_child_first_refreshes_following_cached_ancestor_visibility_without_fields() {
    let app = app(filtered_sales().content([Section::new("Summary")
        .key("summary")
        .visible(|context: Context| async move {
            Ok(region(&context).await?.as_deref() == Some("south"))
        })
        .schema([Stat::new("Orders", 1)
            .key("orders")
            .poll(Duration::from_secs(10))])]));

    app.post(SALES)
        .json(json!({
            "component": "summary.orders",
            "method": "filament:refresh",
            "arguments": { "components": ["summary.orders", "summary"] },
            "pageFilters": { "region": "north" },
        }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": [
            { "component": "summary.orders", "status": 200, "result": {
                "type": "stat", "key": "summary.orders", "hidden": true,
                "props": {}, "pageState": ["pageFilters"],
            } },
            { "component": "summary", "status": 200, "result": {
                "type": "section", "key": "summary", "hidden": true,
                "props": {}, "pageState": ["pageFilters"],
            } },
        ] }));
}

#[laravel::test]
async fn does_not_refresh_an_independently_hidden_child_for_ancestor_schema_reads() {
    let app = app(
        filtered_sales().content([Section::new("Summary").key("summary").schema(
            |context: Context| async move {
                let _ = region(&context).await?;
                Ok(vec![Stat::new("Orders", 1).key("orders").hidden(true)])
            },
        )]),
    );

    app.post(SALES)
        .json(refresh(
            "summary.orders",
            "pageFilters",
            json!({ "region": "north" }),
        ))
        .await
        .assert_status(404);
}

#[laravel::test]
async fn does_not_refresh_an_independently_hidden_child_for_ancestor_disabled_reads() {
    let app = app(filtered_sales().content([Section::new("Summary")
        .key("summary")
        .disabled(|context: Context| async move {
            Ok(region(&context).await?.as_deref() == Some("north"))
        })
        .schema([Stat::new("Orders", 1).key("orders").hidden(true)])]));

    app.post(SALES)
        .json(refresh(
            "summary.orders",
            "pageFilters",
            json!({ "region": "north" }),
        ))
        .await
        .assert_status(404);
}

#[laravel::test]
async fn refreshes_own_disabled_dependencies_without_treating_them_as_visibility_dependencies() {
    for hidden in [false, true] {
        let app = app(filtered_sales().content([Stat::new("Orders", 1)
            .key("orders")
            .hidden(hidden)
            .disabled(|context: Context| async move {
                Ok(region(&context).await?.as_deref() == Some("north"))
            })]));
        let response = app
            .post(SALES)
            .json(refresh(
                "orders",
                "pageFilters",
                json!({ "region": "north" }),
            ))
            .await;
        if hidden {
            response.assert_status(404);
        } else {
            response
                .assert_ok()
                .assert_json_path("result.pageState", json!(["pageFilters"]));
        }
    }
}

#[laravel::test]
async fn leaves_ancestor_visibility_and_schema_reads_on_the_ancestor_when_rendering_children() {
    let app = app(filtered_sales().content([Section::new("Summary")
        .key("summary")
        .visible(|context: Context| async move {
            Ok(region(&context).await?.as_deref() == Some("north"))
        })
        .schema(|context: Context| async move {
            let _ = region(&context).await?;
            Ok(vec![
                Stat::new("Orders", 1)
                    .key("orders")
                    .poll(Duration::from_secs(10)),
            ])
        })]));

    let section = page(&app).await["schema"][0].take();
    assert_eq!(section["pageState"], json!(["pageFilters"]));
    assert!(section["schema"][0].get("pageState").is_none());
    let refreshed = app
        .post(SALES)
        .json(refresh(
            "summary.orders",
            "pageFilters",
            json!({ "region": "north" }),
        ))
        .await
        .assert_ok()
        .json()["result"]
        .take();
    assert_eq!(refreshed["key"], "summary.orders");
    assert_eq!(refreshed["props"]["value"], "1");
    assert_eq!(refreshed["pollingInterval"], 10000);
    assert!(refreshed.get("pageState").is_none());
}

#[laravel::test]
async fn accepts_an_empty_chart_choice_as_no_choice_but_rejects_unknown_choices() {
    let app = app(Page::new("sales").content([Chart::new("bar")
        .heading("Orders")
        .filters([("week", "Last week")])
        .filter("week")
        .data(|context: Context| async move {
            Ok(json!({ "datasets": [{ "label": context.chart_filter(), "data": [1] }] }))
        })]));

    for choice in [json!(""), Value::Null] {
        app.post(SALES)
            .json(refresh(
                "orders::chart.plot",
                "chartFilters",
                json!({ "orders::chart": { "filter": choice } }),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.props.data.datasets.0.label", Value::Null);
        app.post(SALES)
            .json(common::call(
                "orders::chart",
                "applyFilters",
                json!({ "filter": choice }),
                json!({}),
            ))
            .await
            .assert_ok();
    }
    app.post(SALES)
        .json(common::call(
            "orders::chart",
            "applyFilters",
            json!({ "filter": "unknown" }),
            json!({}),
        ))
        .await
        .assert_status(422)
        .assert_invalid(&["filter"]);
}

#[laravel::test]
async fn lets_a_component_read_page_filters_on_a_page_without_a_filters_form() {
    let app = app(
        Page::new("sales").content([Text::new(|context: Context| async move {
            Ok(format!("Filters: {}", context.page_filters().await?.len()))
        })]),
    );

    let text = page(&app).await["schema"][0].take();
    assert_eq!(text["props"]["content"], "Filters: 0");
    assert!(text.get("pageState").is_none());
}
