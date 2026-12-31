//! A test app that registers the panels each test builds, with Inertia middleware whose root view
//! shows the panel's view data. It has no `TrimStrings` or `ConvertEmptyStringsToNull`, so the
//! tests show what Filament does with blank and empty text itself. Each test gets a fresh copy of the
//! database `DATABASE_URL` names, or an in-memory SQLite database when it's unset.

#![allow(dead_code, reason = "each test file uses some of these helpers")]

use std::env;
use std::fmt::Write as _;
use std::sync::{Arc, Mutex};

use filament::forms::{Form, SelectOption};
use filament::{Context, Page, Panel, Schema};
use laravel::Application;
use laravel::foundation::ApplicationBuilder;
use laravel::http::middleware::{ConvertEmptyStringsToNull, TrimStrings};
use laravel::http::{Next, Request, Response, middleware};
use laravel::inertia::{self, RootPage};
use laravel::lang;
use laravel::testing::{MakesHttpRequests, TestResponse};
use laravel::view::Html;
use serde_json::{Value, json};

pub struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    fn root_view(&self, page: &RootPage<'_>) -> laravel::Result<Html> {
        let view_data = serde_json::to_string(page.view_data())
            .map_err(|error| laravel::Error::msg(error.to_string()))?;

        Ok(Html::raw(format!(
            "<!DOCTYPE html><html><head><template id=\"view-data\">{view_data}</template></head><body>{}</body></html>",
            page.body()
        )))
    }
}

/// An app that serves `panels`.
pub fn configure(panels: impl IntoIterator<Item = Panel> + 'static) -> ApplicationBuilder {
    without_test_transaction(panels).refresh_database()
}

pub fn without_test_transaction(
    panels: impl IntoIterator<Item = Panel> + 'static,
) -> ApplicationBuilder {
    Application::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("APP_DEBUG", "true"),
            ("CACHE_STORE", "memory"),
            ("INERTIA_SSR", "false"),
            ("SESSION_DRIVER", "memory"),
        ])
        .with_env(
            "DATABASE_URL",
            env::var("DATABASE_URL").unwrap_or_else(|_| "sqlite::memory:".to_owned()),
        )
        .with_providers(|providers| {
            for panel in panels {
                providers.add(panel);
            }
        })
        .with_middleware(|middleware, _| {
            middleware.remove::<TrimStrings>();
            middleware.remove::<ConvertEmptyStringsToNull>();
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
}

/// An app that serves `panels`. Its first request boots it.
pub fn app(panels: impl IntoIterator<Item = Panel> + 'static) -> Application {
    configure(panels).create()
}

#[middleware]
pub async fn request_locale(request: Request, next: Next) -> laravel::Result<Response> {
    if let Some(locale) = request.header("X-Locale") {
        lang::set_locale(locale);
    }
    Ok(next.run(request).await)
}

/// The view data that a first visit's root view received.
pub fn view_data(response: &TestResponse) -> Value {
    let text = response.text();
    let start = text.find("<template id=\"view-data\">").expect("view data")
        + "<template id=\"view-data\">".len();
    let end = start + text[start..].find("</template>").expect("view data end");

    serde_json::from_str(&text[start..end]).expect("view data is JSON")
}

/// Visits `path` with `session`'s cookies and returns the popups the page delivers, without their
/// generated IDs. The visit takes them from the session, so the next call sees only newer ones.
pub async fn popups(app: &Application, session: &TestResponse, path: &str) -> Value {
    let page = app
        .get(path)
        .header("x-inertia", "true")
        .with_cookies_from(session)
        .await;
    page.assert_ok();
    let mut popups = page.json()["flash"]["filamentNotifications"].take();
    for popup in popups.as_array_mut().into_iter().flatten() {
        popup.as_object_mut().expect("popup").remove("id");
    }
    popups
}

/// Like [`popups`], as `status: title` lines.
pub async fn notified(app: &Application, session: &TestResponse, path: &str) -> Vec<String> {
    popups(app, session, path)
        .await
        .as_array()
        .into_iter()
        .flatten()
        .map(|popup| {
            let text = |key: &str| popup[key].as_str().unwrap_or_default().to_owned();
            format!("{}: {}", text("status"), text("title"))
        })
        .collect()
}

/// The page that [`form_app`] serves its form on.
pub const PAGE: &str = "/admin/settings";

/// The route that runs the methods of the components on [`form_app`]'s page.
pub const METHODS: &str = PAGE;

/// An app with one panel page that holds `form`, whose key should be `settings`.
pub fn form_app(form: Form) -> Application {
    app([Panel::new("admin").pages([Page::new("settings").content([form])])])
}

/// Renders the entries on a panel page and returns its schema.
pub async fn render_entries(entries: impl Into<Schema>) -> Value {
    let page = Page::new("settings").content(entries);
    app([Panel::new("admin").pages([page])])
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["schema"]
        .take()
}

/// The values that the last valid submission passed to the submit handler.
#[derive(Clone, Default)]
pub struct Submitted(Arc<Mutex<Option<Value>>>);

impl Submitted {
    /// A form named `settings` that records its submissions here.
    pub fn form(&self) -> Form {
        let submitted = self.clone();

        Form::new("settings").submit_using(move |_, values: Value| {
            *submitted.0.lock().expect("lock") = Some(values);
            async { Ok(()) }
        })
    }

    pub fn get(&self) -> Option<Value> {
        self.0.lock().expect("lock").clone()
    }
}

/// The body of a request that submits the form `form`, such as `settings`, with `state`.
#[expect(
    clippy::needless_pass_by_value,
    reason = "tests pass `json!()` values straight in"
)]
pub fn submit_to(form: &str, state: Value) -> Value {
    json!({ "component": form, "method": "submit", "state": state })
}

/// The body of a request that submits [`form_app`]'s form with `state`.
pub fn submit(state: Value) -> Value {
    submit_to("settings", state)
}

/// The body of a request that sends [`form_app`]'s form the change to the field at the state
/// path `name`, with `state`.
pub fn update(name: &str, state: &Value) -> Value {
    json!({ "component": "settings", "method": "afterStateUpdated", "state": state, "updated": [name] })
}

/// The body of a request that calls `method` on the component at `component` with the form's
/// state `state`.
#[expect(
    clippy::needless_pass_by_value,
    reason = "tests pass `json!()` values straight in"
)]
pub fn call(component: &str, method: &str, arguments: Value, state: Value) -> Value {
    json!({ "component": component, "method": method, "arguments": arguments, "state": state })
}

/// The keys of a rendered inbox item's actions, relative to the item, in order.
pub fn inbox_actions(item: &Value) -> Vec<String> {
    let prefix = format!("{}.", item["key"].as_str().unwrap());
    item["schema"]
        .as_array()
        .into_iter()
        .flatten()
        .map(|action| {
            let key = action["key"].as_str().unwrap();
            key.strip_prefix(&prefix).unwrap().to_owned()
        })
        .collect()
}

/// The body of a request that submits the form in the modal of the action at `component`.
pub fn submit_modal(component: &str, state: Value) -> Value {
    let request = call("form", "submit", json!({}), state);
    let arguments = json!({"surface": "modal", "key": "modal", "mount": {}, "request": request});
    call(component, "applySurface", arguments, json!({}))
}

pub fn record_action_component(table: &str, key: &str, action: &str) -> String {
    let mut component = format!("{table}.recordActions-");
    for byte in key.bytes() {
        write!(component, "{byte:02x}").unwrap();
    }
    format!("{component}.{action}")
}

/// Assertions on the response of a form's `submit` method.
pub trait Submission {
    /// Asserts that the submission succeeded, with no validation errors.
    fn assert_submitted(&self) -> &Self;
    /// Asserts that the fields at these state paths have validation errors.
    fn assert_errors(&self, fields: &[&str]) -> &Self;
    /// Asserts that the fields at these state paths have no validation errors.
    fn assert_no_errors(&self, fields: &[&str]) -> &Self;
}

impl Submission for TestResponse {
    fn assert_submitted(&self) -> &Self {
        let body = self.assert_ok().json();
        assert!(
            body.get("errors").is_none() && body.get("submitted").is_some(),
            "the submission returned no `submitted`: {body}"
        );
        self
    }

    fn assert_errors(&self, fields: &[&str]) -> &Self {
        let body = self.assert_ok().json();

        for field in fields {
            assert!(
                body["errors"].get(field).is_some(),
                "\"{field}\" has no error: {body}"
            );
        }

        self
    }

    fn assert_no_errors(&self, fields: &[&str]) -> &Self {
        let body = self.json();

        for field in fields {
            assert!(
                body["errors"].get(field).is_none(),
                "\"{field}\" has an error: {body}"
            );
        }

        self
    }
}

/// `state` with the values in `all` that it doesn't have, as the browser sends every field it
/// holds.
pub fn holding(all: Value, state: Value) -> Value {
    let (Value::Object(mut all), Value::Object(state)) = (all, state) else {
        panic!("both are objects");
    };
    all.extend(state);
    Value::Object(all)
}

/// The keys of the nodes that `response`, a method's response body, rendered again.
pub fn rendered_keys(response: &Value) -> Vec<&String> {
    response["nodes"]
        .as_object()
        .expect("the response rendered nodes")
        .keys()
        .collect()
}

/// The cities of the country chosen in the form's state.
pub fn cities(context: &Context) -> Vec<SelectOption> {
    match context.state().get_string("country").as_deref() {
        Some("fr") => vec![SelectOption::new("paris", "Paris")],
        Some("us") => vec![SelectOption::new("nyc", "New York")],
        _ => Vec::new(),
    }
}
