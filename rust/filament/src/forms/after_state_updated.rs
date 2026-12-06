use std::fmt;
use std::future::Future;
use std::sync::Arc;

use serde_json::Value;

use super::CallbackFuture;
use crate::Context;
use crate::schema::Method;

type HookFn = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;

/// A field's `after_state_updated()` hook. It runs when the browser sends the user's change to
/// the field: at once for a live field, otherwise with a live field's change or before the form
/// submits.
#[doc(hidden)]
#[derive(Clone)]
pub struct AfterStateUpdated(HookFn);

impl AfterStateUpdated {
    /// A hook that changes values through [`Context::state`](crate::Context::state).
    #[doc(hidden)]
    pub fn new<F, Fut>(hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        Self(Arc::new(move |context| Box::pin(hook(context))))
    }

    /// The name of the method that sends the server a field's change: it runs the hooks of the
    /// fields changed since the last request, and renders the form again for a live field.
    pub(crate) const METHOD: &str = "afterStateUpdated";

    /// The `afterStateUpdated` method, which does nothing itself: the page runs the hooks of the
    /// changes the browser sends with it, and renders the form again.
    pub(crate) fn method() -> Method {
        Method::raw(Arc::new(|_, _| Box::pin(async { Ok(Value::Null) })), true)
    }

    pub(crate) fn run(&self, context: Context) -> CallbackFuture<()> {
        (self.0)(context)
    }
}

impl fmt::Debug for AfterStateUpdated {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("AfterStateUpdated").finish_non_exhaustive()
    }
}
