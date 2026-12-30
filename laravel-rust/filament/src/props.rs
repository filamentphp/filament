//! Settings and props shared by fields, entries and other schema components.

mod prop;

use std::collections::BTreeMap;
use std::sync::Arc;

use laravel::str::Str;
use serde::Serialize;
use serde_json::{Map, Number, Value};

use crate::Context;
use crate::forms::FormState;

pub use prop::Prop;

/// The largest integer the browser holds exactly, 2⁵³ − 1.
pub(crate) const MAX_SAFE_INTEGER: f64 = 9_007_199_254_740_991.0;

pub(crate) fn browser_number(value: Value) -> Value {
    if let Some(integer) = value.as_number().and_then(Number::as_i128)
        && integer.unsigned_abs() >= 1 << f64::MANTISSA_DIGITS
    {
        // JavaScript would round the number. Keep the original integer for callbacks.
        return Value::String(integer.to_string());
    }
    value
}

/// The props a React component receives, returned by
/// [`Field::props`](crate::forms::Field::props) or [`CustomComponent::props`](crate::schemas::CustomComponent::props): plain values, and settings whose
/// [`Expression`](crate::expression::Expression) the browser follows as the user changes the form.
///
/// ```no_run
/// use filament::Context;
/// use filament::props::{Prop, Props};
///
/// # async fn example(stars: &Prop<u8>, context: &Context) -> laravel::Result<Props> {
/// Props::new()
///     .insert("half", false)
///     .prop("stars", stars, context)
///     .await
/// # }
/// ```
///
/// A JSON object's map converts to one with `Props::from`.
#[derive(Clone, Debug, Default)]
pub struct Props {
    pub(crate) values: Map<String, Value>,
    pub(crate) expressions: Map<String, Value>,
    /// Keep the original state for layout callbacks without repeating an entry's resolver.
    pub(crate) entry_state: Option<Arc<Value>>,
}

impl Props {
    /// No props.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Adds the prop `name` with `value`.
    ///
    /// # Panics
    ///
    /// Panics when `value` doesn't serialize to JSON.
    #[must_use]
    pub fn insert(mut self, name: impl Into<String>, value: impl Serialize) -> Self {
        let name = name.into();
        self.expressions.remove(&name);
        self.values.insert(
            name,
            serde_json::to_value(value).expect("a prop serializes to JSON"),
        );
        self
    }

    /// Adds the prop `name` with the value of `setting` for the form's state in `context`, and,
    /// when it's an [`Expression`](crate::expression::Expression), the expression the browser works it out with.
    ///
    /// # Errors
    ///
    /// Returns the setting's closure's error.
    pub async fn prop<T: Serialize + Clone + Send + 'static>(
        self,
        name: impl Into<String>,
        setting: &Prop<T>,
        context: &Context,
    ) -> laravel::Result<Self> {
        self.prop_map(name, setting, context, |value| value).await
    }

    /// Adds the prop `name` as [`Props::prop`] does, with the value that `map` converts, such as
    /// an empty text to `null`. The browser receives an [`Expression`](crate::expression::Expression)'s result
    /// without `map`, so keep to conversions its React component makes itself, such as reading
    /// an empty text as none, and change the setting itself for others, as
    /// [`Prop::or_if_blank`] does.
    ///
    /// # Errors
    ///
    /// Returns the setting's closure's error.
    pub async fn prop_map<T: Clone + Send + 'static, U: Serialize>(
        self,
        name: impl Into<String>,
        setting: &Prop<T>,
        context: &Context,
        map: impl FnOnce(T) -> U,
    ) -> laravel::Result<Self> {
        let name = name.into();
        let value = map(setting.resolve(context).await?);

        Ok(self.resolved(name, value, setting, context))
    }

    /// Adds the prop `name` with `value`, which you already worked out from `setting`, such as a
    /// select's options, and, when `setting` is an [`Expression`](crate::expression::Expression), the expression the
    /// browser works it out with.
    ///
    /// # Panics
    ///
    /// Panics when `value` doesn't serialize to JSON.
    #[must_use]
    pub fn resolved<T: Clone + Send + 'static>(
        self,
        name: impl Into<String>,
        value: impl Serialize,
        setting: &Prop<T>,
        context: &Context,
    ) -> Self {
        let name = name.into();

        let Some(expression) = setting.expression_at(context.container_levels()) else {
            return self.insert(name, value);
        };
        let mut props = self.insert(name.clone(), value);
        props.expressions.insert(name, expression);
        props
    }

    /// Returns a serializable result for a [component method](crate::schemas::CustomComponent::method)
    /// with the resolved `props` and, when present, their scoped `expressions`.
    #[must_use]
    pub fn into_prepared(self) -> impl Serialize {
        PreparedProps {
            props: self.values,
            expressions: self.expressions,
        }
    }

    /// Adds every prop of `other`, replacing those with the same names.
    pub(crate) fn extend(&mut self, other: Self) {
        self.expressions
            .retain(|name, _| !other.values.contains_key(name));
        self.values.extend(other.values);
        self.expressions.extend(other.expressions);
    }
}

impl From<Map<String, Value>> for Props {
    fn from(values: Map<String, Value>) -> Self {
        Self {
            values,
            expressions: Map::new(),
            entry_state: None,
        }
    }
}

#[derive(Serialize)]
struct PreparedProps {
    props: Map<String, Value>,
    #[serde(skip_serializing_if = "Map::is_empty")]
    expressions: Map<String, Value>,
}

/// What a custom component's [`props()`](crate::schemas::CustomComponent::props) closure
/// returns: [`Props`], so the browser follows their expressions, or any value that serializes to
/// a JSON object, such as a struct, or to `null`, such as `()`, for none.
pub trait IntoProps {
    /// The props.
    ///
    /// # Errors
    ///
    /// Returns an error when the value doesn't serialize to a JSON object or `null`.
    fn into_props(self) -> laravel::Result<Props>;
}

impl IntoProps for Props {
    fn into_props(self) -> laravel::Result<Props> {
        Ok(self)
    }
}

impl<T: Serialize> IntoProps for T {
    fn into_props(self) -> laravel::Result<Props> {
        match serde_json::to_value(self) {
            Ok(Value::Object(values)) => Ok(Props::from(values)),
            Ok(Value::Null) => Ok(Props::new()),
            Ok(_) => Err(laravel::Error::msg(
                "the component's props aren't a JSON object",
            )),
            Err(error) => Err(laravel::Error::msg(format!(
                "the component's props don't serialize to JSON: {error}"
            ))),
        }
    }
}

/// HTML attributes as the frontend receives them, from `extra_attributes()` and its merging
/// variant, in order: a later value replaces an earlier one, except `class`, which joins it,
/// `null` or `false` removes the attribute, `true` adds it without a value, and other values
/// become text.
pub(crate) async fn attributes(
    registrations: &[Prop<BTreeMap<String, Value>>],
    id: Option<&Prop<String>>,
    context: &Context,
    state: &FormState,
) -> laravel::Result<Map<String, Value>> {
    let mut attributes = Map::new();

    for registration in registrations {
        for (name, value) in registration.resolve_in(context, state).await? {
            let value = match value {
                Value::Null | Value::Bool(false) => {
                    attributes.remove(&name);
                    continue;
                }
                Value::Bool(true) => Value::Bool(true),
                Value::String(text) => Value::String(text),
                Value::Number(number) => Value::String(number.to_string()),
                Value::Array(_) | Value::Object(_) => {
                    return Err(laravel::Error::msg(format!(
                        "the attribute `{name}` must be text, a number or a boolean"
                    )));
                }
            };
            let value = match (attributes.get(&name), value) {
                (Some(Value::String(class)), Value::String(value)) if name == "class" => {
                    Value::String(format!("{class} {value}"))
                }
                (_, value) => value,
            };
            attributes.insert(name, value);
        }
    }

    if let Some(id) = id {
        let mut id = id.resolve_in(context, state).await?;
        id.retain(|character| {
            !matches!(
                character,
                '\0'..=' ' | '\x7f' | '<' | '>' | '"' | '\'' | '`'
            )
        });
        if !id.is_empty() {
            attributes.insert("id".to_owned(), Value::String(id));
        }
    }

    Ok(attributes)
}

/// `text`, or `None` when it's empty, so the frontend gets `null` as it does for an unset text.
#[must_use]
pub(crate) fn non_empty(text: String) -> Option<String> {
    Some(text).filter(|text| !text.is_empty())
}

/// The setting, or `None` when it's a fixed empty text, which is no setting.
pub(crate) fn unless_empty(text: Prop<String>) -> Option<Prop<String>> {
    (text.value().is_none_or(|text| !text.is_empty())).then_some(text)
}

/// The label of a field or entry without one: the name after its last `.`, in kebab case as
/// `Str::kebab()` makes it, with `-` and `_` as spaces and the first letter uppercased. So
/// `owner_id` becomes "Owner id" and `siteName` becomes "Site name".
pub(crate) fn default_label(name: &str) -> String {
    let name = name.rsplit('.').next().unwrap_or(name);

    name.kebab().replace(['-', '_'], " ").upper_first()
}
