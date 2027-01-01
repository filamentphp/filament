//! Deferred rendering and lazy target validation.

use crate::common;

use std::collections::BTreeMap;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use filament::actions::Action;
use filament::expression::state;
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::{Entry, RepeatableEntry, TextEntry};
use filament::schemas::{Component, CustomComponent, Modal, Section, Text};
use filament::support::state::LazyLoadedStateGroup;
use filament::{Attribute, Attributes, Context, HtmlString, Page, Panel, Schema};
use laravel::Enum;
use laravel::auth::Access;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

use crate::common::{PAGE, Submission as _, Submitted};

#[laravel::test]
async fn lazy_reads_recheck_visibility_and_conditions_before_resolving_only_the_target() {
    let reads = Arc::new(AtomicUsize::new(0));
    let counter = reads.clone();
    let reports = Section::new("Reports")
        .hidden(
            |context: Context| async move { Ok(context.request().header("x-hidden").is_some()) },
        )
        .schema([Section::new("Sales")
            .key("sales")
            .after_header([Text::new("Annual")])
            .schema(
                Schema::new([Text::new(move |_: Context| {
                    let total = counter.fetch_add(1, Ordering::Relaxed);
                    async move { Ok(total.to_string()) }
                })])
                .lazy_loaded(|context: Context| async move {
                    Ok(context.request().header("x-eager").is_none())
                })
                .loading_placeholder(|_: Context| async {
                    Ok(Some(HtmlString::new("<div>Report</div>")))
                }),
            )]);
    let other = CustomComponent::new("other", |_: Context| async {
        Err::<Value, _>(laravel::Error::msg("unrelated display work"))
    })
    .key("other")
    .lazy_loaded(true)
    .lazy_loading_placeholder(|_: Context| async {
        Ok(Some(HtmlString::new("<span>Other</span>")))
    });
    let total = Text::new("Total")
        .key("total")
        .lazy_loaded(true)
        .lazy_loading_placeholder(HtmlString::new("<div>Total</div>"))
        .without_lazy_loading_placeholder();
    let app = common::app([
        Panel::new("admin").pages([Page::new("settings").content((reports, other, total))])
    ]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let schema = &page["props"]["page"]["schema"];
    let sales = &schema[0]["schema"][0];
    assert_eq!(
        sales["lazyLoaded"],
        json!({"target":"schema","placeholder":"<div>Report</div>"})
    );
    assert_eq!(sales["schema"].as_array().unwrap().len(), 1);
    assert_eq!(sales["schema"][0]["type"], "slot");
    assert_eq!(
        schema[1]["lazyLoaded"],
        json!({"target":"component","placeholder":"<span>Other</span>"})
    );
    assert_eq!(schema[2]["lazyLoaded"], json!({"target":"component"}));
    assert_eq!(reads.load(Ordering::Relaxed), 0);

    let read = || {
        app.post(PAGE)
            .json(json!({"component":"sales", "form":"", "method":"filament:load"}))
    };
    let response = read().await.assert_ok().json();
    assert_eq!(response["result"]["schema"][1]["props"]["content"], "0");
    read().header("x-hidden", "1").await.assert_status(404);
    read().header("x-eager", "1").await.assert_status(404);
    assert_eq!(reads.load(Ordering::Relaxed), 1);
}

#[laravel::test]
async fn deferred_fields_submit_without_loading_and_only_advertise_browser_visible_paths() {
    let submitted = Submitted::default();
    let details = Schema::new([
        TextInput::new("name").default("Draft").required(true),
        TextInput::new("private").hidden(true),
    ])
    .lazy_loaded(true)
    .loading_placeholder(HtmlString::new("<div>Details</div>"))
    .without_loading_placeholder();
    let app = common::form_app(
        submitted.form().schema([Section::new("Details")
            .key("details")
            .state_path("customer")
            .schema(details)]),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let section = &page["props"]["page"]["schema"][0]["schema"][0];
    assert_eq!(
        section["lazyLoaded"],
        json!({"target":"schema","fields":["customer.name"]})
    );
    assert!(section.get("schema").is_none());
    app.post(PAGE)
        .json(common::submit(json!({"customer.name":"Edited"})))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({"customer":{"name":"Edited"}})));
}

#[laravel::test]
async fn full_live_updates_keep_the_edited_branch_visible_without_loading_its_sibling() {
    let details = Section::new("Details")
        .key("details")
        .state_path("customer")
        .schema(Schema::new([TextInput::new("name").live(true)]).lazy_loaded(true));
    let notes = Section::new("Notes")
        .key("notes")
        .schema(Schema::new([TextInput::new("notes")]).lazy_loaded(true));
    let app = common::form_app(Form::new("settings").schema([details, notes]));
    let response = app
        .post(PAGE)
        .json(common::update(
            "customer.name",
            &json!({"customer.name":"Edited"}),
        ))
        .await
        .assert_ok()
        .json();
    let schema = &response["schema"];
    assert!(schema[0].get("lazyLoaded").is_none());
    assert_eq!(schema[0]["schema"][0]["props"]["name"], "customer.name");
    assert_eq!(schema[1]["lazyLoaded"]["target"], "schema");
}

#[laravel::test]
async fn a_live_header_update_keeps_the_body_deferred() {
    let reports = Section::new("Reports")
        .key("reports")
        .after_header([TextInput::new("filter").live(true)])
        .schema(
            Schema::new([Text::new(|_: Context| async {
                Err::<String, _>(laravel::Error::msg("unexpected body render"))
            })])
            .lazy_loaded(true),
        );
    let app = common::form_app(Form::new("settings").schema([reports]));
    let response = app.post(PAGE).json(json!({
        "component":"settings", "method":"afterStateUpdated", "state":{"afterHeader.filter":"Year"},
        "updated":["afterHeader.filter"], "old":{"afterHeader.filter":"Month"},
        "loadedSchemas":["settings.reports"]
    })).await.assert_ok().json();
    assert_eq!(
        response["schema"][0]["lazyLoaded"],
        json!({"target":"schema"})
    );
}

#[laravel::test]
async fn lazy_components_and_bodies_exclude_item_templates_until_reset() {
    let item = Section::new("Report").key("report").lazy_loaded(true);
    let body = Schema::new([TextInput::new("name")]).lazy_loaded(true);
    let app = common::form_app(Form::new("settings").schema([
        Repeater::new("reports").schema([item.clone()]),
        Repeater::new("details").schema([Section::new("Details").key("details").schema(body)]),
        Repeater::new("totals").schema([item.lazy_loaded(false)]),
    ]));
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.localItems.fields.reports.mode",
            "server",
        )
        .equals(
            "page.schema.0.props.localItems.fields.details.mode",
            "server",
        )
        .equals(
            "page.schema.0.props.localItems.fields.totals.mode",
            "create",
        );
}

#[laravel::test]
async fn loaded_schema_keys_are_bounded_on_page_and_surface_requests() {
    let report = Text::new("Total").key("report").lazy_loaded(true);
    let action = Action::new("open").modal(Modal::new().schema([report.clone()]));
    let app =
        common::app([Panel::new("admin").pages([Page::new("settings").content((report, action))])]);
    for (keys, status) in [
        (Value::Null, 200),
        (json!([]), 200),
        (json!(vec!["report"; 500]), 200),
        (json!(["é".repeat(512)]), 200),
        (json!("report"), 422),
        (json!({"0":"report"}), 422),
        (json!(["report", null]), 422),
        (json!([1]), 422),
        (json!(vec!["report"; 501]), 422),
        (json!(["report", format!("{}x", "é".repeat(512))]), 422),
    ] {
        let request = json!({
            "component":"report", "method":"filament:load", "arguments":{}, "state":{}, "loadedSchemas":keys
        });
        app.post(PAGE)
            .json(request.clone())
            .await
            .assert_status(status);
        app.post(PAGE)
            .json(common::call(
                "open",
                "readSurface",
                json!({
                    "surface":"modal", "key":"modal", "request":request
                }),
                json!({}),
            ))
            .await
            .assert_status(status);
    }
}

#[laravel::test]
async fn modal_reads_load_custom_components_in_the_mounted_form() {
    let card = CustomComponent::new("summary", |context: Context| async move {
        Ok(json!({"customer": context.get_string("name")}))
    })
    .key("summary")
    .lazy_loaded(|_: Context| async { Ok(true) });
    let action = Action::new("open")
        .modal(Modal::new().schema([Form::new("editor").schema((TextInput::new("name"), card))]));
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([action])])]);
    let response = app
        .post(PAGE)
        .json(json!({
            "component":"open", "method":"readSurface", "arguments":{
                "surface":"modal", "key":"modal", "request":{
                    "component":"editor.summary", "form":"editor", "method":"filament:load",
                    "arguments":{}, "state":{"name":"Draft"}
                }
            }
        }))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["result"]["result"]["props"]["customer"], "Draft");
}

#[laravel::test]
async fn preparing_modal_fill_reveals_only_the_branches_around_the_form_and_bound_field() {
    let details = Section::new("Details")
        .key("details")
        .schema(Schema::new([TextInput::new("name")]).lazy_loaded(true));
    let notes = Section::new("Notes")
        .key("notes")
        .schema(Schema::new([TextInput::new("notes")]).lazy_loaded(true));
    let editor = Form::new("editor").schema([details, notes]);
    let wrapper = Section::new("Customer")
        .key("customer")
        .schema(Schema::new([editor]).lazy_loaded(true));
    let modal = Modal::new()
        .schema([wrapper])
        .fill("customer.editor", [("name", state("title"))]);
    let app = common::form_app(
        Form::new("settings").schema((TextInput::new("title"), Action::new("open").modal(modal))),
    );
    let response = app
        .post(PAGE)
        .json(common::call(
            "settings.open",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({"title":"Draft"}),
        ))
        .await
        .assert_ok()
        .json();
    let content = &response["result"];
    assert_eq!(
        content["fill"]["customer.editor"]["name"],
        json!({"state":"title"})
    );
    let form = &content["schema"][0]["schema"][0];
    assert_eq!(form["key"], "customer.editor");
    assert_eq!(form["schema"][0]["schema"][0]["props"]["name"], "name");
    assert_eq!(form["schema"][1]["lazyLoaded"]["target"], "schema");
}

#[laravel::test]
async fn lazy_roots_are_rejected_before_their_conditions_run() {
    let schema = Schema::new([Text::new("Report")])
        .lazy_loaded(|_: Context| async { panic!("unexpected lazy condition") });
    for content in [
        schema.clone(),
        Schema::new([Form::new("editor").schema(schema.clone())]),
        Schema::new([RepeatableEntry::new("reports").schema(schema)]),
    ] {
        let app =
            common::app([Panel::new("admin").pages([Page::new("settings").content(content)])]);
        let error = app.boot().await.expect_err("invalid lazy root");
        assert!(error.to_string().contains("keyed owner"), "{error}");
    }
}

#[laravel::test]
async fn lazy_loading_rejects_unaddressable_and_writable_targets_at_startup() {
    let schema = Schema::new([TextInput::new("name")]).lazy_loaded(true);
    let invalid: [Component; 7] = [
        Text::new("No key").lazy_loaded(true).into(),
        Text::new("Expression")
            .key("item")
            .lazy_loaded(state("name").is("test"))
            .into(),
        Section::new("").schema(schema.clone()).into(),
        Section::new("Editor")
            .key("editor")
            .schema([TextInput::new("name")])
            .lazy_loaded(true)
            .into(),
        Form::new("direct")
            .submit_directly(true)
            .schema([Section::new("Editor").key("editor").schema(schema)])
            .into(),
        RepeatableEntry::new("rows")
            .schema([Text::new("Item").key("item").lazy_loaded(true)])
            .into(),
        CustomComponent::new("editor", ())
            .key("editor")
            .write_method("save", |_, _: Value| async { Ok(()) })
            .lazy_loaded(true)
            .into(),
    ];
    for component in invalid {
        let app =
            common::app([Panel::new("admin").pages([Page::new("settings").content([component])])]);
        let error = app.boot().await.expect_err("invalid lazy target");
        assert!(error.to_string().contains("lazy"), "{error}");
    }
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum InvoiceAttribute {
    Total,
    Lines,
}

struct Invoice {
    total: i64,
    lines: Vec<Value>,
}

impl Attributes for InvoiceAttribute {
    fn attribute(self) -> Attribute {
        let (attribute, header) = match self {
            Self::Total => (
                Attribute::field("total", |invoice: &Invoice| &invoice.total),
                "x-guest",
            ),
            Self::Lines => (
                Attribute::field("lines", |invoice: &Invoice| &invoice.lines),
                "x-hide-lines",
            ),
        };
        attribute.authorize_view(move |context: Context| async move {
            Ok(if context.request().header(header).is_some() {
                Access::deny("You may not view this attribute.")
            } else {
                Access::allow()
            })
        })
    }
}

fn group_keys(page: &Value) -> (Vec<Value>, Value) {
    let rows = page["props"]["page"]["schema"][0]["schema"]
        .as_array()
        .expect("rows");
    let entries: Vec<&Value> = rows.iter().map(|row| &row["schema"][0]).collect();
    (
        entries.iter().map(|entry| entry["key"].clone()).collect(),
        entries[0]["lazyLoaded"]["group"].clone(),
    )
}

#[laravel::test]
async fn a_group_loads_entries_across_rows_once_and_rejects_hidden_or_replaced_rows_before_reading()
{
    let projects = Arc::new(Mutex::new(
        json!([{"id": 17, "score": 82}, {"id": 6, "score": 0}]),
    ));
    let visible = Arc::new(AtomicBool::new(true));
    let reads = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&reads);
    let scores = LazyLoadedStateGroup::new(|_: Context| async { Ok("scores".to_owned()) }).state(
        move |_: Context, records: BTreeMap<String, Context>| {
            counter.fetch_add(1, Ordering::Relaxed);
            async move {
                let mut values = Map::new();
                for (key, record) in records {
                    let project = record.subject::<Value>()?.expect("project");
                    values.insert(key, project["score"].clone());
                }
                Ok(values)
            }
        },
    );
    let (source, shown) = (Arc::clone(&projects), Arc::clone(&visible));
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        RepeatableEntry::new("projects")
            .visible(move |_: Context| {
                let shown = shown.load(Ordering::Relaxed);
                async move { Ok(shown) }
            })
            .state(move |_: Context| {
                let projects = source.lock().expect("projects").clone();
                async move { Ok(projects) }
            })
            .schema([TextEntry::new("score")
                .state(|_| async { Err(laravel::Error::msg("individual read")) })
                .lazy_loaded_state_group(scores)
                .lazy_loaded_state_key(|context: Context| async move {
                    Ok(context.subject::<Value>()?.expect("project")["id"].to_string())
                })
                .format_state_using(|_, state: Value| async move { Ok(format!("{state}%")) })]),
    ])])]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let (keys, group) = group_keys(&page);
    let entry = &page["props"]["page"]["schema"][0]["schema"][0]["schema"][0];
    assert_eq!(
        entry["lazyLoaded"]["entry"],
        json!({"label": "Score", "hiddenLabel": false, "inlineLabel": false})
    );
    assert_eq!(group.as_str().map(str::len), Some(64));
    let request = json!({
        "component": keys[0], "form": "", "method": "filament:load",
        "arguments": {"components": keys, "group": group},
    });

    projects
        .lock()
        .expect("projects")
        .as_array_mut()
        .expect("project list")
        .push(json!({"id": 12, "score": 56}));
    let response = app
        .post(PAGE)
        .json(request.clone())
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["result"].as_array().expect("loaded scores").len(),
        2
    );
    assert_eq!(response["result"][0]["key"], keys[0]);
    assert_eq!(response["result"][0]["props"]["items"][0]["text"], "82%");
    assert_eq!(response["result"][1]["props"]["items"][0]["text"], "0%");
    visible.store(false, Ordering::Relaxed);
    app.post(PAGE)
        .json(request.clone())
        .await
        .assert_status(404);
    visible.store(true, Ordering::Relaxed);
    projects.lock().expect("projects")[1]["id"] = json!(9);
    app.post(PAGE).json(request).await.assert_status(404);
    assert_eq!(reads.load(Ordering::Relaxed), 1);
}

#[laravel::test]
async fn a_group_rejects_ambiguous_and_missing_result_keys() {
    for (key, error) in [("score", "more than one"), ("rank", "did not return")] {
        let metrics = LazyLoadedStateGroup::new("metrics")
            .state(|_: Context, _: BTreeMap<String, Context>| async { Ok(json!({ "score": 0 })) });
        let app = common::app([Panel::new("admin").pages([Page::new("settings").content((
            TextEntry::new("score").lazy_loaded_state_group(metrics.clone()),
            TextEntry::new("rank")
                .lazy_loaded_state_group(metrics)
                .lazy_loaded_state_key(key),
        ))])]);
        let group = app
            .get(PAGE)
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json()["props"]["page"]["schema"][0]["lazyLoaded"]["group"]
            .clone();
        let response = app
            .post(PAGE)
            .json(json!({
                "component": "score", "form": "", "method": "filament:load",
                "arguments": {"components": ["score", "rank"], "group": group},
            }))
            .await;
        response.assert_server_error();
        assert!(response.text().contains(error), "{}", response.text());
    }
}

#[laravel::test]
async fn entries_infer_keys_only_when_needed_and_respect_overrides() {
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content((
        TextEntry::new("plain"),
        TextEntry::new("slotted").below_label("Note"),
        TextEntry::new("named")
            .key("custom")
            .lazy_loaded_state(true),
        TextEntry::new("eager")
            .state(3)
            .lazy_loaded_state_group(LazyLoadedStateGroup::new("metrics"))
            .lazy_loaded_state_key("score")
            .without_lazy_loaded_state_group(),
    ))])]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let schema = &page["props"]["page"]["schema"];
    assert!(schema[0]["key"].is_null());
    assert_eq!(schema[1]["key"], "slotted");
    assert_eq!(schema[2]["key"], "custom");
    assert!(schema[3]["key"].is_null());
    assert_eq!(schema[3]["props"]["state"], 3);
}

#[laravel::test]
async fn grouped_state_loads_only_with_its_group_and_a_poll_reads_it_through_the_group() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&calls);
    let metrics = LazyLoadedStateGroup::new("metrics").state(
        move |_: Context, records: BTreeMap<String, Context>| {
            counter.fetch_add(1, Ordering::Relaxed);
            let keys: Vec<String> = records.into_keys().collect();
            async move { Ok(json!({ "score": 0, "flag": false, "keys": keys })) }
        },
    );
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content((
        TextEntry::new("score")
            .state(|_| async { Err(laravel::Error::msg("individual read")) })
            .lazy_loaded_state_group(metrics.clone())
            .poll(Duration::from_secs(10)),
        TextEntry::new("flag")
            .lazy_loaded_state_group(metrics)
            .lazy_loaded_state(|context: Context| async move {
                Ok(context.request().header("x-eager").is_none())
            }),
        TextEntry::new("total").state(5).lazy_loaded_state(true),
    ))])]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let schema = &page["props"]["page"]["schema"];
    assert_eq!(schema[0]["key"], "score");
    assert_eq!(schema[1]["key"], "flag");
    assert_eq!(schema[2]["key"], "total");
    assert_eq!(schema[2]["lazyLoaded"]["target"], "component");
    assert!(schema[2]["lazyLoaded"].get("group").is_none());
    let group = schema[0]["lazyLoaded"]["group"].clone();
    assert_eq!(schema[1]["lazyLoaded"]["group"], group);
    let load = |component: &str, arguments: Value| {
        app.post(PAGE).json(json!({
            "component": component, "form": "", "method": "filament:load", "arguments": arguments,
        }))
    };

    load("score", json!({})).await.assert_status(404);
    let total = load("total", json!({})).await.assert_ok().json();
    assert_eq!(total["result"]["props"]["state"], 5);
    for arguments in [
        json!({"components": [], "group": group}),
        json!({"components": ["flag", "score"], "group": group}),
        json!({"components": ["score", "score"], "group": group}),
        json!({"components": ["score", " "], "group": group}),
        json!({"components": ["score", "x".repeat(1025)], "group": group}),
        json!({"components": ["score"]}),
        json!({"components": "score", "group": group}),
    ] {
        load("score", arguments).await.assert_status(422);
    }
    load("score", json!({"components": ["score"], "group": "other"}))
        .await
        .assert_status(404);
    load("total", json!({"components": ["total"], "group": group}))
        .await
        .assert_status(404);
    assert_eq!(calls.load(Ordering::Relaxed), 0);

    let loaded = load(
        "score",
        json!({"components": ["score", "flag"], "group": group}),
    )
    .await
    .assert_ok()
    .json();
    assert_eq!(loaded["result"][0]["props"]["state"], 0);
    assert_eq!(loaded["result"][1]["props"]["state"], false);
    app.post(PAGE)
        .header("x-eager", "1")
        .json(json!({
            "component": "score", "form": "", "method": "filament:load",
            "arguments": {"components": ["score", "flag"], "group": group},
        }))
        .await
        .assert_status(404);

    let refreshed = app
        .post(PAGE)
        .json(common::call(
            "score",
            "filament:refresh",
            json!({}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    assert!(refreshed["result"].get("lazyLoaded").is_none());
    assert_eq!(refreshed["result"]["props"]["state"], 0);
    assert_eq!(calls.load(Ordering::Relaxed), 2);
}

#[laravel::test]
async fn deferred_attributes_recheck_access_before_any_loader_runs() {
    let calls = Arc::new(AtomicUsize::new(0));
    let (grouped, individual) = (Arc::clone(&calls), Arc::clone(&calls));
    let group = LazyLoadedStateGroup::new("invoice").state(
        move |_: Context, _: BTreeMap<String, Context>| {
            grouped.fetch_add(1, Ordering::Relaxed);
            async { Ok(json!({ "note": "Paid", "total": 12 })) }
        },
    );
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content((
        TextEntry::new("note").lazy_loaded_state_group(group.clone()),
        TextEntry::from_attribute(InvoiceAttribute::Total).lazy_loaded_state_group(group),
        TextEntry::from_attribute(InvoiceAttribute::Total)
            .key("amount")
            .state(move |_| {
                individual.fetch_add(1, Ordering::Relaxed);
                async { Ok(json!(12)) }
            })
            .lazy_loaded_state(true),
    ))])]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let group = page["props"]["page"]["schema"][0]["lazyLoaded"]["group"].clone();
    assert_eq!(
        page["props"]["page"]["schema"][1]["lazyLoaded"]["entry"]["label"],
        "Total"
    );
    let load = |component: &str, arguments: Value| {
        app.post(PAGE).header("x-guest", "1").json(json!({
            "component": component, "form": "", "method": "filament:load", "arguments": arguments,
        }))
    };

    load("amount", json!({})).await.assert_status(404);
    load(
        "note",
        json!({"components": ["note", "total"], "group": group}),
    )
    .await
    .assert_status(404);
    assert_eq!(calls.load(Ordering::Relaxed), 0);
}

#[laravel::test]
async fn grouped_rows_recheck_access_to_the_collection_and_each_entry_before_reading() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&calls);
    let totals = LazyLoadedStateGroup::new("totals").state(
        move |_: Context, records: BTreeMap<String, Context>| {
            counter.fetch_add(1, Ordering::Relaxed);
            let values: Map<String, Value> =
                records.into_keys().map(|key| (key, json!(5))).collect();
            async move { Ok(values) }
        },
    );
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        RepeatableEntry::from_attribute(InvoiceAttribute::Lines)
            .state(json!([{"id": 1}, {"id": 2}]))
            .schema([TextEntry::from_attribute(InvoiceAttribute::Total)
                .lazy_loaded_state_group(totals)
                .lazy_loaded_state_key(|context: Context| async move {
                    Ok(context.subject::<Value>()?.expect("line")["id"].to_string())
                })]),
    ])])]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let (keys, group) = group_keys(&page);
    let request = json!({
        "component": keys[0], "form": "", "method": "filament:load",
        "arguments": {"components": keys, "group": group},
    });

    for header in ["x-hide-lines", "x-guest"] {
        app.post(PAGE)
            .header(header, "1")
            .json(request.clone())
            .await
            .assert_status(404);
    }
    assert_eq!(calls.load(Ordering::Relaxed), 0);
    let response = app.post(PAGE).json(request).await.assert_ok().json();
    assert_eq!(response["result"][1]["props"]["state"], 5);
    assert_eq!(calls.load(Ordering::Relaxed), 1);
}

#[laravel::test]
async fn native_rows_bind_grouped_entries_to_their_result_keys() {
    struct Project {
        id: u64,
    }

    let projects = Arc::new(Mutex::new(vec![17_u64, 6]));
    let scores = LazyLoadedStateGroup::new("scores").state(
        |_: Context, records: BTreeMap<String, Context>| async move {
            Ok(records
                .into_keys()
                .map(|key| (key, 1))
                .collect::<BTreeMap<_, _>>())
        },
    );
    let source = Arc::clone(&projects);
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        RepeatableEntry::new("projects")
            .state(move |_: Context| {
                let ids = source.lock().expect("projects").clone();
                async move { Ok(ids.into_iter().map(|id| Project { id }).collect::<Vec<_>>()) }
            })
            .schema([TextEntry::new("score")
                .lazy_loaded_state_group(scores)
                .lazy_loaded_state_key(|context: Context| async move {
                    Ok(context
                        .subject::<Project>()?
                        .expect("project")
                        .id
                        .to_string())
                })]),
    ])])]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let (keys, group) = group_keys(&page);
    let request = json!({
        "component": keys[0], "form": "", "method": "filament:load",
        "arguments": {"components": keys, "group": group},
    });

    app.post(PAGE).json(request.clone()).await.assert_ok();
    projects.lock().expect("projects").reverse();
    app.post(PAGE).json(request).await.assert_status(404);
}

#[laravel::test]
async fn lazy_loaded_entry_state_requires_an_ordinary_form_and_resolves_to_null() {
    let entry = TextEntry::new("score").state(4).lazy_loaded_state(true);
    let (deferred, eager) = (entry.clone(), entry.clone().lazy_loaded_state(false));
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        Text::new(move |context: Context| {
            let (deferred, eager) = (deferred.clone(), eager.clone());
            async move {
                let deferred = deferred.resolve_state(&context).await?;
                let eager = eager.resolve_state(&context).await?;
                Ok(format!("{deferred}/{eager}"))
            }
        }),
    ])])]);
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.props.content", "null/4");

    let direct = |schema: Vec<Component>| {
        common::app([
            Panel::new("admin").pages([Page::new("settings")
                .content([Form::new("direct").submit_directly(true).schema(schema)])]),
        ])
    };
    let error = direct(vec![entry.clone().into()])
        .boot()
        .await
        .expect_err("a direct form with lazy state");
    assert!(error.to_string().contains("lazy loading"), "{error}");
    let error = direct(vec![
        RepeatableEntry::new("rows")
            .state(json!([{"id": 1}]))
            .schema([entry.clone()])
            .into(),
    ])
    .boot()
    .await
    .expect_err("a direct form with lazy state in rows");
    assert!(error.to_string().contains("lazy loading"), "{error}");
    direct(vec![
        RepeatableEntry::new("rows")
            .state(json!([{"id": 1}]))
            .schema(move |_: Context| {
                let entry = entry.clone();
                async move { Ok(Schema::new([entry])) }
            })
            .into(),
    ])
    .get(PAGE)
    .await
    .assert_server_error();
}

#[laravel::test]
async fn a_collection_replaced_at_the_same_location_does_not_load_its_predecessors_rows() {
    let scores = LazyLoadedStateGroup::new("scores").state(
        |_, records: BTreeMap<String, Context>| async move {
            Ok(records
                .into_keys()
                .map(|key| (key, 1))
                .collect::<BTreeMap<_, _>>())
        },
    );
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        Section::new("Report").schema(move |context: Context| {
            let scores = scores.clone();
            async move {
                let name = if context.request().header("x-teams").is_some() {
                    "teams"
                } else {
                    "projects"
                };
                Ok(Schema::new([RepeatableEntry::new(name)
                    .state(json!([{"id": 1}]))
                    .schema([TextEntry::new("score")
                        .lazy_loaded_state_group(scores)
                        .lazy_loaded_state_key(
                            |context: Context| async move {
                                Ok(context.subject::<Value>()?.expect("row")["id"].to_string())
                            },
                        )])]))
            }
        }),
    ])])]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let entry = &page["props"]["page"]["schema"][0]["schema"][0]["schema"][0]["schema"][0];
    let request = json!({
        "component": entry["key"], "form": "", "method": "filament:load",
        "arguments": {"components": [entry["key"]], "group": entry["lazyLoaded"]["group"]},
    });

    app.post(PAGE)
        .header("x-teams", "1")
        .json(request.clone())
        .await
        .assert_status(404);
    let loaded = app.post(PAGE).json(request).await.assert_ok().json();
    assert_eq!(loaded["result"][0]["key"], entry["key"]);
    assert_eq!(loaded["result"][0]["props"]["state"], 1);
}

#[laravel::test]
async fn a_deferred_entry_keeps_its_slots_and_their_fields_in_the_form() {
    let app = common::form_app(
        Form::new("settings").schema([TextEntry::new("score")
            .state(|_| async { Err(laravel::Error::msg("individual read")) })
            .lazy_loaded_state(true)
            .below_label([TextInput::new("note")])]),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let entry = &page["props"]["page"]["schema"][0]["schema"][0];
    assert_eq!(entry["key"], "settings.score");
    assert_eq!(entry["lazyLoaded"]["target"], "component");
    assert_eq!(entry["schema"][0]["type"], "slot");
    let name = entry["schema"][0]["schema"][0]["props"]["name"].as_str();
    assert!(name.is_some_and(|name| name.ends_with("note")), "{entry}");
}

#[laravel::test]
async fn a_deferred_custom_entry_keeps_the_fields_in_its_schema() {
    let app = common::form_app(
        Form::new("settings").schema([Entry::custom(
            "score",
            CustomComponent::new("score-card", ()).schema([TextInput::new("note").required(true)]),
        )
        .state(|_| async { Err(laravel::Error::msg("individual read")) })
        .lazy_loaded_state(true)]),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let entry = &page["props"]["page"]["schema"][0]["schema"][0];
    assert_eq!(entry["lazyLoaded"]["target"], "component");
    assert_eq!(entry["schema"][0]["props"]["name"], "note", "{entry}");
}

#[laravel::test]
async fn a_deferred_entry_with_a_deferred_schema_advertises_its_fields() {
    let app = common::form_app(
        Form::new("settings").schema([Entry::custom(
            "score",
            CustomComponent::new("score-card", ())
                .schema(Schema::new([TextInput::new("note").required(true)]).lazy_loaded(true)),
        )
        .lazy_loaded_state(true)]),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let entry = &page["props"]["page"]["schema"][0]["schema"][0];
    assert_eq!(entry["key"], "settings.score");
    assert_eq!(entry["lazyLoaded"]["target"], "component");
    assert_eq!(entry["lazyLoaded"]["fields"], json!(["note"]));
    assert!(entry["lazyLoaded"].get("entry").is_some());
    assert!(
        entry
            .get("schema")
            .is_none_or(|schema| schema == &json!([]))
    );
}
