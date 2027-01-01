//! The routes' request bodies, and the route that runs components' methods.

use crate::common;

use std::io;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::forms::{Form, Select, SelectOption, SelectOptions, TextInput};
use filament::schemas::{Component, CustomComponent, Method, Section, Text};
use filament::{Context, Page, Panel, Realtime, Schema, Subject};
use laravel::config::broadcasting::Reverb;
use laravel::routing::Router;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::validation::{InvalidInput, Rule};
use serde::Deserialize;
use serde_json::Value;
use tracing::instrument::WithSubscriber;

use crate::common::{METHODS, PAGE, Submission, Submitted};

fn app() -> Application {
    common::form_app(
        Form::new("settings").schema((
            Select::new("country")
                .required(true)
                .options([("fr", "France"), ("us", "United States")]),
            Select::new("city").options(|context: Context| async move {
                Ok(match context.state().get_string("country").as_deref() {
                    Some(country) => {
                        vec![SelectOption::new(format!("{country}-capital"), "Capital")]
                    }
                    None => vec![SelectOption::new("none", "Choose a country first")],
                })
            }),
            Select::new("owner")
                .searchable(true)
                .options(SelectOptions::remote(|context, search| async move {
                    let Some(search) = search else {
                        return Ok(Vec::new());
                    };
                    Ok(vec![SelectOption::new(
                        "1",
                        format!(
                            "{search} in {}",
                            context
                                .state()
                                .get_string("country")
                                .as_deref()
                                .unwrap_or("-")
                        ),
                    )])
                }))
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), value))
                        .collect())
                }),
            TextInput::new("name"),
        )),
    )
}

#[test]
#[should_panic(expected = "more than one component has the key")]
fn embedded_standalone_schemas_reject_duplicate_keys_during_registration() {
    Schema::new([
        Text::new("First").key("summary"),
        Text::new("Second").key("summary"),
    ])
    .name("report")
    .register(&mut Router::default());
}

#[laravel::test]
async fn embedded_schemas_allow_advertised_realtime_reads() {
    let status = Text::new("Published")
        .key("status")
        .subject(json!({"id":7}))
        .subject_key("report.7")
        .realtime(true);
    let app = common::configure([])
        .with_routing(|routing, _| {
            routing.web(|route| Schema::new([status]).name("reports").register(route));
        })
        .with_providers(|providers| {
            providers.add(Realtime::new().scope_using(|_| async { Ok("reader".to_owned()) }));
        })
        .with_config(|config, _| {
            config.broadcasting.default = "reverb".to_owned();
            config
                .broadcasting
                .add_connection("reverb", Reverb::new("app", "key", "secret"));
        })
        .create();
    let url = "/_schemas/reports";
    let schema = app.get(url).await.assert_ok().json();
    let scope = schema["schema"][0]["realtime"]["scope"].as_str().unwrap();
    for method in ["filament:authorizeRealtime", "filament:refreshSubject"] {
        app.post(url)
            .json(common::call(
                "status",
                method,
                json!({"scope":scope, "socketId":"41.2"}),
                json!({}),
            ))
            .await
            .assert_ok();
    }
}

#[laravel::test]
async fn embedded_panel_schemas_revalidate_lazy_reads_and_reject_actions_and_uploads() {
    #[laravel::query]
    struct Directory {
        team: String,
    }

    let team = Arc::new(Mutex::new("north"));
    let allowed = Arc::clone(&team);
    let schema = Schema::new((
        Section::new("Summary")
            .key("summary")
            .schema(Schema::new([Text::new("Loaded")]).lazy_loaded(true)),
        Form::new("filters")
            .submit_action(false)
            .schema([Select::new("owner")
                .searchable(true)
                .options(SelectOptions::remote(|_, search| async move {
                    Ok(search.map_or_default(|search| vec![SelectOption::new("1", search)]))
                }))
                .get_option_labels_using(|_, _: Vec<String>| async { Ok(Vec::new()) })]),
        Action::new("preview").action(Method::new(|_, _: Value| async { Ok("unexpected action") })),
    ))
    .name("report")
    .subject(
        Subject::of::<Value>().resolve_using(move |context: Context| {
            let allowed = *allowed.lock().unwrap();
            async move {
                let query = context.request().query::<Directory>().await?;
                if query.team != allowed {
                    return Err(laravel::abort(403));
                }
                Ok(json!({"name":query.team}))
            }
        }),
    )
    .columns(2)
    .inputs([("team", [Rule::required(), Rule::one_of(["north", "south"])])]);
    let app = common::app([Panel::new("admin").pages([]).embeddable_schemas([schema])]);
    let url = "/admin/_schemas/report?team=north";
    let response = app.get(url).await.assert_ok().json();
    assert_eq!(response["methodsUrl"], url);
    assert_eq!(response["schemaLayout"]["columns"]["lg"], 2);
    assert_eq!(response["schema"][0]["lazyLoaded"]["target"], "schema");
    let search = common::call(
        "filters.owner",
        "search",
        json!({"search":"Ada"}),
        json!({"team":"south"}),
    );
    app.post(url)
        .json(&search)
        .await
        .assert_ok()
        .assert_json_path("result.0.label", "Ada");
    let load = json!({"component":"summary", "method":"filament:load"});
    app.post(url)
        .json(&load)
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.props.content", "Loaded");
    app.post("/admin/_schemas/report")
        .json(&load)
        .await
        .assert_status(422);
    app.post(url)
        .header("X-Filament-Upload", "store")
        .json(&load)
        .await
        .assert_forbidden();
    app.post(url)
        .json(common::call("preview", "action", json!({}), json!({})))
        .await
        .assert_forbidden();
    app.post(url)
        .json(json!({"component":"unknown", "method":"preview", "schema":[]}))
        .await
        .assert_not_found();

    *team.lock().unwrap() = "south";
    app.post(url).json(&search).await.assert_forbidden();
    app.post(url).json(&load).await.assert_forbidden();
    app.get(url).await.assert_forbidden();
}

#[laravel::test]
async fn a_select_that_searches_the_server_returns_its_search_results() {
    let app = app();

    app.post(METHODS)
        .json(common::call(
            "settings.owner",
            "search",
            json!({ "search": "Ada" }),
            json!({ "country": "fr" }),
        ))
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
            .json(
                json!({ "component": component, "method": method, "arguments": { "search": "x" } }),
            )
            .await
            .assert_not_found();
    }
}

#[derive(Deserialize)]
struct Greeting {
    greeting: String,
}

fn greeter() -> Component {
    CustomComponent::new("greeter", json!({}))
        .key("greeter")
        .method(
            "greet",
            |context: Context, arguments: Greeting| async move {
                let name = context.state().get_string("name").unwrap_or_default();
                Ok(json!({ "text": format!("{}, {name}", arguments.greeting) }))
            },
        )
        .into()
}

#[laravel::test]
async fn a_custom_components_method_gets_its_arguments_and_its_forms_state() {
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content((
        greeter(),
        Form::new("settings").schema((
            TextInput::new("name"),
            Section::new("Inside").schema([greeter()]),
        )),
    ))])]);

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.methodsUrl", METHODS)
        .equals("page.schema.0.key", "greeter")
        .equals("page.schema.1.key", "settings");
    app.post(METHODS)
        .json(common::call(
            "settings.greeter",
            "greet",
            json!({ "greeting": "Hello" }),
            json!({ "name": "Dan", "other": "dropped" }),
        ))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": { "text": "Hello, Dan" } }));
    // Outside a form, the state is empty, whatever the browser sends.
    app.post(METHODS)
        .json(common::call(
            "greeter",
            "greet",
            json!({ "greeting": "Hi" }),
            json!({ "name": "Dan" }),
        ))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": { "text": "Hi, " } }));
    app.post(METHODS)
        .json(json!({ "component": "greeter", "method": "greet", "arguments": { "greeting": 1 } }))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments"])
        // What didn't fit describes the method's types, so it isn't sent.
        .assert_json_path("errors.arguments.0", "The arguments are invalid.")
        .assert_dont_see("integer");
    app.post(METHODS)
        .json(json!({ "component": "greeter", "method": "greet" }))
        .await
        .assert_status(422)
        .assert_json_path("errors.arguments.0", "The arguments are invalid.");
}

/// Collects the fields of every event logged on this thread while it's the default.
#[derive(Clone, Default)]
struct Logs(Arc<Mutex<String>>);

impl tracing::Subscriber for Logs {
    fn enabled(&self, _: &tracing::Metadata<'_>) -> bool {
        true
    }

    fn new_span(&self, _: &tracing::span::Attributes<'_>) -> tracing::span::Id {
        tracing::span::Id::from_u64(1)
    }

    fn record(&self, _: &tracing::span::Id, _: &tracing::span::Record<'_>) {}

    fn record_follows_from(&self, _: &tracing::span::Id, _: &tracing::span::Id) {}

    fn event(&self, event: &tracing::Event<'_>) {
        event.record(
            &mut |field: &tracing::field::Field, value: &dyn std::fmt::Debug| {
                let line = format!("{}={value:?}\n", field.name());
                self.0.lock().expect("lock").push_str(&line);
            },
        );
    }

    fn enter(&self, _: &tracing::span::Id) {}

    fn exit(&self, _: &tracing::span::Id) {}
}

#[laravel::test]
async fn a_methods_invalid_arguments_are_logged_without_their_values() {
    let app =
        common::app([Panel::new("admin").pages([Page::new("settings").content([greeter()])])]);
    // A second registered subscriber prevents other test threads from caching this callsite as disabled.
    let other = tracing::Dispatch::new(tracing::subscriber::NoSubscriber::default());
    drop(tracing::dispatcher::set_default(&other));
    let logs = Logs::default();

    async {
        app.post(METHODS)
            .json(json!({ "component": "greeter", "method": "greet", "arguments": { "greeting": 987_654_321 } }))
            .await
            .assert_status(422);
    }
    .with_subscriber(logs.clone())
    .await;

    let logged = logs.0.lock().expect("lock").clone();
    assert!(
        logged.contains("A component method's arguments are invalid."),
        "{logged}"
    );
    assert!(!logged.contains("987654321"), "{logged}");
}

#[laravel::test]
async fn a_methods_body_of_the_wrong_shape_names_the_field() {
    let app = app();

    for (body, field) in [
        (json!({ "method": "options" }), "component"),
        (json!({ "component": 1, "method": "options" }), "component"),
        (json!({ "component": "settings.city" }), "method"),
        (json!({ "component": "", "method": "options" }), "component"),
        (
            json!({ "component": "settings.city", "method": "" }),
            "method",
        ),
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
            .body(r#"{ "component": "settings", "method": "submit", "state": { "name": "x" }, }"#)
            .await
            .assert_bad_request();
    }
}

#[laravel::test]
async fn a_method_request_over_its_size_value_or_depth_limit_fails() {
    let app = app();
    let too_large = |response: TestResponse| {
        response
            .assert_status(413)
            .assert_json_path("message", "The POST data is too large.");
    };
    let nested = |depth: usize| (1..depth).fold(json!("x"), |value, _| json!([value]));
    let values = |count: usize| -> Value {
        (0..count)
            .map(|index| (format!("v{index}"), json!("")))
            .collect()
    };
    let body = |state: Value, old: Value, arguments: Value| json!({ "component": "settings", "method": "afterStateUpdated", "state": state, "old": old, "arguments": arguments });

    // Within the limits: 1,000 values in the body, its own five members, `component` to
    // `arguments`, among them, each list and object counting as one besides what it holds, and
    // 64 levels, the body's object and each list or object inside it opening one.
    app.post(METHODS)
        .json(body(values(995), json!({}), json!({})))
        .await
        .assert_ok();
    app.post(METHODS)
        .json(body(json!({ "deep": nested(63) }), json!({}), json!({})))
        .await
        .assert_ok();

    too_large(
        app.post(METHODS)
            .json(body(values(994), json!({ "a": "" }), json!({ "b": "" })))
            .await,
    );
    let mut updated = body(values(994), json!({}), json!({}));
    updated["updated"] = json!(["name"]);
    too_large(app.post(METHODS).json(updated).await);
    let mut unknown = body(values(995), json!({}), json!({}));
    unknown["extra"] = json!(null);
    too_large(app.post(METHODS).json(unknown).await);
    app.post(METHODS)
        .json(body(json!({}), json!({}), json!({ "deep": nested(64) })))
        .await
        .assert_bad_request()
        .assert_json_path(
            "message",
            "The request body is nested more than 64 levels deep.",
        );
    too_large(
        app.post(METHODS)
            .json(body(
                json!({ "big": "x".repeat(512 * 1024) }),
                json!({}),
                json!({}),
            ))
            .await,
    );
}

#[laravel::test]
async fn a_method_requests_value_limit_follows_server_max_input_vars() {
    let app =
        common::configure([Panel::new("admin")
            .pages([Page::new("settings")
                .content([Form::new("settings").schema([TextInput::new("name")])])])])
        .with_env("SERVER_MAX_INPUT_VARS", "8")
        .create();
    let body = |updated: Value| json!({ "component": "settings", "method": "afterStateUpdated", "state": { "name": "x" }, "updated": updated });

    // The body's four members, `name` and the changes count.
    app.post(METHODS)
        .json(body(json!(["name", "name", "name"])))
        .await
        .assert_ok();
    app.post(METHODS)
        .json(body(json!(["name", "name", "name", "name"])))
        .await
        .assert_status(413);
}

#[laravel::test]
async fn a_component_or_method_name_over_1024_bytes_is_invalid_and_a_long_key_stays_cheap() {
    let app = app();

    for (field, component, method) in [
        (
            "component",
            format!("settings.{}", "a".repeat(1024)),
            "search".to_owned(),
        ),
        ("method", "settings.city".to_owned(), "m".repeat(1025)),
    ] {
        app.post(METHODS)
            .json(json!({ "component": component, "method": method }))
            .await
            .assert_status(422)
            .assert_invalid(&[field]);
    }

    // A key of 1,024 bytes made of `.`s is found or not in one pass over the forms.
    app.post(METHODS)
        .json(json!({ "component": ".".repeat(1024), "method": "search" }))
        .await
        .assert_not_found();
}

#[laravel::test]
async fn after_state_updated_sends_only_the_enabled_fields_it_changed() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "locked": "kept" })) })
            .schema((
                TextInput::new("title").after_state_updated(|context: Context| async move {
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
                TextInput::new("slug"),
                Select::new("owner_id").options([("5", "Five")]),
                TextInput::new("locked")
                    .disabled(true)
                    .after_state_updated(|_| async { panic!("the hook of a disabled field ran") }),
            )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.live", Value::Null);

    // The title is unchanged, the locked field is disabled, and `is_admin` isn't a field, so only
    // the slug and the owner, as text, come back.
    app.post(METHODS)
        .json(common::update(
            "title",
            &json!({ "title": "Hello World", "slug": "", "owner_id": null, "locked": "kept" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("result", Value::Null)
        .assert_json_path("state", json!({ "slug": "hello-world", "owner_id": "5" }));

    // Nothing changed, so there's no state, but the title's change renders the form.
    let response = app
        .post(METHODS)
        .json(common::update(
            "title",
            &json!({ "title": "Hi", "slug": "hi", "owner_id": "5", "locked": "kept" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("schema.0.key", "settings.title")
        .json();
    assert!(response.get("state").is_none(), "{response}");

    // Changes reach the server through the form: fields have no `afterStateUpdated` of their own.
    for field in ["settings.title", "settings.slug"] {
        app.post(METHODS)
            .json(
                json!({ "component": field, "method": "afterStateUpdated", "updated": ["title"] }),
            )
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
        Form::new("settings").schema((
            TextInput::new("title").after_state_updated(move |context: Context| {
                runs.fetch_add(1, Ordering::SeqCst);
                async move {
                    let title = context.state().get_string("title").unwrap_or_default();
                    context.state().set("slug", title.to_lowercase());
                    Ok(())
                }
            }),
            // Sees the slug the title's hook set before it.
            TextInput::new("slug").after_state_updated(|context: Context| async move {
                let slug = context.state().get_string("slug").unwrap_or_default();
                context.state().set("path", format!("/{slug}"));
                Ok(())
            }),
            TextInput::new("path"),
            TextInput::new("locked")
                .disabled(true)
                .after_state_updated(panics),
            TextInput::new("secret")
                .hidden(true)
                .after_state_updated(panics),
            Select::new("owner")
                .searchable(true)
                .options(SelectOptions::remote(|context, search| async move {
                    if search.is_none() {
                        return Ok(Vec::new());
                    }
                    let path = context.state().get_string("path").unwrap_or_default();
                    // Dropped: a method only reads.
                    context.state().set("title", "changed");
                    Ok(vec![SelectOption::new("1", path)])
                }))
                .get_option_labels_using(|_, _| async { Ok(Vec::new()) }),
        )),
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
        .assert_json_path("schema.0.key", "settings.title");
    assert_eq!(title_runs.load(Ordering::SeqCst), 1);

    // Only the changes it sends run: the field it calls isn't one of them by itself.
    app.post(METHODS)
        .json(common::update(
            "slug",
            &json!({ "title": "Hi", "slug": "typed", "path": "", "locked": "", "secret": "", "owner": null }),
        ))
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

fn addressed_app(submitted: &Submitted) -> Application {
    common::form_app(
        submitted.form().schema((
            // A key nests keys, and a state path nests state, each on its own.
            Section::new("Billing")
                .key("billing")
                .state_path("address")
                .schema([TextInput::new("city").required(true).after_state_updated(
                    |context: Context| async move {
                        let city = context
                            .state()
                            .get_string("address.city")
                            .unwrap_or_default();
                        context
                            .state()
                            .set("address.postcode", format!("{}1", &city[..1]));
                        Ok(())
                    },
                )]),
            Section::new("Contact").state_path("contact").schema([
                TextInput::new("email").required(true),
                TextInput::new("address.postcode").key("postcode"),
            ]),
            TextInput::new("address.postcode"),
        )),
    )
}

#[laravel::test]
async fn keys_and_state_paths_nest_and_submit_runs_hooks_validates_and_saves_in_one_request() {
    let submitted = Submitted::default();
    let app = addressed_app(&submitted);

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.key", "settings")
        .equals("page.schema.0.schema.0.key", "settings.billing")
        .equals(
            "page.schema.0.schema.0.schema.0.key",
            "settings.billing.city",
        )
        .equals("page.schema.0.schema.0.schema.0.props.name", "address.city")
        // A section without a key adds nothing to the keys inside it.
        .equals("page.schema.0.schema.1.schema.0.key", "settings.email")
        .equals(
            "page.schema.0.schema.1.schema.0.props.name",
            "contact.email",
        )
        // `key()` replaces the name in the key, not in the state path.
        .equals("page.schema.0.schema.1.schema.1.key", "settings.postcode")
        .equals(
            "page.schema.0.schema.1.schema.1.props.name",
            "contact.address.postcode",
        )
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
    let empty = json!({ "address.city": "", "contact.email": "", "contact.address.postcode": "", "address.postcode": "" });
    app.post(METHODS)
        .json(common::update(
            "address.city",
            &common::holding(empty.clone(), json!({ "address.city": "Leeds" })),
        ))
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
    assert!(response.get("submitted").is_none(), "{response}");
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
    assert_eq!(
        response["submitted"]["schema"][0]["key"],
        "settings.billing"
    );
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
            Form::new("settings")
                .submit_using(move |_, _: Value| async move { Err::<(), _>(error()) })
                .schema([TextInput::new("name")]),
        )
    };

    let response = app(|| {
        InvalidInput::new()
            .with("name", "The name is taken.")
            .into()
    })
    .post(METHODS)
    .json(common::submit(json!({ "name": "Dan" })))
    .await
    .assert_ok()
    .json();
    assert_eq!(response["errors"], json!({ "name": "The name is taken." }));
    assert!(response.get("submitted").is_none(), "{response}");

    app(|| laravel::abort(409))
        .post(METHODS)
        .json(common::submit(json!({ "name": "Dan" })))
        .await
        .assert_status(409);
}

#[laravel::test]
async fn a_render_failure_after_a_submit_is_reported_without_returning_the_pending_changes() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([TextInput::new("name")
            .after_state_updated(|context: Context| async move {
                context.set("name", "Changed");
                Ok(())
            })
            .placeholder(|_: Context| async {
                Err::<String, _>(io::Error::other("private render failure").into())
            })]),
    );

    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "submit", "state": { "name": "Original" }, "updated": ["name"] }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "result": null, "savedWithoutReload": true }))
        .assert_reported::<io::Error>();
    assert_eq!(submitted.get(), Some(json!({ "name": "Changed" })));
}

#[laravel::test]
async fn a_failed_reload_without_a_write_does_not_claim_the_form_was_saved() {
    common::form_app(
        Form::new("settings").fill_using(|_| async { Err::<Value, _>(laravel::abort(403)) }),
    )
    .post(METHODS)
    .json(common::submit(json!({})))
    .await
    .assert_status(403);
}

#[laravel::test]
async fn fields_that_share_a_state_path_act_as_the_one_that_shows() {
    let submitted = Submitted::default();
    let hooks = Arc::new(Mutex::new(Vec::<&str>::new()));
    let price = |key: &'static str, plan: &'static str| {
        let hooks = hooks.clone();

        TextInput::new("price")
            .key(key)
            .visible(move |context: Context| async move {
                Ok(context.state().get_string("plan").as_deref() == Some(plan))
            })
            .partially_render_after_state_updated(true)
            .after_state_updated(move |context: Context| {
                hooks.lock().expect("lock").push(plan);
                context.state().set("note", plan);
                async { Ok(()) }
            })
    };
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "plan": "free", "price": "0" })) })
            .schema((
                Select::new("plan").options([("free", "Free"), ("paid", "Paid")]),
                // The free plan shows its price, which the user can't change.
                price("free_price", "free").disabled(true),
                price("paid_price", "paid").required(true),
                TextInput::new("note"),
            )),
    );

    // On the paid plan, the price the user typed is kept, and only the shown field's hook runs,
    // but each field at the path renders.
    let response = app
        .post(METHODS)
        .json(common::update(
            "price",
            &json!({ "plan": "paid", "price": "30" }),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["state"], json!({ "note": "paid" }));
    let keys = common::rendered_keys(&response);
    assert_eq!(keys, ["settings.free_price", "settings.paid_price"]);

    app.post(METHODS)
        .json(common::submit(json!({ "plan": "paid", "price": "30" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get().expect("submitted")["price"], "30");
    assert_eq!(*hooks.lock().expect("lock"), ["paid"]);

    // On the free plan, the shown field is disabled, so the price keeps its initial value.
    let response = app
        .post(METHODS)
        .json(common::submit(json!({ "plan": "free", "price": "30" })))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["submitted"]["state"]["price"], "0");
    assert!(submitted.get().expect("submitted").get("price").is_none());
}

#[laravel::test]
async fn a_hook_that_hides_another_field_at_its_state_path_skips_that_fields_hook() {
    let hooks = Arc::new(Mutex::new(Vec::<&str>::new()));
    let hook = |name: &'static str, plan: Option<&'static str>| {
        let hooks = hooks.clone();

        move |context: Context| {
            hooks.lock().expect("lock").push(name);

            if let Some(plan) = plan {
                context.state().set("plan", plan);
            }

            async { Ok(()) }
        }
    };
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("plan"),
            TextInput::new("price")
                .key("first")
                .disabled(|_| async { Ok(false) })
                .after_state_updated(hook("first", Some("free"))),
            TextInput::new("price")
                .key("second")
                .visible(|context: Context| async move {
                    Ok(context.state().get_string("plan").as_deref() == Some("paid"))
                })
                .after_state_updated(hook("second", None)),
        )),
    );

    let response = app
        .post(METHODS)
        .json(common::update(
            "price",
            &json!({ "plan": "paid", "price": "30" }),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["state"]["plan"], "free");
    assert_eq!(*hooks.lock().expect("lock"), ["first"]);
}
