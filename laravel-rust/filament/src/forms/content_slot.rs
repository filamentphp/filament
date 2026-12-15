use std::fmt;
use std::future::Future;
use std::marker::PhantomData;

use crate::props::Prop;
use crate::schemas::{Component, Text};
use crate::{Context, Schema};

/// What a field's content slot, such as [`above_label()`](super::TextInput::above_label),
/// holds: text, which shows as a [`Text`], a component, an array or a vector of components, a
/// [`Schema`], a closure that works one of them out from the field's [`Context`] each time the
/// form renders, returning text, `Vec<Component>` or a `Schema`, or `None`, which empties the
/// slot. `Kind` is inferred.
pub struct ContentSlot<Kind>(pub(crate) Option<Prop<Schema>>, PhantomData<fn() -> Kind>);

impl<Kind> ContentSlot<Kind> {
    fn new(schema: Option<Prop<Schema>>) -> Self {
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
        Self::new(Some(Prop::fixed(components.into())))
    }
}

impl<C: Into<Component>> From<C> for ContentSlot<Component> {
    fn from(component: C) -> Self {
        Self::new(Some(Prop::fixed(Schema::new([component]))))
    }
}

impl From<&str> for ContentSlot<String> {
    fn from(text: &str) -> Self {
        Self::new(Some(Prop::fixed(text_schema(text))))
    }
}

impl From<String> for ContentSlot<String> {
    fn from(text: String) -> Self {
        Self::new(Some(Prop::fixed(text_schema(text))))
    }
}

impl From<Option<Schema>> for ContentSlot<Option<Schema>> {
    fn from(schema: Option<Schema>) -> Self {
        Self::new(schema.map(Prop::fixed))
    }
}

impl<Callback, CallbackFuture> From<Callback> for ContentSlot<(CallbackFuture, Vec<Component>)>
where
    Callback: Fn(Context) -> CallbackFuture + Send + Sync + 'static,
    CallbackFuture: Future<Output = laravel::Result<Vec<Component>>> + Send + 'static,
{
    fn from(callback: Callback) -> Self {
        Self::new(Some(Prop::from(move |context| {
            let future = callback(context);
            async move { future.await.map(Schema::new) }
        })))
    }
}

impl<Callback, CallbackFuture> From<Callback> for ContentSlot<(CallbackFuture, Schema)>
where
    Callback: Fn(Context) -> CallbackFuture + Send + Sync + 'static,
    CallbackFuture: Future<Output = laravel::Result<Schema>> + Send + 'static,
{
    fn from(callback: Callback) -> Self {
        Self::new(Some(Prop::from(callback)))
    }
}

impl<Callback, CallbackFuture> From<Callback> for ContentSlot<(CallbackFuture, String)>
where
    Callback: Fn(Context) -> CallbackFuture + Send + Sync + 'static,
    CallbackFuture: Future<Output = laravel::Result<String>> + Send + 'static,
{
    fn from(callback: Callback) -> Self {
        Self::new(Some(Prop::from(move |context| {
            let future = callback(context);
            async move { future.await.map(text_schema) }
        })))
    }
}

fn text_schema(text: impl Into<String>) -> Schema {
    Schema::new([Text::new(text.into())])
}
