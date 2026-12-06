use std::fmt;
use std::future::Future;
use std::sync::Arc;

use super::{CallbackFuture, FormState};
use crate::Context;

type UsingFn<T> = Arc<dyn Fn(Context) -> CallbackFuture<T> + Send + Sync>;

/// A setting of a component: a fixed value, or a callback that works it out from the
/// [`Context`] each time the component renders, such as a label that reads another field.
/// Custom fields keep their settings in one, so they have `_using` twins like Filament's own:
///
/// ```no_run
/// # use filament::Context;
/// # use filament::forms::Prop;
/// let stars: Prop<u8> = Prop::fixed(5);
/// let stars: Prop<u8> = Prop::using(|context: Context| async move {
///     Ok(if context.get_string("plan").as_deref() == Some("pro") { 10 } else { 5 })
/// });
/// ```
pub struct Prop<T>(Inner<T>);

enum Inner<T> {
    Fixed(T),
    Using(UsingFn<T>),
}

impl<T: Clone + Send + 'static> Prop<T> {
    /// A setting that is always `value`.
    pub fn fixed(value: T) -> Self {
        Self(Inner::Fixed(value))
    }

    /// A setting that `callback` works out from the [`Context`] each time it's needed.
    pub fn using<F, Fut>(callback: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    {
        Self(Inner::Using(Arc::new(move |context| Box::pin(callback(context)))))
    }

    /// The fixed value, or `None` for a callback, such as for a field's
    /// [`Field::problems`](super::Field::problems), which run without a request.
    pub fn value(&self) -> Option<&T> {
        match &self.0 {
            Inner::Fixed(value) => Some(value),
            Inner::Using(_) => None,
        }
    }

    /// The fixed value to change, or `None` for a callback.
    pub(crate) fn value_mut(&mut self) -> Option<&mut T> {
        match &mut self.0 {
            Inner::Fixed(value) => Some(value),
            Inner::Using(_) => None,
        }
    }

    /// A callback whose result `map` converts, such as an empty text to `None`.
    pub(crate) fn using_map<U, F, Fut>(callback: F, map: fn(U) -> T) -> Self
    where
        U: 'static,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<U>> + Send + 'static,
    {
        Self(Inner::Using(Arc::new(move |context| {
            let future = callback(context);
            Box::pin(async move { future.await.map(map) })
        })))
    }

    /// The value for the request and the form's state in `context`. A callback gets its own
    /// copy of the values, so what it sets is dropped.
    ///
    /// # Errors
    ///
    /// Returns the callback's error.
    pub async fn resolve(&self, context: &Context) -> laravel::Result<T> {
        self.resolve_in(context, context.state()).await
    }

    /// The value for `state`. A callback gets its own copy of the state.
    pub(crate) async fn resolve_in(&self, context: &Context, state: &FormState) -> laravel::Result<T> {
        match &self.0 {
            Inner::Fixed(value) => Ok(value.clone()),
            Inner::Using(callback) => callback(context.with_state(state.snapshot())).await,
        }
    }
}

impl<T: Clone> Clone for Prop<T> {
    fn clone(&self) -> Self {
        Self(match &self.0 {
            Inner::Fixed(value) => Inner::Fixed(value.clone()),
            Inner::Using(callback) => Inner::Using(Arc::clone(callback)),
        })
    }
}

impl<T: fmt::Debug> fmt::Debug for Prop<T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match &self.0 {
            Inner::Fixed(value) => value.fmt(formatter),
            Inner::Using(_) => formatter.write_str("<callback>"),
        }
    }
}
