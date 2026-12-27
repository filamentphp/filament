use std::fmt;
use std::future::Future;
use std::sync::Arc;

use super::CallbackFuture;
use crate::Context;

type HookFn = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;

/// A field's `after_state_updated()` hooks, in the order they were added. They run when the
/// browser sends the user's change to the field: at once for a live field, otherwise with a live
/// field's change or before the form submits.
#[doc(hidden)]
#[derive(Clone)]
pub struct AfterStateUpdated(Arc<Vec<HookFn>>);

impl AfterStateUpdated {
    /// A hook that changes values through [`Context::state`](crate::Context::state).
    #[doc(hidden)]
    pub fn new<F, Fut>(hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        Self(Arc::new(vec![Arc::new(move |context| {
            Box::pin(hook(context))
        })]))
    }

    /// Adds `hook` to the hooks in `hooks`, after them.
    #[doc(hidden)]
    #[must_use]
    pub fn add(hooks: Option<Self>, hook: Self) -> Option<Self> {
        Some(match hooks {
            Some(Self(hooks)) => Self(Arc::new(
                hooks.iter().chain(hook.0.iter()).cloned().collect(),
            )),
            None => hook,
        })
    }

    /// Replacing a setting keeps its hook in order and doesn't restore a cleared hook.
    pub(super) fn replace(&mut self, previous: &Self, hook: &Self) {
        if let Some(index) = self
            .0
            .iter()
            .position(|item| Arc::ptr_eq(item, &previous.0[0]))
        {
            Arc::make_mut(&mut self.0)[index] = Arc::clone(&hook.0[0]);
        }
    }

    pub(crate) fn run(&self, context: Context) -> CallbackFuture<()> {
        let hooks = Arc::clone(&self.0);

        Box::pin(async move {
            for hook in hooks.iter() {
                hook(context.clone()).await?;
            }

            Ok(())
        })
    }
}

impl fmt::Debug for AfterStateUpdated {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("AfterStateUpdated")
            .finish_non_exhaustive()
    }
}
