//! The routes' request bodies, and the route that runs components' methods.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use common::{METHODS, Submission};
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
                    Ok(match context.state().get_string("country").as_deref() {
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
                            context.state().get_string("country").as_deref().unwrap_or("-")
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
            let name = context.state().get_string("name").unwrap_or_default();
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
        .equals("page.schema.1.key", "settings");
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
    }
}

#[laravel::test]
async fn a_body_must_be_json() {
    let app = app();

    {
        let route = METHODS;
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
                        let title = state.get_string("title").unwrap_or_default();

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
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "title": "Hello World", "slug": "", "owner_id": null, "locked": "kept" },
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
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "title": "Hi", "slug": "hi", "owner_id": "5", "locked": "kept" },
            "updated": ["title"],
        }))
        .await
        .assert_ok()
        .assert_json_path("schema.0.key", "settings.title")
        .json();
    assert!(response.get("state").is_none(), "{response}");

    // Changes reach the server through the form: fields have no `afterStateUpdated` of their own.
    for field in ["settings.title", "settings.slug"] {
        app.post(METHODS)
            .json(json!({ "component": field, "method": "afterStateUpdated", "updated": ["title"] }))
            .await
            .assert_not_found();
    }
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
                    let title = context.state().get_string("title").unwrap_or_default();
                    context.state().set("slug", title.to_lowercase());
                    Ok(())
                }
            })),
            // Sees the slug the title's hook set before it.
            TextInput::make("slug")
                .after_state_updated(|context: Context| async move {
                    let slug = context.state().get_string("slug").unwrap_or_default();
                    context.state().set("path", format!("/{slug}"));
                    Ok(())
                })
                .into(),
            TextInput::make("path").into(),
            TextInput::make("locked").disabled().after_state_updated(panics).into(),
            TextInput::make("secret").hidden().after_state_updated(panics).into(),
            Select::make("owner")
                .search_using(|context: Context, _: String| async move {
                    let path = context.state().get_string("path").unwrap_or_default();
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
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "title": "Hello", "slug": "", "path": "", "locked": "", "secret": "", "owner": null },
            // A field changed twice runs once, in the place of its last change.
            "updated": ["title", "slug", "title", "locked", "secret", "nope", "slug"],
        }))
        .await
        .assert_ok()
        .assert_json_path("result", Value::Null)
        .assert_json_path("state", json!({ "slug": "hello", "path": "/hello" }))
        // The changes render the form.
        .assert_json_path("schema.0.key", "settings.title");
    assert_eq!(title_runs.load(Ordering::SeqCst), 1);

    // Only the changes it sends run: the field it calls isn't one of them by itself.
    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "title": "Hi", "slug": "typed", "path": "", "locked": "", "secret": "", "owner": null },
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

#[laravel::test]
#[allow(
    clippy::too_many_lines,
    reason = "one form's keys, state paths, hooks and submission"
)]
async fn keys_and_state_paths_nest_and_submit_runs_hooks_validates_and_saves_in_one_request() {
    let submitted = common::Submitted::default();
    let app = common::form_app(
        submitted.form().schema([
            // A key nests keys, and a state path nests state, each on its own.
            Component::from(
                Section::make("Billing")
                    .key("billing")
                    .state_path("address")
                    .schema([TextInput::make("city")
                        .required()
                        .after_state_updated(|context: Context| async move {
                            let city = context.state().get_string("address.city").unwrap_or_default();
                            context.state().set("address.postcode", format!("{}1", &city[..1]));
                            Ok(())
                        })]),
            ),
            Section::make("Contact")
                .state_path("contact")
                .schema([
                    TextInput::make("email").required(),
                    TextInput::make("address.postcode").key("postcode"),
                ])
                .into(),
            TextInput::make("address.postcode").into(),
        ]),
    );

    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.key", "settings")
        .equals("page.schema.0.schema.0.key", "settings.billing")
        .equals("page.schema.0.schema.0.schema.0.key", "settings.billing.city")
        .equals("page.schema.0.schema.0.schema.0.props.name", "address.city")
        // A section without a key adds nothing to the keys inside it.
        .equals("page.schema.0.schema.1.schema.0.key", "settings.email")
        .equals("page.schema.0.schema.1.schema.0.props.name", "contact.email")
        // `key()` replaces the name in the key, not in the state path.
        .equals("page.schema.0.schema.1.schema.1.key", "settings.postcode")
        .equals("page.schema.0.schema.1.schema.1.props.name", "contact.address.postcode")
        .equals("page.schema.0.schema.2.key", "settings.address.postcode")
        .equals(
            "page.schema.0.props.state",
            json!({
                "address.city": "",
                "contact.email": "",
                "contact.address.postcode": "",
                "address.postcode": "",
            }),
        );

    // The form runs a field's hook, which sets state by state path, and a component is only
    // found at its absolute key.
    let empty =
        json!({ "address.city": "", "contact.email": "", "contact.address.postcode": "", "address.postcode": "" });
    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": common::holding(empty.clone(), json!({ "address.city": "Leeds" })),
            "updated": ["address.city"],
        }))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "address.postcode": "L1" }));
    app.post(METHODS)
        .json(json!({ "component": "settings.city", "method": "search", "updated": ["address.city"] }))
        .await
        .assert_not_found();

    // Submitting runs the pending hooks first, and returns their changes with the errors, by
    // state path, without saving.
    let response = app
        .post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "submit",
            "state": common::holding(empty, json!({ "address.city": "York" })),
            "updated": ["address.city"],
        }))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["state"], json!({ "address.postcode": "Y1" }));
    assert_eq!(
        response["errors"],
        json!({ "contact.email": "The email field is required." })
    );
    assert!(response.get("saved").is_none(), "{response}");
    assert_eq!(submitted.get(), None);

    // A valid submission saves the hooks' values, nested by state path, and the form loads again.
    let response = app
        .post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "submit",
            "state": { "address.city": "York", "contact.email": "ada@example.com" },
            "updated": ["address.city"],
        }))
        .await
        .assert_ok()
        .json();
    assert!(response.get("errors").is_none(), "{response}");
    assert_eq!(response["saved"]["schema"][0]["key"], "settings.billing");
    assert_eq!(
        submitted.get(),
        Some(json!({
            "address": { "city": "York", "postcode": "Y1" },
            "contact": { "email": "ada@example.com", "address": { "postcode": null } },
        }))
    );
}

#[laravel::test]
async fn a_submit_handlers_validation_errors_show_under_the_fields_and_others_fail_the_request() {
    let app = |error: fn() -> laravel::Error| {
        common::form_app(
            Form::make("settings")
                .submit(move |_, _: Value| async move { Err::<(), _>(error()) })
                .schema([TextInput::make("name")]),
        )
    };

    let response = app(|| {
        laravel::validation::InvalidInput::new()
            .with("name", "The name is taken.")
            .into()
    })
    .post(METHODS)
    .json(common::submit(serde_json::json!({ "name": "Dan" })))
    .await
    .assert_ok()
    .json();
    assert_eq!(response["errors"], serde_json::json!({ "name": "The name is taken." }));
    assert!(response.get("saved").is_none(), "{response}");

    app(|| laravel::abort(409))
        .post(METHODS)
        .json(common::submit(serde_json::json!({ "name": "Dan" })))
        .await
        .assert_status(409);
}

#[laravel::test]
async fn fields_that_share_a_state_path_act_as_the_one_that_shows() {
    let submitted = common::Submitted::default();
    let hooks = Arc::new(std::sync::Mutex::new(Vec::<&str>::new()));
    let price = |key: &'static str, plan: &'static str| {
        let hooks = hooks.clone();

        TextInput::make("price")
            .key(key)
            .visible_using(move |context: Context| async move {
                Ok(context.state().get_string("plan").as_deref() == Some(plan))
            })
            .renders_only_itself()
            .after_state_updated(move |context: Context| {
                hooks.lock().expect("lock").push(plan);
                context.state().set("note", plan);
                async { Ok(()) }
            })
    };
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(serde_json::json!({ "price": "0" })) })
            .schema([
                Component::from(Select::make("plan").options([("free", "Free"), ("paid", "Paid")])),
                // The free plan shows its price, which the user can't change.
                price("free_price", "free").disabled().into(),
                price("paid_price", "paid").required().into(),
                TextInput::make("note").into(),
            ]),
    );

    // On the paid plan, the price the user typed is kept, and only the shown field's hook runs,
    // but each field at the path renders.
    let response = app
        .post(METHODS)
        .json(serde_json::json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "plan": "paid", "price": "30" },
            "updated": ["price"],
        }))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["state"], serde_json::json!({ "note": "paid" }));
    let keys: Vec<&String> = response["nodes"].as_object().expect("nodes").keys().collect();
    assert_eq!(keys, ["settings.free_price", "settings.paid_price"]);

    app.post(METHODS)
        .json(common::submit(serde_json::json!({ "plan": "paid", "price": "30" })))
        .await
        .assert_saved();
    assert_eq!(submitted.get().expect("saved")["price"], "30");
    assert_eq!(*hooks.lock().expect("lock"), ["paid"]);

    // On the free plan, the shown field is disabled, so the price keeps its initial value.
    let response = app
        .post(METHODS)
        .json(common::submit(serde_json::json!({ "plan": "free", "price": "30" })))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["saved"]["state"]["price"], "0");
    assert!(submitted.get().expect("saved").get("price").is_none());
}
