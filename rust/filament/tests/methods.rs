//! The routes' request bodies, and the route that runs components' methods.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use common::{FORM, METHODS};
use filament::forms::{Form, Select, SelectOption, TextInput};
use filament::schema::{Component, Section};
use filament::{Context, Page, Panel};
use laravel::testing::prelude::*;
use serde::Deserialize;
use serde_json::Value;

fn app() -> Application {
    common::form_app(
        Form::make("settings").schema([
            Component::from(
                Select::make("country")
                    .required()
                    .options([("fr", "France"), ("us", "United States")]),
            ),
            Select::make("city")
                .options_using(|context: Context| async move {
                    Ok(match context.state().get_str("country").as_deref() {
                        Some(country) => vec![SelectOption::new(format!("{country}-capital"), "Capital")],
                        None => vec![SelectOption::new("none", "Choose a country first")],
                    })
                })
                .into(),
            Select::make("owner")
                .search_using(|context: Context, search: String| async move {
                    Ok(vec![SelectOption::new(
                        "1",
                        format!(
                            "{search} in {}",
                            context.state().get_str("country").as_deref().unwrap_or("-")
                        ),
                    )])
                })
                .option_label_using(|_, value: String| async move { Ok(Some(value)) })
                .into(),
            TextInput::make("name").into(),
        ]),
    )
}

#[laravel::test]
async fn a_select_that_searches_the_server_returns_its_search_results() {
    let app = app();

    app.post(METHODS)
        .json(json!({
            "component": "settings.owner",
            "method": "search",
            "arguments": { "search": "Ada" },
            "state": { "country": "fr" },
        }))
        .await
        .assert_ok()
        .assert_json_path("result", json!([{ "value": "1", "label": "Ada in fr" }]));
    app.post(METHODS)
        .json(json!({ "component": "settings.owner", "method": "search" }))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments.search"]);
}

#[laravel::test]
async fn a_null_or_missing_state_uses_the_defaults() {
    let app = app();

    for body in [
        json!({ "component": "settings.owner", "method": "search", "arguments": { "search": "Ada" }, "state": null }),
        json!({ "component": "settings.owner", "method": "search", "arguments": { "search": "Ada" } }),
    ] {
        app.post(METHODS)
            .json(body)
            .await
            .assert_ok()
            .assert_json_path("result.0.label", "Ada in -");
    }
}

#[laravel::test]
async fn a_method_needs_a_component_at_its_address_that_has_it() {
    let app = app();

    for (component, method) in [
        ("settings.nope", "search"),
        ("settings.name", "search"),
        ("owner", "search"),
        ("settings.owner", "nope"),
        // Only a select that searches the server has a search method, and options render with
        // the form instead.
        ("settings.city", "search"),
        ("settings.city", "options"),
    ] {
        app.post(METHODS)
            .json(json!({ "component": component, "method": method, "arguments": { "search": "x" } }))
            .await
            .assert_not_found();
    }
}

#[derive(Deserialize)]
struct Greeting {
    greeting: String,
}

fn greeter() -> Component {
    Component::new("greeter", json!({})).key("greeter").method(
        "greet",
        |context: Context, arguments: Greeting| async move {
            let name = context.state().get_str("name").unwrap_or_default();
            Ok(json!({ "text": format!("{}, {name}", arguments.greeting) }))
        },
    )
}

#[laravel::test]
async fn a_custom_components_method_gets_its_arguments_and_its_forms_state() {
    let app = common::app([Panel::make("admin").pages([Page::make("settings").schema([
        greeter(),
        Form::make("settings")
            .schema([
                Component::from(TextInput::make("name")),
                Section::make("Inside").schema([greeter()]).into(),
            ])
            .into(),
    ])])]);

    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.methodsUrl", METHODS)
        .equals("page.schema.0.key", "greeter")
        .equals("page.schema.1.props.schemaKey", "settings");
    app.post(METHODS)
        .json(json!({
            "component": "settings.greeter",
            "method": "greet",
            "arguments": { "greeting": "Hello" },
            "state": { "name": "Dan", "other": "dropped" },
        }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": { "text": "Hello, Dan" } }));
    // Outside a form, the state is empty, whatever the browser sends.
    app.post(METHODS)
        .json(json!({
            "component": "greeter",
            "method": "greet",
            "arguments": { "greeting": "Hi" },
            "state": { "name": "Dan" },
        }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": { "text": "Hi, " } }));
    app.post(METHODS)
        .json(json!({ "component": "greeter", "method": "greet", "arguments": { "greeting": 1 } }))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments"]);
}

#[laravel::test]
async fn a_methods_body_of_the_wrong_shape_names_the_field() {
    let app = app();

    for (body, field) in [
        (json!({ "method": "options" }), "component"),
        (json!({ "component": 1, "method": "options" }), "component"),
        (json!({ "component": "settings.city" }), "method"),
        (
            json!({ "component": "settings.city", "method": "options", "arguments": [1] }),
            "arguments",
        ),
        (
            json!({ "component": "settings.city", "method": "options", "state": ["us"] }),
            "state",
        ),
        (
            json!({ "component": "settings.owner", "method": "search", "updated": "name" }),
            "updated",
        ),
    ] {
        app.post(METHODS)
            .json(body)
            .await
            .assert_status(422)
            .assert_invalid(&[field]);
    }
}

#[laravel::test]
async fn a_body_that_isnt_a_json_object_is_no_input() {
    let app = app();

    for body in ["null", "[1]", "\"x\"", ""] {
        app.post(METHODS)
            .header("content-type", "application/json")
            .header("accept", "application/json")
            .body(body)
            .await
            .assert_status(422)
            .assert_invalid(&["component"]);
        app.post(FORM)
            .header("content-type", "application/json")
            .header("accept", "application/json")
            .body(body)
            .await
            .assert_status(422)
            .assert_invalid(&["country"])
            .assert_valid(&["city", "name"]);
    }
}

#[laravel::test]
async fn a_body_must_be_json() {
    let app = app();

    for route in [FORM, METHODS] {
        app.post(route)
            .header("accept", "application/json")
            .form([("component", "settings.city"), ("country", "fr")])
            .await
            .assert_status(415)
            .assert_json_path("message", "The request body must be JSON.");
        app.post(route)
            .header("accept", "application/json")
            .await
            .assert_status(415);
        app.post(route)
            .header("content-type", "application/json")
            .header("accept", "application/json")
            .body("{")
            .await
            .assert_bad_request();
    }
}

#[laravel::test]
async fn after_state_updated_sends_only_the_enabled_fields_it_changed() {
    let app = common::form_app(
        Form::make("settings")
            .fill_using(|_| async { Ok(json!({ "locked": "kept" })) })
            .schema([
                Component::from(
                    TextInput::make("title").after_state_updated(|context: Context| async move {
                        let state = context.state();
                        let title = state.get_str("title").unwrap_or_default();

                        state.set("title", title.clone());
                        state.set("slug", title.to_lowercase().replace(' ', "-"));
                        state.set("owner_id", 5);
                        state.set("locked", "changed");
                        state.set("is_admin", true);
                        // Later reads see the values set before them.
                        assert_eq!(state.get("owner_id"), json!(5));

                        Ok(())
                    }),
                ),
                TextInput::make("slug").into(),
                Select::make("owner_id").options([("5", "Five")]).into(),
                TextInput::make("locked")
                    .disabled()
                    .after_state_updated(|_| async { panic!("the hook of a disabled field ran") })
                    .into(),
            ]),
    );

    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.afterStateUpdated", true)
        .equals("page.schema.0.schema.0.props.live", Value::Null)
        .equals("page.schema.0.schema.1.props.afterStateUpdated", false)
        .equals("page.schema.0.schema.3.props.afterStateUpdated", false);

    // The title is unchanged, the locked field is disabled, and `is_admin` isn't a field, so only
    // the slug and the owner, as text, come back.
    app.post(METHODS)
        .json(json!({
            "component": "settings.title",
            "method": "afterStateUpdated",
            "state": { "title": "Hello World", "slug": "", "owner_id": null },
            "updated": ["title"],
        }))
        .await
        .assert_ok()
        .assert_json_path("result", Value::Null)
        .assert_json_path("state", json!({ "slug": "hello-world", "owner_id": "5" }));

    // Nothing changed, so there's no state, but the title's change renders the form.
    let response = app
        .post(METHODS)
        .json(json!({
            "component": "settings.title",
            "method": "afterStateUpdated",
            "state": { "title": "Hi", "slug": "hi", "owner_id": "5" },
            "updated": ["title"],
        }))
        .await
        .assert_ok()
        .assert_json_path("schema.0.key", "title")
        .json();
    assert!(response.get("state").is_none(), "{response}");

    // A field without the hook or `live()` has no method. A disabled one has, since its change
    // still reaches the server, but its hook doesn't run.
    app.post(METHODS)
        .json(json!({ "component": "settings.slug", "method": "afterStateUpdated" }))
        .await
        .assert_not_found();
    app.post(METHODS)
        .json(json!({ "component": "settings.locked", "method": "afterStateUpdated" }))
        .await
        .assert_ok();
}

#[laravel::test]
async fn after_state_updated_runs_the_hooks_of_the_changes_it_sends_and_other_methods_only_read() {
    let title_runs = Arc::new(AtomicUsize::new(0));
    let runs = Arc::clone(&title_runs);
    let panics = |_: Context| async { panic!("the hook of a disabled or hidden field ran") };
    let app = common::form_app(
        Form::make("settings").schema([
            Component::from(TextInput::make("title").after_state_updated(move |context: Context| {
                runs.fetch_add(1, Ordering::SeqCst);
                async move {
                    let title = context.state().get_str("title").unwrap_or_default();
                    context.state().set("slug", title.to_lowercase());
                    Ok(())
                }
            })),
            // Sees the slug the title's hook set before it.
            TextInput::make("slug")
                .after_state_updated(|context: Context| async move {
                    let slug = context.state().get_str("slug").unwrap_or_default();
                    context.state().set("path", format!("/{slug}"));
                    Ok(())
                })
                .into(),
            TextInput::make("path").into(),
            TextInput::make("locked").disabled().after_state_updated(panics).into(),
            TextInput::make("secret").hidden().after_state_updated(panics).into(),
            Select::make("owner")
                .search_using(|context: Context, _: String| async move {
                    let path = context.state().get_str("path").unwrap_or_default();
                    // Dropped: a method only reads.
                    context.state().set("title", "changed");
                    Ok(vec![SelectOption::new("1", path)])
                })
                .option_label_using(|_, _| async { Ok(None) })
                .into(),
        ]),
    );

    // The hooks run in the order the browser sends, whichever field's address it calls.
    app.post(METHODS)
        .json(json!({
            "component": "settings.slug",
            "method": "afterStateUpdated",
            "state": { "title": "Hello" },
            // A field changed twice runs once, in the place of its last change.
            "updated": ["title", "slug", "title", "locked", "secret", "nope", "slug"],
        }))
        .await
        .assert_ok()
        .assert_json_path("result", Value::Null)
        .assert_json_path("state", json!({ "slug": "hello", "path": "/hello" }))
        // The changes render the form.
        .assert_json_path("schema.0.key", "title");
    assert_eq!(title_runs.load(Ordering::SeqCst), 1);

    // Only the changes it sends run: the field it calls isn't one of them by itself.
    app.post(METHODS)
        .json(json!({
            "component": "settings.title",
            "method": "afterStateUpdated",
            "state": { "title": "Hi", "slug": "typed" },
            "updated": ["slug"],
        }))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "path": "/typed" }));
    assert_eq!(title_runs.load(Ordering::SeqCst), 1);

    // A search sees the browser's values, runs no hook even when it's sent changes, drops its
    // own changes, and renders nothing.
    app.post(METHODS)
        .json(json!({
            "component": "settings.owner",
            "method": "search",
            "arguments": { "search": "x" },
            "state": { "title": "Hello", "path": "/typed" },
            "updated": ["title", "slug"],
        }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": [{ "value": "1", "label": "/typed" }] }));
    assert_eq!(title_runs.load(Ordering::SeqCst), 1);
}
