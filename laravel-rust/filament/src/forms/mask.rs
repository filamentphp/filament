use std::future::Future;

use serde::{Serialize, Serializer};
use serde_json::{Map, Value, json};

use crate::Context;
use crate::expression::Expression;
use crate::props::Prop;

/// A dynamic mask that the frontend registers by name, which works out the pattern from what
/// the user types. A [`TextInput`](super::TextInput) takes one in
/// [`mask()`](super::TextInput::mask).
#[derive(Clone, Debug, PartialEq)]
pub struct Mask {
    name: String,
    arguments: Map<String, Value>,
}

impl Mask {
    /// The mask the frontend registers as `name` with `registerMasks()`.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            name: name.into(),
            arguments: Map::new(),
        }
    }

    /// Groups whole digits and limits decimals to [`Self::money_precision`], 2 by default, such
    /// as `1,234.56`.
    #[must_use]
    pub fn money() -> Self {
        Self::new("money")
    }

    /// Separates decimals with `separator` in [`Self::money`], `.` by default. Unless
    /// [`Self::money_thousands_separator`] sets one, the frontend groups whole digits with `.`
    /// when it's `,`, and with `,` otherwise.
    #[must_use]
    pub fn money_decimal_separator(mut self, separator: impl Into<String>) -> Self {
        self.arguments
            .insert("decimalSeparator".to_owned(), separator.into().into());
        self
    }

    /// Groups whole digits with `separator` in [`Self::money`].
    #[must_use]
    pub fn money_thousands_separator(mut self, separator: impl Into<String>) -> Self {
        self.arguments
            .insert("thousandsSeparator".to_owned(), separator.into().into());
        self
    }

    /// Limits [`Self::money`] to this many decimals.
    #[must_use]
    pub fn money_precision(mut self, precision: usize) -> Self {
        self.arguments
            .insert("precision".to_owned(), precision.into());
        self
    }

    /// Sets the JSON values the frontend passes to the registered mask, such as
    /// `json!({ "issuer": "any" })`, replacing any earlier ones.
    ///
    /// # Panics
    ///
    /// Panics when `arguments` isn't a JSON object.
    #[must_use]
    pub fn arguments(mut self, arguments: Value) -> Self {
        let Value::Object(arguments) = arguments else {
            panic!("mask arguments must be a JSON object");
        };
        self.arguments = arguments;
        self
    }
}

/// Serializes the mask as the browser receives it, leaving out empty arguments, so a custom
/// field's props can include it.
impl Serialize for Mask {
    fn serialize<S: Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        if self.arguments.is_empty() {
            return json!({ "name": self.name }).serialize(serializer);
        }
        json!({ "name": self.name, "arguments": self.arguments }).serialize(serializer)
    }
}

/// What a text input's [`mask()`](super::TextInput::mask) takes: a pattern, a [`Mask`], an
/// [`Expression`] whose branches are patterns, or a closure that returns a pattern or a `Mask`,
/// optionally as an `Option`. `Kind` is inferred.
pub trait IntoMask<Kind> {
    #[doc(hidden)]
    fn into_mask(self) -> Prop<Option<Value>>;
}

/// A pattern or a [`Mask`], as the browser receives it.
#[doc(hidden)]
pub trait MaskValue {
    #[doc(hidden)]
    fn into_mask_value(self) -> Value;
}

impl MaskValue for &str {
    fn into_mask_value(self) -> Value {
        Value::String(self.to_owned())
    }
}

impl MaskValue for String {
    fn into_mask_value(self) -> Value {
        Value::String(self)
    }
}

impl MaskValue for Mask {
    fn into_mask_value(self) -> Value {
        json!(self)
    }
}

impl<M: MaskValue> IntoMask<(M,)> for M {
    fn into_mask(self) -> Prop<Option<Value>> {
        Prop::fixed(Some(self.into_mask_value()))
    }
}

impl IntoMask<Expression<String>> for Expression<&str> {
    fn into_mask(self) -> Prop<Option<Value>> {
        Prop::<Value>::from(self).optional()
    }
}

impl IntoMask<Expression<String>> for Expression<String> {
    fn into_mask(self) -> Prop<Option<Value>> {
        Prop::<Value>::from(self).optional()
    }
}

impl<F, Fut, M> IntoMask<(Fut, M)> for F
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<M>> + Send + 'static,
    M: MaskValue,
{
    fn into_mask(self) -> Prop<Option<Value>> {
        Prop::from(move |context| {
            let mask = self(context);
            async move { mask.await.map(|mask| Some(mask.into_mask_value())) }
        })
    }
}

impl<F, Fut, M> IntoMask<(Fut, Option<M>, ())> for F
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Option<M>>> + Send + 'static,
    M: MaskValue,
{
    fn into_mask(self) -> Prop<Option<Value>> {
        Prop::from(move |context| {
            let mask = self(context);
            async move { mask.await.map(|mask| mask.map(MaskValue::into_mask_value)) }
        })
    }
}
