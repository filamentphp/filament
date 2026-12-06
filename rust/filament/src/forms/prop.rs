use std::fmt;
use std::future::Future;
use std::sync::Arc;

use super::{CallbackFuture, FormState};
use crate::Context;

type UsingFn<T> = Arc<dyn Fn(Context) -> CallbackFuture<T> + Send + Sync>;

/// A setting of a component: a fixed value, or a callback that works it out from the
/// [`Context`] each time the component renders, such as a label that reads another field.
pub(crate) enum Prop<T> {
    Value(T),
    Using(UsingFn<T>),
}

impl<T: Clone + Send + 'static> Prop<T> {
    pub(crate) fn using<F, Fut>(callback: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    {
        Self::Using(Arc::new(move |context| Box::pin(callback(context))))
    }

    /// A callback whose result `map` converts, such as an empty text to `None`.
    pub(crate) fn using_map<U, F, Fut>(callback: F, map: fn(U) -> T) -> Self
    where
        U: 'static,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<U>> + Send + 'static,
    {
        Self::Using(Arc::new(move |context| {
            let future = callback(context);
            Box::pin(async move { future.await.map(map) })
        }))
    }

    /// The value for `state`. A callback gets its own copy of the state.
    pub(crate) async fn resolve(&self, context: &Context, state: &FormState) -> laravel::Result<T> {
        match self {
            Prop::Value(value) => Ok(value.clone()),
            Prop::Using(callback) => callback(context.with_state(state.snapshot())).await,
        }
    }
}

impl<T: Clone> Clone for Prop<T> {
    fn clone(&self) -> Self {
        match self {
            Prop::Value(value) => Prop::Value(value.clone()),
            Prop::Using(callback) => Prop::Using(Arc::clone(callback)),
        }
    }
}

impl<T: fmt::Debug> fmt::Debug for Prop<T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Prop::Value(value) => value.fmt(formatter),
            Prop::Using(_) => formatter.write_str("<callback>"),
        }
    }
}
