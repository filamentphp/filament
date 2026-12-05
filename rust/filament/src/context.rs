use std::sync::Arc;

use laravel::http::Request;

/// The request that a callback runs for, such as a select's `options_using()`. Read the logged-in
/// user from it to authorize or scope what the callback returns:
///
/// ```ignore
/// .options_using(|context: Context, _| async move {
///     let user: User = context.request().user().await?.ok_or_else(|| laravel::abort(403))?;
///     // ...
/// })
/// ```
#[derive(Clone)]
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
