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
}

impl Context {
    pub(crate) fn new(request: Request) -> Self {
        Self {
            request: Arc::new(request),
            state: FormState::default(),
        }
    }

    /// The same request with its own copy of `values` as the form's state.
    pub(crate) fn with_state(&self, values: Map<String, Value>) -> Self {
        Self {
            request: Arc::clone(&self.request),
            state: FormState::new(values),
        }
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
}
