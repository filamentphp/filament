//! Equality filters for a resource's lists.

use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::sync::Arc;

use laravel::db::{self, Expr, IntoExpr};
use laravel::model::{Column, Field, Model};
use serde::Deserialize;
use serde::de::DeserializeOwned;
use serde_json::Value;

use super::{AttributeName, IntoItems, Rule};

type Options = Arc<BTreeMap<String, (Value, String)>>;
type Bind = fn(&Value) -> laravel::Result<Expr>;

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
    bind: Option<Bind>,
}

impl From<&'static str> for FilterAttribute {
    fn from(name: &'static str) -> Self {
        Self {
            field: name.into(),
            bind: None,
        }
    }
}

impl<M: Model, T: DeserializeOwned + IntoExpr> From<Column<M, T>> for FilterAttribute {
    fn from(column: Column<M, T>) -> Self {
        Self {
            field: column.into(),
            bind: Some(|value| Ok(db::expr(T::deserialize(value)?))),
        }
    }
}

/// Matches a readable attribute against a scalar value.
#[derive(Debug)]
pub struct Filter<A> {
    name: FilterAttribute,
    attribute: Option<FilterAttribute>,
    options: Option<Arc<Rule<A, laravel::Result<Options>>>>,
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

    pub(super) fn attribute_name(&self) -> &'static str {
        self.attribute.unwrap_or(self.name).field.name
    }

    pub(super) fn bind<M: Model>(
        &self,
        access: &A,
        field: &Field<M>,
        value: &Value,
    ) -> laravel::Result<Expr> {
        let resolved;
        let value = if let Some(options) = &self.options {
            resolved = (options.0)(access)?;
            let (key, _) = option_key(value)
                .and_then(|key| resolved.get(&key))
                .ok_or_else(|| laravel::Error::msg("invalid resource filter option"))?;
            key
        } else {
            value
        };

        match (value, self.attribute.unwrap_or(self.name).bind) {
            (Value::Null | Value::Array(_) | Value::Object(_), _) => Err(laravel::Error::msg(
                "a resource filter needs a scalar value",
            )),
            (_, Some(bind)) => bind(value),
            (_, None) if field.name == M::META.key.name() => {
                Ok(db::expr(M::Key::deserialize(value)?))
            }
            (Value::String(text), None) => Ok(db::expr(text)),
            (Value::Bool(value), None) => Ok(db::expr(value)),
            (Value::Number(number), None) => number
                .as_i64()
                .map(db::expr)
                .or_else(|| number.as_u64().map(db::expr))
                .or_else(|| number.as_f64().map(db::expr))
                .ok_or_else(|| laravel::Error::msg("invalid resource filter number")),
        }
    }
}

impl<A> Clone for Filter<A> {
    fn clone(&self) -> Self {
        Self {
            name: self.name,
            attribute: self.attribute,
            options: self.options.clone(),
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
                    Ok((key, (value, label.into())))
                })
                .collect::<laravel::Result<_>>()
                .map(Arc::new)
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
    pub(super) fn resolve<M: Model>(
        &self,
        access: &A,
        defaults: Option<&Self>,
    ) -> laravel::Result<Vec<Filter<A>>> {
        let filters = if let Some(amend) = &self.using {
            let inherited = defaults
                .map(|filters| filters.resolve::<M>(access, None))
                .transpose()?
                .unwrap_or_default();
            amend(access, inherited)
        } else {
            self.fixed.clone()
        };
        let mut names = BTreeSet::new();
        for filter in &filters {
            if filter.name().is_empty() || !names.insert(filter.name()) {
                return Err(laravel::Error::msg("invalid or duplicate resource filter"));
            }
            for attribute in [Some(filter.name), filter.attribute].into_iter().flatten() {
                attribute.field.resolve::<M>()?;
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
