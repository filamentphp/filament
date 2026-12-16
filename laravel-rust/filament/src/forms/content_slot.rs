use std::fmt;
use std::future::Future;
use std::marker::PhantomData;

use crate::props::Prop;
use crate::schemas::{Component, SchemaContent};
use crate::{Context, Schema};

/// A field or section slot accepts text, a component, a list of either or a [`Schema`].
/// Text becomes a [`Text`](crate::schemas::Text). A closure receives the owner's [`Context`] and returns
/// `String`, `Vec<Component>` or `Schema`. `Kind` is inferred.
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

impl<Callback, CallbackFuture> From<Callback> for ContentSlot<(CallbackFuture, Vec<Component>)>
where
    Callback: Fn(Context) -> CallbackFuture + Send + Sync + 'static,
    CallbackFuture: Future<Output = laravel::Result<Vec<Component>>> + Send + 'static,
{
    fn from(callback: Callback) -> Self {
        Self::new(Prop::from(move |context| {
            let future = callback(context);
            async move { future.await.map(Schema::new) }
        }))
    }
}

impl<Callback, CallbackFuture> From<Callback> for ContentSlot<(CallbackFuture, Schema)>
where
    Callback: Fn(Context) -> CallbackFuture + Send + Sync + 'static,
    CallbackFuture: Future<Output = laravel::Result<Schema>> + Send + 'static,
{
    fn from(callback: Callback) -> Self {
        Self::new(Prop::from(callback))
    }
}

impl<Callback, CallbackFuture> From<Callback> for ContentSlot<(CallbackFuture, String)>
where
    Callback: Fn(Context) -> CallbackFuture + Send + Sync + 'static,
    CallbackFuture: Future<Output = laravel::Result<String>> + Send + 'static,
{
    fn from(callback: Callback) -> Self {
        Self::new(Prop::from(move |context| {
            let future = callback(context);
            async move { future.await.map(|text| SchemaContent::from(text).0) }
        }))
    }
}
