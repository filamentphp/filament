use std::sync::Arc;

use laravel::http::Request;
use serde_json::{Map, Value};

use crate::forms::FormState;

/// What a callback runs with, such as a select's `options_using()`: the request, and the values
/// of the form around the component. Callbacks take it as their only argument besides their own
/// input, so Filament can add to it without changing their signatures.
///
/// Read the logged-in user from the request to authorize or scope what the callback returns:
///
/// ```no_run
/// # use filament::Context;
/// # use filament::forms::{Select, SelectOption};
/// # use laravel::OrAbort;
/// # fn example<User: laravel::auth::Authenticatable>() -> Select {
/// Select::make("project").options_using(|context: Context| async move {
///     let _user = context.request().user::<User>().await?.or_abort(403)?;
///     let _team = context.state().get_str("team");
///     // Query the projects of this team that this user may choose...
///     Ok(vec![SelectOption::new("1", "Filament")])
/// })
/// # }
/// ```
#[derive(Clone, Debug)]
pub struct Context {
    request: Arc<Request>,
    state: FormState,
    old: Value,
}

impl Context {
    pub(crate) fn new(request: Request) -> Self {
        Self {
            request: Arc::new(request),
            state: FormState::default(),
            old: Value::Null,
        }
    }

    /// The same request with its own copy of `values` as the form's state.
    pub(crate) fn with_state(&self, values: Map<String, Value>) -> Self {
        Self {
            request: Arc::clone(&self.request),
            state: FormState::new(values),
            old: Value::Null,
        }
    }

    /// The same request and state, for the `after_state_updated()` hook of a field whose value
    /// was `old` before the change.
    pub(crate) fn with_old(&self, old: Value) -> Self {
        Self { old, ..self.clone() }
    }

    /// The current request.
    #[must_use]
    pub fn request(&self) -> &Request {
        &self.request
    }

    /// The values of the form around the component, which are empty outside a form. They come
    /// from the browser unvalidated, so authorize with [`Context::request`] before querying with
    /// them.
    #[must_use]
    pub fn state(&self) -> &FormState {
        &self.state
    }

    /// In an `after_state_updated()` hook, the field's value before the change: the value the
    /// server last saw, or `null` when the browser didn't send one. Elsewhere it's `null`. Like
    /// the state, it comes from the browser, so use it to compare values, such as to keep a slug
    /// the user edited, and not to authorize anything.
    ///
    /// ```no_run
    /// # use filament::Context;
    /// # use filament::forms::TextInput;
    /// TextInput::make("title").after_state_updated(|context: Context| async move {
    ///     let slug = |title: Option<String>| title.unwrap_or_default().to_lowercase().replace(' ', "-");
    ///     let state = context.state();
    ///
    ///     // Only a slug that still follows the old title follows the new one.
    ///     if state.get_str("slug").unwrap_or_default() == slug(context.old().as_str().map(String::from)) {
    ///         state.set("slug", slug(state.get_str("title")));
    ///     }
    ///
    ///     Ok(())
    /// });
    /// ```
    #[must_use]
    pub fn old(&self) -> &Value {
        &self.old
    }
}
