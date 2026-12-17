//! Equality filters for a resource's lists.

#[cfg(feature = "database")]
use std::any::TypeId;
use std::collections::BTreeSet;
use std::fmt;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::db::{self, Expr, IntoExpr};
#[cfg(feature = "database")]
use laravel::model::{Column, Field, Model};
#[cfg(feature = "database")]
use serde::de::DeserializeOwned;
use serde_json::Value;

use super::{AttributeName, IntoItems, Rule, invalid_selection};
use crate::forms::{Select, TextInput};
use crate::schemas::Component;

type Options = Arc<[(String, Value, String)]>;
#[cfg(feature = "database")]
type Bind = fn(&Value) -> laravel::Result<Expr>;

#[cfg(feature = "database")]
fn bind_typed<T: DeserializeOwned + IntoExpr>(value: &Value) -> laravel::Result<Expr> {
    // Try text first: codes such as "010" and "true" may themselves be strings.
    let parsed = T::deserialize(value).or_else(|error| {
        let Some(text) = value.as_str() else {
            return Err(error);
        };
        let scalar: Value = serde_json::from_str(text)?;
        if !matches!(scalar, Value::Bool(_) | Value::Number(_)) {
            return Err(error);
        }
        T::deserialize(&scalar).or_else(|error| match text {
            "0" | "1" => T::deserialize(Value::Bool(text == "1")),
            _ => Err(error),
        })
    })?;
    Ok(db::expr(parsed))
}

fn option_key(value: &Value) -> Option<String> {
    match value {
        Value::String(key) => Some(key.clone()),
        Value::Number(key) if !key.is_f64() => Some(key.to_string()),
        _ => None,
    }
}

/// A filter's field name, optionally supplied by a typed Laravel model column.
#[derive(Clone, Copy, Debug)]
pub struct FilterAttribute {
    field: AttributeName,
    #[cfg(feature = "database")]
    bind: Option<Bind>,
}

impl From<&'static str> for FilterAttribute {
    fn from(name: &'static str) -> Self {
        Self {
            field: name.into(),
            #[cfg(feature = "database")]
            bind: None,
        }
    }
}

#[cfg(feature = "database")]
impl<M: Model, T: DeserializeOwned + IntoExpr + 'static> From<Column<M, T>> for FilterAttribute {
    fn from(column: Column<M, T>) -> Self {
        Self {
            field: column.into(),
            bind: Some(bind_typed::<T>),
        }
    }
}

/// Matches a readable attribute against a scalar value.
#[derive(Debug)]
pub struct Filter<A> {
    name: FilterAttribute,
    attribute: Option<FilterAttribute>,
    options: Option<Arc<Rule<A, laravel::Result<Options>>>>,
    resolved: Option<Options>,
}

impl<A> Filter<A> {
    /// Matches the attribute of the same name. A column such as `Project::status`
    /// supplies both the Rust field name and the value type.
    #[must_use]
    pub fn new(name: impl Into<FilterAttribute>) -> Self {
        Self {
            name: name.into(),
            attribute: None,
            options: None,
            resolved: None,
        }
    }

    /// Identifies this filter when amending inherited filters.
    #[must_use]
    pub fn name(&self) -> &'static str {
        self.name.field.name
    }

    /// Maps the filter to another field name or typed model column.
    #[must_use]
    pub fn attribute(mut self, name: impl Into<FilterAttribute>) -> Self {
        self.attribute = Some(name.into());
        self
    }

    /// Restores the attribute and value type inferred by `new()`.
    #[must_use]
    pub fn without_attribute(mut self) -> Self {
        self.attribute = None;
        self
    }

    pub(crate) fn attribute_name(&self) -> &'static str {
        self.attribute.unwrap_or(self.name).field.name
    }

    #[cfg(feature = "database")]
    pub(super) fn validate<M: Model>(&self) -> laravel::Result<()> {
        self.name.field.resolve::<M>()?;
        if let Some(attribute) = self.attribute {
            attribute.field.resolve::<M>()?;
        }
        Ok(())
    }

    pub(super) fn options(&mut self, access: &A) -> laravel::Result<Option<&Options>> {
        if self.resolved.is_none()
            && let Some(options) = &self.options
        {
            self.resolved = Some((options.0)(access)?);
        }
        Ok(self.resolved.as_ref())
    }

    pub(crate) fn field(&mut self, access: &A) -> laravel::Result<Component> {
        let name = self.name();
        Ok(if let Some(options) = self.options(access)? {
            Select::new(name)
                .placeholder("All")
                .options(
                    options
                        .iter()
                        .map(|(key, _, label)| (key.clone(), label.clone()))
                        .collect::<Vec<_>>(),
                )
                .into()
        } else {
            TextInput::new(name).into()
        })
    }

    pub(crate) fn value<'a>(
        &'a mut self,
        access: &A,
        value: &'a Value,
    ) -> laravel::Result<&'a Value> {
        let name = self.name();
        let invalid = || invalid_selection(format!("filters.{name}"));
        if let Some(options) = self.options(access)? {
            let key = option_key(value).ok_or_else(invalid)?;
            return options
                .iter()
                .find(|(candidate, _, _)| candidate == &key)
                .map(|(_, value, _)| value)
                .ok_or_else(invalid);
        }
        match value {
            Value::Null | Value::Array(_) | Value::Object(_) => Err(invalid()),
            _ => Ok(value),
        }
    }

    #[cfg(feature = "database")]
    pub(super) fn binding<M: Model>(&self, field: &Field<M>) -> Option<(Bind, TypeId)> {
        let target = self.attribute.unwrap_or(self.name);
        target.bind.zip(target.field.value_type).or_else(|| {
            (field.name == M::META.key.name())
                .then_some((bind_typed::<M::Key> as Bind, TypeId::of::<M::Key>()))
        })
    }

    #[cfg(feature = "database")]
    pub(super) fn bind<M: Model>(
        &mut self,
        access: &A,
        field: &Field<M>,
        value: &Value,
    ) -> laravel::Result<Expr> {
        let name = self.name();
        let select = self.options.is_some();
        let binding = self.binding(field);
        let value = self.value(access, value)?;
        if let Some((bind, _)) = binding {
            return bind(value).map_err(|error| {
                if select {
                    error
                } else {
                    invalid_selection(format!("filters.{name}"))
                }
            });
        }
        match value {
            Value::String(text) => Ok(db::expr(text)),
            Value::Bool(value) => Ok(db::expr(value)),
            Value::Number(number) => number
                .as_i64()
                .map(db::expr)
                .or_else(|| number.as_u64().map(db::expr))
                .or_else(|| number.as_f64().map(db::expr))
                .ok_or_else(|| laravel::Error::msg("invalid resource filter number")),
            _ => Err(invalid_selection(format!("filters.{name}"))),
        }
    }
}

impl<A> Clone for Filter<A> {
    fn clone(&self) -> Self {
        Self {
            name: self.name,
            attribute: self.attribute,
            options: self.options.clone(),
            resolved: None,
        }
    }
}

/// An equality filter restricted to the string or integer keys of its options.
#[derive(Debug)]
pub struct SelectFilter<A>(Filter<A>);

impl<A> SelectFilter<A> {
    /// Accepts a name or column as in [`Filter::new()`], with no permitted options yet.
    #[must_use]
    pub fn new(name: impl Into<FilterAttribute>) -> Self {
        Self(Filter {
            options: Some(Arc::new(Rule(Box::new(|_| Ok(Options::default()))))),
            ..Filter::new(name)
        })
    }

    /// Maps the filter to another field name or typed model column.
    #[must_use]
    pub fn attribute(self, name: impl Into<FilterAttribute>) -> Self {
        Self(self.0.attribute(name))
    }

    /// Restores the attribute and value type inferred by `new()`.
    #[must_use]
    pub fn without_attribute(self) -> Self {
        Self(self.0.without_attribute())
    }

    /// Replaces the permitted keys and their labels. For a typed column, each
    /// key must deserialize to the column's value type.
    ///
    /// # Panics
    ///
    /// Panics if a fixed key isn't a string or integer.
    #[must_use]
    pub fn options<I, K, L, Kind>(mut self, options: impl IntoItems<A, I, Kind>) -> Self
    where
        I: IntoIterator<Item = (K, L)>,
        K: Into<Value>,
        L: Into<String>,
    {
        self.0.options = Some(Arc::new(options.collect_using(|options| {
            options
                .into_iter()
                .map(|(key, label)| {
                    let value = key.into();
                    let key = option_key(&value).ok_or_else(|| {
                        laravel::Error::msg("select filter keys must be strings or integers")
                    })?;
                    Ok((key, value, label.into()))
                })
                .collect::<laravel::Result<_>>()
        })));
        self
    }
}

impl<A> Clone for SelectFilter<A> {
    fn clone(&self) -> Self {
        Self(self.0.clone())
    }
}

impl<A> TryFrom<Filter<A>> for SelectFilter<A> {
    type Error = Filter<A>;

    fn try_from(filter: Filter<A>) -> Result<Self, Self::Error> {
        if filter.options.is_some() {
            Ok(Self(filter))
        } else {
            Err(filter)
        }
    }
}

impl<A> From<SelectFilter<A>> for Filter<A> {
    fn from(filter: SelectFilter<A>) -> Self {
        filter.0
    }
}

type Amend<A> = Box<dyn Fn(&A, Vec<Filter<A>>) -> Vec<Filter<A>> + Send + Sync>;

/// A replacement set of filters or a callback amending inherited filters.
pub struct Filters<A> {
    fixed: Vec<Filter<A>>,
    using: Option<Amend<A>>,
}

impl<A> Filters<A> {
    pub(super) fn resolve<'a>(
        mut layers: impl Iterator<Item = &'a Self>,
        access: &A,
    ) -> laravel::Result<Vec<Filter<A>>>
    where
        A: 'a,
    {
        let Some(filters) = layers.next() else {
            return Ok(Vec::new());
        };
        let filters = if let Some(amend) = &filters.using {
            amend(access, Self::resolve(layers, access)?)
        } else {
            filters.fixed.clone()
        };
        let mut names = BTreeSet::new();
        for filter in &filters {
            if filter.name().is_empty() || !names.insert(filter.name()) {
                return Err(laravel::Error::msg("invalid or duplicate resource filter"));
            }
        }
        Ok(filters)
    }
}

impl<A> fmt::Debug for Filters<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Filters").finish_non_exhaustive()
    }
}

impl<A, const N: usize> From<[Filter<A>; N]> for Filters<A> {
    fn from(filters: [Filter<A>; N]) -> Self {
        Vec::from(filters).into()
    }
}

impl<A> From<Vec<Filter<A>>> for Filters<A> {
    fn from(fixed: Vec<Filter<A>>) -> Self {
        Self { fixed, using: None }
    }
}

impl<A, F, I> From<F> for Filters<A>
where
    F: Fn(&A, Vec<Filter<A>>) -> I + Send + Sync + 'static,
    I: IntoIterator<Item = Filter<A>>,
{
    fn from(amend: F) -> Self {
        Self {
            fixed: Vec::new(),
            using: Some(Box::new(move |access, filters| {
                amend(access, filters).into_iter().collect()
            })),
        }
    }
}
