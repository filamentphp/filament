use std::collections::BTreeMap;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use serde_json::Value;

use super::CallbackFuture;
use crate::Context;
use crate::schema::Method;

type HookFn = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;

/// A field's `after_state_updated()` hook, which its React component calls as the
/// `afterStateUpdated` method each time the user changes the field.
#[derive(Clone)]
pub(crate) struct AfterStateUpdated(HookFn);

impl AfterStateUpdated {
    /// A hook that changes values through [`Context::state`](crate::Context::state).
    pub(crate) fn new<F, Fut>(hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        Self(Arc::new(move |context| Box::pin(hook(context))))
    }

    /// The `afterStateUpdated` method of a field with `hook`, or nothing without one.
    pub(crate) fn methods(hook: Option<&Self>) -> BTreeMap<String, Method> {
        hook.into_iter()
            .map(|hook| {
                let hook = Arc::clone(&hook.0);
                let method = Method(Arc::new(move |context, _| {
                    let future = hook(context);
                    Box::pin(async move {
                        future.await?;
                        Ok(Value::Null)
                    })
                }));

                ("afterStateUpdated".to_owned(), method)
            })
            .collect()
    }
}

impl fmt::Debug for AfterStateUpdated {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("AfterStateUpdated").finish_non_exhaustive()
    }
}
