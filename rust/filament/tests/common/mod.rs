//! A test app that registers the panels each test builds, with Inertia middleware whose root view
//! shows the panel's view data. It has no `TrimStrings` or `ConvertEmptyStringsToNull`, so the
//! tests show what Filament does with blank and empty text itself. Each test gets a fresh copy of the
//! database `DATABASE_URL` names, or an in-memory SQLite database when it's unset.

#![allow(dead_code, reason = "each test file uses some of these helpers")]

use std::sync::{Arc, Mutex};

use filament::forms::Form;
use filament::{Page, Panel};
use laravel::Application;
use laravel::foundation::ApplicationBuilder;
use laravel::http::middleware::{ConvertEmptyStringsToNull, TrimStrings};
use laravel::inertia::{self, RootPage};
use laravel::testing::TestResponse;
use laravel::view::Html;
use serde_json::Value;

struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    fn root_view(&self, page: &RootPage<'_>) -> laravel::Result<Html> {
        let view_data =
            serde_json::to_string(page.view_data()).map_err(|error| laravel::Error::msg(error.to_string()))?;

        Ok(Html::raw(format!(
            "<!DOCTYPE html><html><head><template id=\"view-data\">{view_data}</template></head><body>{}</body></html>",
            page.body()
        )))
    }
}

/// An app that serves `panels`.
pub fn configure(panels: impl IntoIterator<Item = Panel> + 'static) -> ApplicationBuilder {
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
            std::env::var("DATABASE_URL").unwrap_or_else(|_| "sqlite::memory:".to_owned()),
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
        .refresh_database()
}

/// An app that serves `panels`. Its first request boots it.
pub fn app(panels: impl IntoIterator<Item = Panel> + 'static) -> Application {
    configure(panels).create()
}

/// The view data that a first visit's root view received.
pub fn view_data(response: &TestResponse) -> Value {
    let text = response.text();
    let start = text.find("<template id=\"view-data\">").expect("view data") + "<template id=\"view-data\">".len();
    let end = start + text[start..].find("</template>").expect("view data end");

    serde_json::from_str(&text[start..end]).expect("view data is JSON")
}

/// The page that [`form_app`] serves its form on.
pub const PAGE: &str = "/admin/settings";

/// The route that submits [`form_app`]'s form.
pub const FORM: &str = "/admin/settings/forms/settings";

/// The route that loads the options of [`form_app`]'s selects.
pub const OPTIONS: &str = "/admin/settings/forms/settings/options";

/// An app with one panel page that holds `form`, whose key should be `settings`.
pub fn form_app(form: Form) -> Application {
    app([Panel::make("admin").pages([Page::make("settings").schema([form])])])
}

/// The values that the last valid submission passed to the submit handler.
#[derive(Clone, Default)]
pub struct Submitted(Arc<Mutex<Option<Value>>>);

impl Submitted {
    /// A form named `settings` that records its submissions here.
    pub fn form(&self) -> Form {
        let submitted = self.clone();

        Form::make("settings").submit(move |_, values: Value| {
            *submitted.0.lock().expect("lock") = Some(values);
            async { Ok(()) }
        })
    }

    pub fn get(&self) -> Option<Value> {
        self.0.lock().expect("lock").clone()
    }
}
