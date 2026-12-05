//! The routes' request bodies, and the route that runs components' methods.

mod common;

use common::{FORM, METHODS};
use filament::forms::{Form, Select, SelectOption, TextInput};
use filament::schema::{Component, Section};
use filament::{Context, Page, Panel};
use laravel::testing::prelude::*;
use serde::Deserialize;

fn app() -> Application {
    common::form_app(
        Form::make("settings").schema([
            Component::from(
                Select::make("country")
                    .required()
                    .options([("fr", "France"), ("us", "United States")]),
            ),
            Select::make("city")
                .depends_on("country")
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
async fn a_selects_options_method_loads_its_options_for_the_submitted_state() {
    let app = app();

    app.post(METHODS)
        .json(json!({ "component": "settings.city", "method": "options", "state": { "country": "us" } }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": [{ "value": "us-capital", "label": "Capital" }] }));
    app.post(METHODS)
        .json(json!({ "component": "settings.country", "method": "options", "arguments": null }))
        .await
        .assert_ok()
        .assert_json_path("result.1", json!({ "value": "us", "label": "United States" }));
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
        json!({ "component": "settings.city", "method": "options", "state": null }),
        json!({ "component": "settings.city", "method": "options" }),
    ] {
        app.post(METHODS)
            .json(body)
            .await
            .assert_ok()
            .assert_json_path("result.0.value", "none");
    }
}

#[laravel::test]
async fn a_method_needs_a_component_at_its_address_that_has_it() {
    let app = app();

    for (component, method) in [
        ("settings.nope", "options"),
        ("settings.name", "options"),
        ("city", "options"),
        ("settings.city", "nope"),
        // Only a select that searches the server has a search method.
        ("settings.city", "search"),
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

    let page = app.get(common::PAGE).await;
    page.assert_inertia().equals("page.schema.0.schema.0.key", "title");
    // A text input without the hook has no methods, so no key.
    let slug = page.assert_inertia().prop("page.schema.0.schema.1").cloned();
    assert!(slug.as_ref().is_some_and(|node| node.get("key").is_none()), "{slug:?}");

    // The title is unchanged, the locked field is disabled, and `is_admin` isn't a field, so only
    // the slug and the owner, as text, come back.
    app.post(METHODS)
        .json(json!({
            "component": "settings.title",
            "method": "afterStateUpdated",
            "state": { "title": "Hello World", "slug": "", "owner_id": null },
        }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": null, "state": { "slug": "hello-world", "owner_id": "5" } }));

    // Nothing changed, so there's no state.
    app.post(METHODS)
        .json(json!({
            "component": "settings.title",
            "method": "afterStateUpdated",
            "state": { "title": "Hi", "slug": "hi", "owner_id": "5" },
        }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": null }));

    // A field without the hook has no method, and nor does a disabled one, whose hook the user
    // can't trigger.
    for component in ["settings.slug", "settings.locked"] {
        app.post(METHODS)
            .json(json!({ "component": component, "method": "afterStateUpdated" }))
            .await
            .assert_not_found();
    }
}
