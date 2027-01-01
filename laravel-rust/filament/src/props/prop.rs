use std::collections::BTreeMap;
use std::fmt;
use std::future::Future;
use std::sync::Arc;
use std::time::Duration;

use laravel::validation::Rule;
use serde::de::DeserializeOwned;
use serde_json::Value;

use crate::actions::Action;
use crate::expression::{Expression, Node, Operand};
use crate::forms::{CallbackFuture, FormState, relative};
use crate::schemas::Component;
use crate::{Context, Heroicon};

type UsingFn<T> = Arc<dyn Fn(Context) -> CallbackFuture<T> + Send + Sync>;
type FromJson<T> = fn(Value) -> laravel::Result<T>;

/// A setting of a component: a fixed value, a closure that works it out from the [`Context`]
/// each time it's needed, or an [`Expression`] that both the server and the browser work out from the
/// form's state. Every setter takes `impl Into<Prop<T>>`, so it takes any of the three:
///
/// ```no_run
/// use filament::Context;
/// use filament::expression::{state, when};
/// use filament::props::Prop;
///
/// let fixed_stars: Prop<u8> = 5.into();
/// let dynamic_stars: Prop<u8> = when(state("plan").is("pro"), 10, 5).into();
/// let contextual_stars: Prop<u8> = Prop::from(|context: Context| async move {
///     Ok(if context.get_string("plan").as_deref() == Some("pro") {
///         10
///     } else {
///         5
///     })
/// });
/// ```
///
/// A custom field keeps its settings in one, and sends it with
/// [`Props::prop`](super::Props::prop), so the browser follows an `Expression`. A custom type of
/// setting converts from its values with `impl From<MyType> for Prop<MyType>`, using
/// [`Prop::fixed`], which also holds a value of a type that doesn't convert, such as an
/// `Option` or a `Vec` of numbers.
pub struct Prop<T>(Inner<T>);

enum Inner<T> {
    Fixed(T),
    Default(Arc<dyn Fn() -> T + Send + Sync>),
    Using(UsingFn<T>),
    Expression(Node, FromJson<T>),
}

impl<T: Clone + Send + 'static> Prop<T> {
    /// A setting that is always `value`.
    pub fn fixed(value: T) -> Self {
        Self(Inner::Fixed(value))
    }

    /// The fixed value, or `None` for a closure or an [`Expression`], such as for a field's
    /// [`Field::validate`](crate::forms::Field::validate), which run without a request.
    pub fn value(&self) -> Option<&T> {
        match &self.0 {
            Inner::Fixed(value) => Some(value),
            _ => None,
        }
    }

    /// Whether the setting is an [`Expression`], which the browser follows.
    pub(crate) fn is_expression(&self) -> bool {
        matches!(self.0, Inner::Expression(..))
    }

    /// Whether a browser-facing setting needs no application callback.
    pub(crate) fn is_local(&self) -> bool {
        !matches!(self.0, Inner::Using(_))
    }

    /// The setting's [`Expression`] as the browser receives it, with state paths absolute for a
    /// component in the container with the state path levels `container`, or `None`.
    pub(crate) fn expression_at(&self, container: &[String]) -> Option<Value> {
        self.expression_node_at(container)
            .map(|node| node.to_json())
    }

    pub(crate) fn expression_node_at(&self, container: &[String]) -> Option<Node> {
        match &self.0 {
            Inner::Expression(node, _) => Some(node.absolute(container)),
            _ => None,
        }
    }

    /// A field's setting for a component in its items, which still resolves beside the field.
    pub(crate) fn beside_items(self) -> Self {
        Self(match self.0 {
            Inner::Fixed(value) => Inner::Fixed(value),
            Inner::Default(callback) => Inner::Default(callback),
            Inner::Using(callback) => {
                Inner::Using(Arc::new(move |context| callback(context.beside_items())))
            }
            Inner::Expression(node, from_json) => {
                let node = node.map_paths(&|path| {
                    if path.starts_with('/') {
                        path.to_owned()
                    } else {
                        // One level for the item's key and one for the field's name.
                        format!("../../{path}")
                    }
                });
                Inner::Expression(node, from_json)
            }
        })
    }

    /// The value for the request and the form's state in `context`. A closure gets its own copy
    /// of the values, so what it sets is dropped.
    ///
    /// # Errors
    ///
    /// Returns the closure's error.
    pub async fn resolve(&self, context: &Context) -> laravel::Result<T> {
        self.resolve_in(context, context.state()).await
    }

    /// The value for `state`. A closure gets its own copy of the state.
    pub(crate) async fn resolve_in(
        &self,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<T> {
        match &self.0 {
            Inner::Fixed(value) => Ok(value.clone()),
            Inner::Default(callback) => Ok(callback()),
            Inner::Using(_) if context.entry_scope.local_items.is_some() => Err(
                laravel::Error::msg("item templates cannot evaluate callbacks"),
            ),
            Inner::Using(callback) => callback(context.with_state(state.snapshot())).await,
            Inner::Expression(node, from_json) => from_json(node.evaluate(&context.sharing(state))),
        }
    }
}

impl<T: Clone + Send + DeserializeOwned + 'static> Prop<T> {
    /// The setting as an optional one, for a setter that takes a value but stores `None` until
    /// it's called, so its closures return the value rather than an `Option`.
    pub(crate) fn optional(self) -> Prop<Option<T>> {
        Prop(match self.0 {
            Inner::Fixed(value) => Inner::Fixed(Some(value)),
            Inner::Default(callback) => Inner::Default(Arc::new(move || Some(callback()))),
            Inner::Using(callback) => Inner::Using(Arc::new(move |context| {
                let value = callback(context);
                Box::pin(async move { value.await.map(Some) })
            })),
            Inner::Expression(node, _) => Inner::Expression(node, |value| {
                serde_json::from_value(value).map_err(|error| {
                    laravel::Error::msg(format!(
                        "an expression's value doesn't fit its setting: {error}"
                    ))
                })
            }),
        })
    }
}

impl Prop<String> {
    pub(crate) fn translated(key: impl Into<String>) -> Self {
        let key = key.into();
        Self(Inner::Default(Arc::new(move || {
            crate::localization::get(&key)
        })))
    }

    pub(crate) fn translated_with(
        key: &'static str,
        replacements: Vec<(&'static str, String)>,
    ) -> Self {
        Self(Inner::Default(Arc::new(move || {
            crate::localization::replace(key, &replacements)
        })))
    }

    pub(crate) fn or_translated_if_blank(self, key: &'static str) -> Self {
        let or = move |text: String| {
            if text.trim().is_empty() {
                crate::localization::get(key)
            } else {
                text
            }
        };
        Self(match self.0 {
            Inner::Fixed(text) if !text.trim().is_empty() => Inner::Fixed(text),
            Inner::Fixed(_) => Inner::Default(Arc::new(move || crate::localization::get(key))),
            Inner::Default(callback) => Inner::Default(Arc::new(move || or(callback()))),
            Inner::Using(callback) => Inner::Using(Arc::new(move |context| {
                let text = callback(context);
                Box::pin(async move { text.await.map(or) })
            })),
            Inner::Expression(node, decode) => {
                Inner::Expression(Node::or_if_blank(node, Node::Translation(key)), decode)
            }
        })
    }

    pub(crate) fn is_blank(&self) -> Prop<bool> {
        match &self.0 {
            Inner::Fixed(text) => Prop::fixed(text.trim().is_empty()),
            Inner::Default(callback) => {
                let callback = Arc::clone(callback);
                Prop(Inner::Default(Arc::new(move || {
                    callback().trim().is_empty()
                })))
            }
            Inner::Expression(node, _) => Operand(node.clone()).is_blank().into(),
            Inner::Using(callback) => {
                let callback = Arc::clone(callback);
                Prop::from(move |context| {
                    let text = callback(context);
                    async move { Ok(text.await?.trim().is_empty()) }
                })
            }
        }
    }

    /// Keep a label in its owner's scope when rendering it on a descendant.
    pub(crate) async fn scoped(&self, context: &Context) -> laravel::Result<Self> {
        match &self.0 {
            Inner::Expression(node, decode) => {
                let node = node.map_paths(&|path| {
                    format!("/{}", relative(context.container_levels(), &[], path))
                });
                Ok(Self(Inner::Expression(node, *decode)))
            }
            _ => Ok(Self::fixed(self.resolve(context).await?)),
        }
    }

    /// The setting, with `fallback` when its text is blank (empty or only whitespace), for the
    /// server and the browser alike, such as a repeater's add label that falls back to one made
    /// from the field's label.
    #[must_use]
    pub fn or_if_blank(self, fallback: impl Into<String>) -> Self {
        let fallback = fallback.into();
        let or = move |text: String| {
            if text.trim().is_empty() {
                fallback.clone()
            } else {
                text
            }
        };

        Self(match self.0 {
            Inner::Fixed(text) => Inner::Fixed(or(text)),
            Inner::Default(callback) => Inner::Default(Arc::new(move || or(callback()))),
            Inner::Using(callback) => Inner::Using(Arc::new(move |context| {
                let (text, or) = (callback(context), or.clone());
                Box::pin(async move { text.await.map(or) })
            })),
            Inner::Expression(node, from_json) => Inner::Expression(
                Node::or_if_blank(node, Node::Value(Value::String(or(String::new())))),
                from_json,
            ),
        })
    }
}

/// The opposite setting, for `visible()`.
impl std::ops::Not for Prop<bool> {
    type Output = Self;

    fn not(self) -> Self {
        Self(match self.0 {
            Inner::Fixed(value) => Inner::Fixed(!value),
            Inner::Default(callback) => Inner::Default(Arc::new(move || !callback())),
            Inner::Using(callback) => Inner::Using(Arc::new(move |context| {
                let shown = callback(context);
                Box::pin(async move { shown.await.map(|shown| !shown) })
            })),
            Inner::Expression(node, from_json) => {
                Inner::Expression(Node::Not(Box::new(node)), from_json)
            }
        })
    }
}

impl<T, F, Fut> From<F> for Prop<T>
where
    T: Clone + Send + 'static,
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
{
    fn from(callback: F) -> Self {
        Self(Inner::Using(Arc::new(move |context| {
            Box::pin(callback(context))
        })))
    }
}

impl<T: DeserializeOwned, U: Into<T>> From<Expression<U>> for Prop<T> {
    fn from(expression: Expression<U>) -> Self {
        Self(Inner::Expression(expression.node, |value| {
            serde_json::from_value(value).map_err(|error| {
                laravel::Error::msg(format!(
                    "an expression's value doesn't fit its setting: {error}"
                ))
            })
        }))
    }
}

macro_rules! fixed_props {
    ($($type:ty),*) => {
        $(
            impl From<$type> for Prop<$type> {
                fn from(value: $type) -> Self {
                    Self::fixed(value)
                }
            }
        )*
    };
}

fixed_props!(
    bool, char, String, u8, u16, u32, u64, u128, usize, i8, i16, i32, i64, i128, isize, f32, f64,
    Value
);

macro_rules! scalar_props {
    ($($type:ty),*) => {
        $(
            impl From<$type> for Prop<Value> {
                fn from(value: $type) -> Self {
                    Self::fixed(value.into())
                }
            }
        )*
    };
}

scalar_props!(
    bool, &str, String, u8, u16, u32, u64, usize, i8, i16, i32, i64, isize, f32, f64
);

macro_rules! number_props {
    ($($type:ty),*) => {
        $(
            impl From<$type> for Prop<Option<f64>> {
                fn from(value: $type) -> Self {
                    Self::fixed(Some(f64::from(value)))
                }
            }
        )*
        $(
            impl From<$type> for Prop<f64> {
                fn from(value: $type) -> Self {
                    Self::fixed(f64::from(value))
                }
            }
        )*
    };
}

// Whole numbers that convert to an `f64` exactly, such as `min_value(1)`.
number_props!(i8, i16, i32, u8, u16, u32);

impl From<f64> for Prop<Option<f64>> {
    fn from(value: f64) -> Self {
        Self::fixed(Some(value))
    }
}

impl From<Option<f64>> for Prop<Option<f64>> {
    fn from(value: Option<f64>) -> Self {
        Self::fixed(value)
    }
}

impl From<&str> for Prop<String> {
    fn from(value: &str) -> Self {
        Self::fixed(value.to_owned())
    }
}

impl From<Heroicon> for String {
    fn from(icon: Heroicon) -> Self {
        icon.as_str().to_owned()
    }
}

impl From<Heroicon> for Option<String> {
    fn from(icon: Heroicon) -> Self {
        Some(icon.into())
    }
}

impl From<Heroicon> for Prop<String> {
    fn from(icon: Heroicon) -> Self {
        Self::fixed(icon.into())
    }
}

impl From<Heroicon> for Prop<Option<String>> {
    fn from(icon: Heroicon) -> Self {
        Self::fixed(icon.into())
    }
}

impl From<&str> for Prop<Option<String>> {
    fn from(value: &str) -> Self {
        Self::fixed(Some(value.to_owned()))
    }
}

impl From<String> for Prop<Option<String>> {
    fn from(value: String) -> Self {
        Self::fixed(Some(value))
    }
}

impl From<Option<String>> for Prop<Option<String>> {
    fn from(value: Option<String>) -> Self {
        Self::fixed(value)
    }
}

impl<C: Into<Component>> From<Vec<C>> for Prop<Vec<Component>> {
    fn from(components: Vec<C>) -> Self {
        Self::fixed(components.into_iter().map(Into::into).collect())
    }
}

impl<C: Into<Component>, const N: usize> From<[C; N]> for Prop<Vec<Component>> {
    fn from(components: [C; N]) -> Self {
        Self::fixed(components.into_iter().map(Into::into).collect())
    }
}

impl From<Vec<Action>> for Prop<Vec<Action>> {
    fn from(actions: Vec<Action>) -> Self {
        Self::fixed(actions)
    }
}

impl<const N: usize> From<[Action; N]> for Prop<Vec<Action>> {
    fn from(actions: [Action; N]) -> Self {
        Self::fixed(actions.into())
    }
}

impl<R: Into<Rule>> From<Vec<R>> for Prop<Vec<Rule>> {
    fn from(rules: Vec<R>) -> Self {
        Self::fixed(rules.into_iter().map(Into::into).collect())
    }
}

impl<R: Into<Rule>, const N: usize> From<[R; N]> for Prop<Vec<Rule>> {
    fn from(rules: [R; N]) -> Self {
        Self::fixed(rules.into_iter().map(Into::into).collect())
    }
}

impl From<BTreeMap<String, String>> for Prop<BTreeMap<String, String>> {
    fn from(forms: BTreeMap<String, String>) -> Self {
        Self::fixed(forms)
    }
}

impl<K: Into<String>, V: Into<String>, const N: usize> From<[(K, V); N]>
    for Prop<BTreeMap<String, String>>
{
    fn from(forms: [(K, V); N]) -> Self {
        Self::fixed(
            forms
                .into_iter()
                .map(|(key, value)| (key.into(), value.into()))
                .collect(),
        )
    }
}

impl From<BTreeMap<String, Value>> for Prop<BTreeMap<String, Value>> {
    fn from(attributes: BTreeMap<String, Value>) -> Self {
        Self::fixed(attributes)
    }
}

/// HTML attributes from a JSON object, such as `json!({ "class": "two", "data-on": true })`.
///
/// # Panics
///
/// Panics when the value isn't a JSON object.
impl From<Value> for Prop<BTreeMap<String, Value>> {
    fn from(attributes: Value) -> Self {
        let Value::Object(attributes) = attributes else {
            panic!("HTML attributes must be a JSON object");
        };
        Self::fixed(attributes.into_iter().collect())
    }
}

impl<K: Into<String>, V: Into<Value>, const N: usize> From<[(K, V); N]>
    for Prop<BTreeMap<String, Value>>
{
    fn from(attributes: [(K, V); N]) -> Self {
        Self::fixed(
            attributes
                .into_iter()
                .map(|(name, value)| (name.into(), value.into()))
                .collect(),
        )
    }
}

impl From<Vec<&str>> for Prop<Vec<String>> {
    fn from(values: Vec<&str>) -> Self {
        Self::fixed(values.into_iter().map(str::to_owned).collect())
    }
}

impl From<Vec<String>> for Prop<Vec<String>> {
    fn from(values: Vec<String>) -> Self {
        Self::fixed(values)
    }
}

impl<S: Into<String>, const N: usize> From<[S; N]> for Prop<Vec<String>> {
    fn from(values: [S; N]) -> Self {
        Self::fixed(values.into_iter().map(Into::into).collect())
    }
}

impl From<&str> for Prop<Vec<String>> {
    fn from(value: &str) -> Self {
        Self::fixed(vec![value.to_owned()])
    }
}

impl From<String> for Prop<Vec<String>> {
    fn from(value: String) -> Self {
        Self::fixed(vec![value])
    }
}

impl<K: Into<String>, L: Into<String>, const N: usize> From<[(K, L); N]>
    for Prop<Vec<(String, String)>>
{
    fn from(pairs: [(K, L); N]) -> Self {
        Self::fixed(
            pairs
                .into_iter()
                .map(|(key, label)| (key.into(), label.into()))
                .collect(),
        )
    }
}

impl From<Vec<(String, String)>> for Prop<Vec<(String, String)>> {
    fn from(pairs: Vec<(String, String)>) -> Self {
        Self::fixed(pairs)
    }
}

impl<S: Into<String>> From<Vec<Option<S>>> for Prop<Vec<Option<String>>> {
    fn from(values: Vec<Option<S>>) -> Self {
        Self::fixed(
            values
                .into_iter()
                .map(|value| value.map(Into::into))
                .collect(),
        )
    }
}

impl<S: Into<String>, const N: usize> From<[Option<S>; N]> for Prop<Vec<Option<String>>> {
    fn from(values: [Option<S>; N]) -> Self {
        Self::fixed(
            values
                .into_iter()
                .map(|value| value.map(Into::into))
                .collect(),
        )
    }
}

impl From<usize> for Prop<Option<usize>> {
    fn from(value: usize) -> Self {
        Self::fixed(Some(value))
    }
}

impl From<Option<usize>> for Prop<Option<usize>> {
    fn from(value: Option<usize>) -> Self {
        Self::fixed(value)
    }
}

impl From<Duration> for Prop<Option<Duration>> {
    fn from(value: Duration) -> Self {
        Self::fixed(Some(value))
    }
}

impl<T: Clone> Clone for Prop<T> {
    fn clone(&self) -> Self {
        Self(match &self.0 {
            Inner::Fixed(value) => Inner::Fixed(value.clone()),
            Inner::Default(callback) => Inner::Default(Arc::clone(callback)),
            Inner::Using(callback) => Inner::Using(Arc::clone(callback)),
            Inner::Expression(node, from_json) => Inner::Expression(node.clone(), *from_json),
        })
    }
}

impl<T: fmt::Debug> fmt::Debug for Prop<T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match &self.0 {
            Inner::Fixed(value) => value.fmt(formatter),
            Inner::Default(_) => formatter.write_str("<translated default>"),
            Inner::Using(_) => formatter.write_str("<callback>"),
            Inner::Expression(node, _) => write!(formatter, "{}", node.to_json()),
        }
    }
}
