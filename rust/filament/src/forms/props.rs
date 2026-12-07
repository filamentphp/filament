use serde::Serialize;
use serde_json::{Map, Value};

use super::Prop;
use crate::Context;

/// The props a field's React component receives besides those every field has, which
/// [`Field::props`](super::Field::props) returns: plain values, and settings whose
/// [`Expr`](crate::expr::Expr) the browser follows as the user changes the form.
///
/// ```no_run
/// # use filament::Context;
/// # use filament::forms::{Prop, Props};
/// # async fn example(stars: &Prop<u8>, context: &Context) -> laravel::Result<Props> {
/// Props::new().insert("half", false).prop("stars", stars, context).await
/// # }
/// ```
///
/// A JSON object converts to one, as `json!({ "stars": 5 }).into()`.
#[derive(Clone, Debug, Default)]
pub struct Props {
    pub(crate) values: Value,
    pub(crate) expressions: Map<String, Value>,
}

impl Props {
    /// No props.
    #[must_use]
    pub fn new() -> Self {
        Self {
            values: Value::Object(Map::new()),
            expressions: Map::new(),
        }
    }

    /// Adds the prop `name` with `value`.
    ///
    /// # Panics
    ///
    /// Panics when `value` doesn't serialize to JSON.
    #[must_use]
    pub fn insert(mut self, name: impl Into<String>, value: impl Serialize) -> Self {
        if let Value::Object(values) = &mut self.values {
            values.insert(
                name.into(),
                serde_json::to_value(value).expect("a prop serializes to JSON"),
            );
        }
        self
    }

    /// Adds the prop `name` with the value of `setting` for the form's state in `context`, and,
    /// when it's an [`Expr`](crate::expr::Expr), the condition the browser works it out with.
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
    /// an empty text to `null`. The browser receives an [`Expr`](crate::expr::Expr)'s result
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
    /// select's options, and, when `setting` is an [`Expr`](crate::expr::Expr), the condition the
    /// browser works it out with.
    ///
    /// # Panics
    ///
    /// Panics when `value` doesn't serialize to JSON.
    #[must_use]
    pub fn resolved<T: Clone + Send + 'static>(
        mut self,
        name: impl Into<String>,
        value: impl Serialize,
        setting: &Prop<T>,
        context: &Context,
    ) -> Self {
        let name = name.into();

        if let Some(expression) = setting.expr_at(context.container_levels()) {
            self.expressions.insert(name.clone(), expression);
        }

        self.insert(name, value)
    }
}

impl From<Value> for Props {
    fn from(values: Value) -> Self {
        Self {
            values,
            expressions: Map::new(),
        }
    }
}

/// What a custom component's [`render_using()`](crate::schema::Component::render_using) closure
/// returns: [`Props`], so the browser follows their conditions, or any value that serializes to
/// a JSON object, such as a struct.
pub trait IntoProps {
    /// The props.
    ///
    /// # Errors
    ///
    /// Returns an error when the value doesn't serialize to JSON.
    fn into_props(self) -> laravel::Result<Props>;
}

impl IntoProps for Props {
    fn into_props(self) -> laravel::Result<Props> {
        Ok(self)
    }
}

impl<T: Serialize> IntoProps for T {
    fn into_props(self) -> laravel::Result<Props> {
        serde_json::to_value(self)
            .map(Props::from)
            .map_err(|error| laravel::Error::msg(format!("the component's props don't serialize to JSON: {error}")))
    }
}
