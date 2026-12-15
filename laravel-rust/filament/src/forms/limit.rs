use std::fmt;
use std::future::Future;

use super::FormState;
use crate::Context;
use crate::props::Prop;

/// A limit on what a request may hold, such as a field's or a form's `max_items_for_processing()`: a number,
/// or a closure that works it out from the [`Context`] each time a request needs it. The closure
/// gets the request, such as to read the user's plan, but no form state, since the browser
/// sends the state and a limit on it can't trust it, so [`Context::state`] is empty. It takes no
/// [`Expression`](crate::expression::Expression), which reads the form's state:
///
/// ```compile_fail
/// use filament::expression::{state, when};
/// use filament::forms::Repeater;
///
/// Repeater::new("members")
///     .max_items_for_processing(when(state("plan").is("pro"), 10, 2));
/// ```
#[derive(Clone)]
pub struct Limit(Prop<usize>);

impl Limit {
    pub(crate) fn fixed(&self) -> Option<usize> {
        self.0.value().copied()
    }

    /// The limit for the request in `context`, which a closure gets without the form's state.
    pub(crate) async fn resolve(&self, context: &Context) -> laravel::Result<usize> {
        self.0.resolve_in(context, &FormState::default()).await
    }
}

impl From<usize> for Limit {
    fn from(limit: usize) -> Self {
        Self(Prop::fixed(limit))
    }
}

impl<F, Fut> From<F> for Limit
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<usize>> + Send + 'static,
{
    fn from(callback: F) -> Self {
        Self(Prop::from(callback))
    }
}

impl fmt::Debug for Limit {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        self.0.fmt(formatter)
    }
}
