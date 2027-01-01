use std::fmt;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::db::Builder;
#[cfg(feature = "database")]
use laravel::model::Model;
use serde_json::Value;

#[cfg(feature = "database")]
use super::Filter;
use super::{FilterAttribute, Rule, TextFilter, filter_text};
use crate::forms::Select;
use crate::props::Prop;
use crate::schemas::Component;
use crate::{Attribute, Attributes};

/// Chooses between the records where an attribute is true, where it is false, and all records.
pub struct TernaryFilter<A> {
    pub(super) filter: Box<TextFilter<A>>,
    placeholder: Option<Prop<String>>,
    true_label: Option<Prop<String>>,
    false_label: Option<Prop<String>>,
    default: Option<Arc<Rule<A, Option<bool>>>>,
    is_nullable: bool,
    // Each query is kept as a named condition, so it's grouped like a `Filter::query()`.
    #[cfg(feature = "database")]
    true_query: Option<Box<Filter<A>>>,
    #[cfg(feature = "database")]
    false_query: Option<Box<Filter<A>>>,
    #[cfg(feature = "database")]
    blank_query: Option<Box<Filter<A>>>,
    #[cfg(feature = "database")]
    base_query: Option<Box<Filter<A>>>,
}

impl<A> TernaryFilter<A> {
    /// Matches the boolean attribute of the same name. Accepts a name or column as in
    /// [`TextFilter::new()`].
    #[must_use]
    pub fn new(name: impl Into<FilterAttribute>) -> Self {
        Self::from_text(TextFilter::new(name))
    }

    /// Matches the attribute that `case` describes, with its name and fixed label, as
    /// [`TextFilter::from_attribute()`] does.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self::from_text(TextFilter::from_attribute(case))
    }

    fn from_text(filter: TextFilter<A>) -> Self {
        Self {
            filter: Box::new(filter),
            placeholder: None,
            true_label: None,
            false_label: None,
            default: None,
            is_nullable: false,
            #[cfg(feature = "database")]
            true_query: None,
            #[cfg(feature = "database")]
            false_query: None,
            #[cfg(feature = "database")]
            blank_query: None,
            #[cfg(feature = "database")]
            base_query: None,
        }
    }

    /// Identifies this filter when amending inherited filters.
    #[must_use]
    pub fn name(&self) -> &'static str {
        self.filter.name()
    }

    /// Maps the filter to another field name or typed model column.
    #[must_use]
    pub fn attribute(self, name: impl Into<FilterAttribute>) -> Self {
        Self {
            filter: Box::new(self.filter.attribute(name)),
            ..self
        }
    }

    /// Restores the attribute inferred by `new()`.
    #[must_use]
    pub fn without_attribute(self) -> Self {
        Self {
            filter: Box::new(self.filter.without_attribute()),
            ..self
        }
    }

    /// The attribute definition [`TernaryFilter::from_attribute()`] built the filter from, or
    /// `None` for a filter built with [`TernaryFilter::new()`].
    #[must_use]
    pub fn attribute_case(&self) -> Option<&Attribute> {
        self.filter.attribute_case()
    }

    /// Sets the field label, which the filter indicator also shows.
    ///
    /// # Panics
    /// Panics for a form expression. Use fixed text or a context callback.
    #[must_use]
    pub fn label(self, label: impl Into<Prop<String>>) -> Self {
        Self {
            filter: Box::new(self.filter.label(label)),
            ..self
        }
    }

    /// Replaces the label of the option that shows all records.
    ///
    /// # Panics
    /// Panics for a form expression. Use fixed text or a context callback.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = Some(filter_text(placeholder));
        self
    }

    /// Replaces the label of the true option.
    ///
    /// # Panics
    /// Panics for a form expression. Use fixed text or a context callback.
    #[must_use]
    pub fn true_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.true_label = Some(filter_text(label));
        self
    }

    /// Replaces the label of the false option.
    ///
    /// # Panics
    /// Panics for a form expression. Use fixed text or a context callback.
    #[must_use]
    pub fn false_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.false_label = Some(filter_text(label));
        self
    }

    /// Matches filled values for true and `NULL` for false, instead of stored booleans.
    /// Replaces any custom queries.
    #[must_use]
    pub fn nullable(mut self) -> Self {
        self.is_nullable = true;
        self.without_queries()
    }

    /// Matches stored `true` and `false` values, so `NULL` matches neither choice. Replaces
    /// any custom queries.
    #[must_use]
    pub fn boolean(mut self) -> Self {
        self.is_nullable = false;
        self.without_queries()
    }

    #[cfg(feature = "database")]
    fn without_queries(self) -> Self {
        Self {
            true_query: None,
            false_query: None,
            blank_query: None,
            ..self
        }
    }

    #[cfg(not(feature = "database"))]
    fn without_queries(self) -> Self {
        self
    }

    /// Replaces the attribute's condition with a query for each choice, using the caller. The
    /// filter becomes a named condition that doesn't depend on a readable attribute.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn queries<M: Model>(
        mut self,
        true_query: impl Fn(&A, Builder<M>) -> Builder<M> + Send + Sync + 'static,
        false_query: impl Fn(&A, Builder<M>) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        let name = self.name();
        self.true_query = Some(Box::new(
            Filter::new(name).query(move |access, query, _| true_query(access, query)),
        ));
        self.false_query = Some(Box::new(
            Filter::new(name).query(move |access, query, _| false_query(access, query)),
        ));
        self
    }

    /// Modifies the query when no choice is selected. Runs only with [`queries()`](Self::queries).
    #[cfg(feature = "database")]
    #[must_use]
    pub fn blank_query<M: Model>(
        mut self,
        query: impl Fn(&A, Builder<M>) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.blank_query = Some(Box::new(
            Filter::new(self.name()).query(move |access, builder, _| query(access, builder)),
        ));
        self
    }

    /// Modifies the scoped query before the filters' grouped conditions, such as to join a table
    /// that the custom queries filter on. Runs with the filter's condition: when a choice is
    /// selected, or when no choice is selected and there is a [`blank_query()`](Self::blank_query).
    #[cfg(feature = "database")]
    #[must_use]
    pub fn base_query<M: Model>(
        mut self,
        query: impl Fn(&A, Builder<M>) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.base_query = Some(Box::new(
            Filter::new(self.name()).base_query(move |access, builder, _| query(access, builder)),
        ));
        self
    }

    /// Selects true or false when the table first loads and when the user resets its filters.
    ///
    /// A callback returns `Some(true)`, `Some(false)` or `None` for no initial choice.
    #[must_use]
    pub fn default(mut self, state: impl Into<Rule<A, Option<bool>>>) -> Self {
        self.default = Some(Arc::new(state.into()));
        self
    }

    /// Removes the table's initial choice.
    #[must_use]
    pub fn without_default(mut self) -> Self {
        self.default = None;
        self
    }

    /// Whether `queries()` replaced the attribute's condition, making this a named condition.
    #[cfg(feature = "database")]
    pub(crate) fn has_custom_queries(&self) -> bool {
        self.true_query.is_some()
    }

    #[cfg(not(feature = "database"))]
    #[expect(
        clippy::unused_self,
        reason = "custom queries need the database feature"
    )]
    pub(crate) fn has_custom_queries(&self) -> bool {
        false
    }

    /// Whether custom queries or a base query need a model query, so the filter keeps the
    /// resource list's definition and a data source can't use it.
    #[cfg(feature = "database")]
    pub(crate) fn needs_model_query(&self) -> bool {
        self.has_custom_queries() || self.base_query.is_some()
    }

    #[cfg(not(feature = "database"))]
    #[expect(
        clippy::unused_self,
        reason = "custom and base queries need the database feature"
    )]
    pub(crate) fn needs_model_query(&self) -> bool {
        false
    }

    pub(crate) fn is_nullable(&self) -> bool {
        self.is_nullable
    }

    /// The attribute match, or `None` for a named condition.
    pub(crate) fn comparison(&self) -> Option<&TextFilter<A>> {
        (!self.has_custom_queries()).then_some(&*self.filter)
    }

    pub(crate) fn comparison_mut(&mut self) -> Option<&mut TextFilter<A>> {
        (!self.has_custom_queries()).then_some(&mut *self.filter)
    }

    /// The select's text for the default choice.
    pub(crate) fn default_state(&self, access: &A) -> Option<Value> {
        let default = self.default.as_ref()?;
        (default.0)(access).map(choice_text)
    }

    /// The named condition for the choice, or `None` without custom queries.
    #[cfg(feature = "database")]
    pub(crate) fn query(&self, value: Option<bool>) -> Option<&Filter<A>> {
        match value {
            Some(true) => self.true_query.as_deref(),
            Some(false) => self.false_query.as_deref(),
            None => self
                .blank_query
                .as_deref()
                .filter(|_| self.has_custom_queries()),
        }
    }

    /// The base query, which runs whenever the filter applies a condition.
    #[cfg(feature = "database")]
    pub(crate) fn base_condition(&self, value: Option<bool>) -> Option<&Filter<A>> {
        self.base_query
            .as_deref()
            .filter(|_| value.is_some() || self.query(None).is_some())
    }

    pub(crate) fn field(&self) -> Component {
        let mut select = Select::new(self.name()).boolean().placeholder(
            self.placeholder.clone().unwrap_or_else(|| {
                Prop::translated("filament-tables::table.filters.select.placeholder")
            }),
        );
        if let Some(label) = &self.filter.label {
            select = select.label(label.clone());
        }
        select.boolean_labels = Some((
            self.true_label.clone().unwrap_or_else(|| {
                Prop::translated("filament-forms::components.select.boolean.true")
            }),
            self.false_label.clone().unwrap_or_else(|| {
                Prop::translated("filament-forms::components.select.boolean.false")
            }),
        ));
        select.into()
    }
}

impl<A> Clone for TernaryFilter<A> {
    fn clone(&self) -> Self {
        Self {
            filter: self.filter.clone(),
            placeholder: self.placeholder.clone(),
            true_label: self.true_label.clone(),
            false_label: self.false_label.clone(),
            default: self.default.clone(),
            is_nullable: self.is_nullable,
            #[cfg(feature = "database")]
            true_query: self.true_query.clone(),
            #[cfg(feature = "database")]
            false_query: self.false_query.clone(),
            #[cfg(feature = "database")]
            blank_query: self.blank_query.clone(),
            #[cfg(feature = "database")]
            base_query: self.base_query.clone(),
        }
    }
}

impl<A> fmt::Debug for TernaryFilter<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("TernaryFilter")
            .field("name", &self.name())
            .field("is_nullable", &self.is_nullable)
            .finish_non_exhaustive()
    }
}

/// Reads true from `true`, `1`, `"1"` or `"true"`, and false from `false`, `0`, `"0"` or
/// `"false"`. Returns `None` for anything else.
pub(crate) fn choice(value: &Value) -> Option<bool> {
    match value {
        Value::Bool(value) => Some(*value),
        Value::Number(number) => match number.as_u64() {
            Some(1) => Some(true),
            Some(0) => Some(false),
            _ => None,
        },
        Value::String(text) => match text.as_str() {
            "1" | "true" => Some(true),
            "0" | "false" => Some(false),
            _ => None,
        },
        _ => None,
    }
}

/// The select's text for a choice, which is also the value of its option.
pub(crate) fn choice_text(value: bool) -> Value {
    Value::String(u8::from(value).to_string())
}
