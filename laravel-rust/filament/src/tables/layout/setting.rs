use serde_json::Value;

use super::Attributes;
use crate::Context;
use crate::props::Prop;
use crate::resources::Record;
use crate::schemas::Breakpoint;

/// A fixed setting or an async callback taking context, optionally followed by the projected
/// record. Visibility callbacks also run with `None` for table-wide controls.
pub trait IntoLayoutSetting<T, R, Kind> {
    #[doc(hidden)]
    fn into_layout_setting(self) -> Prop<T>;
}

impl<T: Clone + Send + 'static, R, V: Into<T>> IntoLayoutSetting<T, R, ()> for V {
    fn into_layout_setting(self) -> Prop<T> {
        Prop::fixed(self.into())
    }
}

impl<T, R> IntoLayoutSetting<T, R, Prop<T>> for Prop<T> {
    fn into_layout_setting(self) -> Prop<T> {
        self
    }
}

impl<R> IntoLayoutSetting<Option<String>, R, String> for &str {
    fn into_layout_setting(self) -> Prop<Option<String>> {
        Prop::fixed(Some(self.to_owned()))
    }
}

impl<R> IntoLayoutSetting<Option<Breakpoint>, R, Prop<Breakpoint>> for Prop<Breakpoint> {
    fn into_layout_setting(self) -> Prop<Option<Breakpoint>> {
        self.optional()
    }
}

impl<R, K: Into<String>, V: Into<Value>, const N: usize>
    IntoLayoutSetting<Attributes, R, Attributes> for [(K, V); N]
{
    fn into_layout_setting(self) -> Prop<Attributes> {
        self.into()
    }
}

impl<R> IntoLayoutSetting<Attributes, R, Attributes> for Value {
    fn into_layout_setting(self) -> Prop<Attributes> {
        self.into()
    }
}

impl<T, R, F, Fut, V> IntoLayoutSetting<T, R, (Fut,)> for F
where
    T: Clone + Send + 'static,
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<V>> + Send + 'static,
    V: Into<T>,
{
    fn into_layout_setting(self) -> Prop<T> {
        Prop::from(move |context| {
            let value = self(context);
            async move { value.await.map(Into::into) }
        })
    }
}

impl<T, F, Fut, V> IntoLayoutSetting<T, Record<String>, (Fut, V)> for F
where
    T: Clone + Send + 'static,
    F: Fn(Context, Record<String>) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<V>> + Send + 'static,
    V: Into<T>,
{
    fn into_layout_setting(self) -> Prop<T> {
        Prop::from(move |context: Context| {
            // A table heading has no record.
            let value = context
                .layout_row
                .as_ref()
                .map(|row| row.record.as_ref().clone())
                .map(|record| self(context, record));
            async move {
                match value {
                    Some(value) => value.await.map(Into::into),
                    None => Err(laravel::Error::msg(
                        "a column heading setting cannot take a record",
                    )),
                }
            }
        })
    }
}

impl<T, F, Fut, V> IntoLayoutSetting<T, Option<Record<String>>, (Fut, V)> for F
where
    T: Clone + Send + 'static,
    F: Fn(Context, Option<Record<String>>) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<V>> + Send + 'static,
    V: Into<T>,
{
    fn into_layout_setting(self) -> Prop<T> {
        Prop::from(move |context: Context| {
            let record = context
                .layout_row
                .as_ref()
                .map(|row| row.record.as_ref().clone());
            let value = self(context, record);
            async move { value.await.map(Into::into) }
        })
    }
}
