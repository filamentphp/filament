use std::fmt;
use std::future::Future;
use std::marker::PhantomData;

use crate::props::Prop;
use crate::schemas::{Component, ComponentSchema, Text};
use crate::{Context, Schema};

/// A field or section slot accepts text, a component, a list of either or a [`Schema`].
/// Text becomes a [`Text`]. A closure receives the owner's [`Context`] and returns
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

impl<Components: Into<Schema>> From<Components> for ContentSlot<()> {
    fn from(components: Components) -> Self {
        Self::new(Prop::fixed(components.into()))
    }
}

impl<C: Into<Component>> From<C> for ContentSlot<Component> {
    fn from(component: C) -> Self {
        Self::new(Prop::fixed(Schema::new([component])))
    }
}

impl<Item: Into<String>, const N: usize> From<[Item; N]> for ContentSlot<String> {
    fn from(items: [Item; N]) -> Self {
        Self::new(ComponentSchema::<String>::from(items).0)
    }
}

impl<Item: Into<String>> From<Vec<Item>> for ContentSlot<String> {
    fn from(items: Vec<Item>) -> Self {
        Self::new(ComponentSchema::<String>::from(items).0)
    }
}

impl From<&str> for ContentSlot<String> {
    fn from(text: &str) -> Self {
        Self::new(Prop::fixed(text_schema(text)))
    }
}

impl From<String> for ContentSlot<String> {
    fn from(text: String) -> Self {
        Self::new(Prop::fixed(text_schema(text)))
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
            async move { future.await.map(text_schema) }
        }))
    }
}

fn text_schema(text: impl Into<String>) -> Schema {
    Schema::new([Text::new(text.into())])
}
