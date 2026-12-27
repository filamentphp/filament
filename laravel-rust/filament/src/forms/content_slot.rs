use std::fmt;
use std::future::Future;
use std::marker::PhantomData;

use crate::props::Prop;
use crate::schemas::SchemaContent;
use crate::{Context, Schema};

/// A field, entry, section or form slot accepts text, a component, a list of either or a [`Schema`].
/// A closure receives the owner's [`Context`] and returns any of these. `Kind` is inferred.
pub struct ContentSlot<Kind>(pub(crate) Prop<Schema>, PhantomData<fn() -> Kind>);

impl<Kind> ContentSlot<Kind> {
    fn new(schema: Prop<Schema>) -> Self {
        Self(schema, PhantomData)
    }
}

impl<Kind> fmt::Debug for ContentSlot<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_tuple("ContentSlot").field(&self.0).finish()
    }
}

impl<Kind, Components: Into<SchemaContent<Kind>>> From<Components> for ContentSlot<(Kind,)> {
    fn from(components: Components) -> Self {
        Self::new(Prop::fixed(components.into().0))
    }
}

impl<Callback, CallbackFuture, Components, Kind> From<Callback>
    for ContentSlot<(CallbackFuture, Components, Kind)>
where
    Callback: Fn(Context) -> CallbackFuture + Send + Sync + 'static,
    CallbackFuture: Future<Output = laravel::Result<Components>> + Send + 'static,
    Components: Into<SchemaContent<Kind>>,
{
    fn from(callback: Callback) -> Self {
        Self::new(Prop::from(move |context| {
            let future = callback(context);
            async move { future.await.map(|content| content.into().0) }
        }))
    }
}
