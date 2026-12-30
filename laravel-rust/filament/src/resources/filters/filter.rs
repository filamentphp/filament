#[cfg(feature = "database")]
use std::any::Any;
use std::fmt;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::db::Builder;
#[cfg(feature = "database")]
use laravel::model::Model;
use serde_json::{Value, json};

use super::{Indicator, Rule};
use crate::forms::{Checkbox, Field, Form, Toggle};
use crate::props::{Prop, default_label};
use crate::schemas::{Component, ComponentSchema};
use crate::{Context, Schema};

#[cfg(feature = "database")]
type Query<A> = Arc<dyn Fn(&A, &mut dyn Any, &Value) -> laravel::Result<()> + Send + Sync>;
type Indicators<A> = Arc<dyn Fn(&A, &Value) -> Vec<Indicator> + Send + Sync>;
type Control = Arc<dyn Fn(&'static str, String) -> Component + Send + Sync>;

/// A named condition enabled by a checkbox, a toggle or a custom form.
pub struct Filter<A> {
    name: &'static str,
    pub(super) label: Prop<String>,
    control: Control,
    pub(crate) default: Arc<Rule<A, bool>>,
    form: Option<Arc<Prop<Schema>>>,
    indicator: Option<Arc<Indicator>>,
    indicators: Option<Indicators<A>>,
    #[cfg(feature = "database")]
    pub(in crate::resources) base_query: Option<Query<A>>,
    #[cfg(feature = "database")]
    pub(in crate::resources) query: Option<Query<A>>,
}

impl<A> Filter<A> {
    /// Creates an unchecked condition. The name does not refer to an attribute.
    #[must_use]
    pub fn new(name: &'static str) -> Self {
        Self {
            name,
            label: default_label(name).into(),
            control: Arc::new(|name, label| checkbox(name, label).into()),
            default: Arc::new(false.into()),
            form: None,
            indicator: None,
            indicators: None,
            #[cfg(feature = "database")]
            base_query: None,
            #[cfg(feature = "database")]
            query: None,
        }
    }

    /// Identifies this condition in table and API input.
    #[must_use]
    pub fn name(&self) -> &'static str {
        self.name
    }

    /// Sets the control label and default indicator.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.label = label.into();
        self
    }

    /// Enables the condition when the table first loads.
    #[must_use]
    pub fn default(mut self, enabled: impl Into<Rule<A, bool>>) -> Self {
        self.default = Arc::new(enabled.into());
        self
    }

    /// Uses a switch instead of a checkbox, replacing any `form_component()`.
    #[must_use]
    pub fn toggle(self) -> Self {
        self.form_component(|name, label| Toggle::new(name).label(label))
    }

    /// Restores the default checkbox, replacing any `form_component()`.
    #[must_use]
    pub fn checkbox(self) -> Self {
        self.form_component(checkbox)
    }

    /// Builds a boolean field from its name and resolved label.
    #[must_use]
    pub fn form_component<F: Field>(
        mut self,
        build: impl Fn(&'static str, String) -> F + Send + Sync + 'static,
    ) -> Self {
        self.control = Arc::new(move |name, label| build(name, label).into());
        self
    }

    /// Collects the condition's input with direct-submit fields instead of a boolean.
    #[must_use]
    pub fn form<Kind>(mut self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        self.form = Some(Arc::new(schema.into().0));
        self
    }

    /// Restores the boolean control.
    #[must_use]
    pub fn without_form(mut self) -> Self {
        self.form = None;
        self
    }

    pub(crate) fn has_form(&self) -> bool {
        self.form.is_some()
    }

    pub(crate) async fn resolve_form(&self, context: &Context) -> laravel::Result<Form> {
        let schema = self
            .form
            .as_ref()
            .expect("filter form")
            .resolve(context)
            .await?;
        Ok(Form::new(self.name).submit_directly(true).schema(schema))
    }

    /// Uses this indicator instead of the control label when no callback is configured.
    #[must_use]
    pub fn indicator(mut self, indicator: impl Into<Indicator>) -> Self {
        self.indicator = Some(Arc::new(indicator.into()));
        self
    }

    /// Builds indicators, or their labels, from the caller and validated data.
    #[must_use]
    pub fn indicate_using<I>(
        mut self,
        build: impl Fn(&A, &Value) -> I + Send + Sync + 'static,
    ) -> Self
    where
        I: IntoIterator,
        I::Item: Into<Indicator>,
    {
        self.indicators = Some(Arc::new(move |access, data| {
            build(access, data).into_iter().map(Into::into).collect()
        }));
        self
    }

    /// Modifies the scoped query before any ordinary filter callbacks run.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn base_query<M: Model>(
        mut self,
        modify: impl Fn(&A, Builder<M>, &Value) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.base_query = Some(modifier(modify));
        self
    }

    /// Narrows the scoped query using the caller and validated data.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn query<M: Model>(
        mut self,
        modify: impl Fn(&A, Builder<M>, &Value) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.query = Some(modifier(modify));
        self
    }

    #[cfg(feature = "database")]
    pub(crate) fn apply<M: Model>(
        &self,
        access: &A,
        query: &mut Builder<M>,
        value: &Value,
        base: bool,
    ) -> laravel::Result<bool> {
        let callback = if base { &self.base_query } else { &self.query };
        let Some(callback) = callback else {
            return Ok(false);
        };
        callback(access, query, &data(value))?;
        Ok(true)
    }

    pub(crate) async fn render(
        &self,
        context: &Context,
        access: &A,
        value: Option<&Value>,
        fields: &mut Vec<Component>,
        indicators: &mut Vec<Value>,
    ) -> laravel::Result<()> {
        let label = self.label.resolve(context).await?;
        if let Some(value) = value {
            self.render_indicators(context, access, value, || label.clone(), indicators)
                .await?;
        }
        if self.form.is_none() {
            fields.push((self.control)(self.name, label));
        }
        Ok(())
    }

    pub(super) async fn render_indicators(
        &self,
        context: &Context,
        access: &A,
        value: &Value,
        default: impl FnOnce() -> String,
        indicators: &mut Vec<Value>,
    ) -> laravel::Result<()> {
        let labels = self.indicators.as_ref().map_or_else(
            || {
                vec![
                    self.indicator
                        .as_deref()
                        .cloned()
                        .unwrap_or_else(|| Indicator::new(default())),
                ]
            },
            |build| build(access, &data(value)),
        );
        for indicator in labels {
            if let Some(indicator) = indicator.render(context, self.name).await? {
                indicators.push(indicator);
            }
        }
        Ok(())
    }
}

impl<A> Clone for Filter<A> {
    fn clone(&self) -> Self {
        Self {
            name: self.name,
            label: self.label.clone(),
            control: self.control.clone(),
            default: self.default.clone(),
            form: self.form.clone(),
            indicator: self.indicator.clone(),
            indicators: self.indicators.clone(),
            #[cfg(feature = "database")]
            base_query: self.base_query.clone(),
            #[cfg(feature = "database")]
            query: self.query.clone(),
        }
    }
}

impl<A> fmt::Debug for Filter<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Filter")
            .field("name", &self.name)
            .finish_non_exhaustive()
    }
}

fn checkbox(name: &'static str, label: String) -> Checkbox {
    Checkbox::new(name).label(label)
}

fn data(value: &Value) -> Value {
    if value.is_boolean() {
        json!({"isActive": value})
    } else {
        value.clone()
    }
}

#[cfg(feature = "database")]
fn modifier<A, M: Model>(
    modify: impl Fn(&A, Builder<M>, &Value) -> Builder<M> + Send + Sync + 'static,
) -> Query<A> {
    // Lists can be shared by resources, so the model is known only when the list runs.
    Arc::new(move |access, query, data| {
        let query = query
            .downcast_mut::<Builder<M>>()
            .ok_or_else(|| laravel::Error::msg("filter query belongs to a different model"))?;
        *query = modify(access, query.clone(), data);
        Ok(())
    })
}
