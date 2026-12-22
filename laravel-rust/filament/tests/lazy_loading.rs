//! Deferred rendering and lazy target validation.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::Action;
use filament::expression::state;
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::RepeatableEntry;
use filament::schemas::{Component, CustomComponent, Modal, Section, Text};
use filament::{Context, HtmlString, Page, Panel, Schema};
use laravel::testing::prelude::*;
use serde_json::Value;

use common::{PAGE, Submission as _, Submitted};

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
        Section::new("No key").schema(schema.clone()).into(),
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
