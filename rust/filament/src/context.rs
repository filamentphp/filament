use std::sync::Arc;

use laravel::http::Request;

/// The request that a callback runs for, such as a select's `options_using()`. Read the logged-in
/// user from it to authorize or scope what the callback returns:
///
/// ```no_run
/// # use filament::Context;
/// # use filament::forms::{FormState, Select, SelectOption};
/// # use laravel::OrAbort;
/// # fn example<User: laravel::auth::Authenticatable>() -> Select {
/// Select::make("project").options_using(|context: Context, _: FormState| async move {
///     let _user = context.request().user::<User>().await?.or_abort(403)?;
///     // Query the projects this user may choose...
///     Ok(vec![SelectOption::new("1", "Filament")])
/// })
/// # }
/// ```
#[derive(Clone, Debug)]
pub struct Context {
    request: Arc<Request>,
}

impl Context {
    pub(crate) fn new(request: Request) -> Self {
        Self {
            request: Arc::new(request),
        }
    }

    /// The current request.
    #[must_use]
    pub fn request(&self) -> &Request {
        &self.request
    }
}
