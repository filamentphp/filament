//! Equality filters for a resource's lists.

use std::any::TypeId;
use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::sync::Arc;

use laravel::db::{self, Expr, IntoExpr};
use laravel::model::{Column, Field, Model};
use serde::Deserialize;
use serde::de::DeserializeOwned;
use serde_json::Value;

type Options = BTreeMap<String, (Value, String)>;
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
    name: &'static str,
    column: Option<(TypeId, Bind)>,
}

impl From<&'static str> for FilterAttribute {
    fn from(name: &'static str) -> Self {
        Self { name, column: None }
    }
}

impl<M: Model, T: DeserializeOwned + IntoExpr> From<Column<M, T>> for FilterAttribute {
    fn from(column: Column<M, T>) -> Self {
        let mut fields = M::META
            .columns
            .iter()
            .filter(|field| field.name == column.name());
        let field = fields
            .next()
            .expect("a model column must belong to its model");
        assert!(
            fields.next().is_none(),
            "filter column [{}] maps to multiple model fields, use a field name instead",
            column.name()
        );

        Self {
            name: field.field,
            column: Some((TypeId::of::<M>(), |value| {
                Ok(db::expr(T::deserialize(value)?))
            })),
        }
    }
}

/// Matches a readable attribute against a scalar value.
#[derive(Clone, Debug)]
pub struct Filter {
    name: FilterAttribute,
    attribute: Option<FilterAttribute>,
    options: Option<Arc<Options>>,
}

impl Filter {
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
        self.name.name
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
        self.attribute.unwrap_or(self.name).name
    }

    pub(super) fn bind<M: Model>(&self, field: &Field<M>, value: &Value) -> laravel::Result<Expr> {
        let value = if let Some(options) = &self.options {
            let (key, _) = option_key(value)
                .and_then(|key| options.get(&key))
                .ok_or_else(|| laravel::Error::msg("invalid resource filter option"))?;
            key
        } else {
            value
        };

        match (value, self.attribute.unwrap_or(self.name).column) {
            (Value::Null | Value::Array(_) | Value::Object(_), _) => Err(laravel::Error::msg(
                "a resource filter needs a scalar value",
            )),
            (_, Some((_, bind))) => bind(value),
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

/// An equality filter restricted to the string or integer keys of its options.
#[derive(Clone, Debug)]
pub struct SelectFilter(Filter);

impl SelectFilter {
    /// Accepts a name or column as in [`Filter::new()`], with no permitted options yet.
    #[must_use]
    pub fn new(name: impl Into<FilterAttribute>) -> Self {
        Self(Filter {
            options: Some(Arc::default()),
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
    /// Panics if a key isn't a string or integer.
    #[must_use]
    pub fn options(
        mut self,
        options: impl IntoIterator<Item = (impl Into<Value>, impl Into<String>)>,
    ) -> Self {
        self.0.options = Some(Arc::new(
            options
                .into_iter()
                .map(|(key, label)| {
                    let value = key.into();
                    let key =
                        option_key(&value).expect("select filter keys must be strings or integers");
                    (key, (value, label.into()))
                })
                .collect(),
        ));
        self
    }
}

impl TryFrom<Filter> for SelectFilter {
    type Error = Filter;

    fn try_from(filter: Filter) -> Result<Self, Self::Error> {
        if filter.options.is_some() {
            Ok(Self(filter))
        } else {
            Err(filter)
        }
    }
}

impl From<SelectFilter> for Filter {
    fn from(filter: SelectFilter) -> Self {
        filter.0
    }
}

type Amend<A> = Box<dyn Fn(&A, Vec<Filter>) -> Vec<Filter> + Send + Sync>;

/// A replacement set of filters or a callback amending inherited filters.
pub struct Filters<A> {
    fixed: Vec<Filter>,
    using: Option<Amend<A>>,
}

impl<A> Filters<A> {
    pub(super) fn resolve<M: Model>(
        &self,
        access: &A,
        defaults: Option<&Self>,
    ) -> laravel::Result<Vec<Filter>> {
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
                if let Some((model, _)) = attribute.column
                    && model != TypeId::of::<M>()
                {
                    return Err(laravel::Error::msg(
                        "filter column must belong to the resource model",
                    ));
                }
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

impl<A, const N: usize> From<[Filter; N]> for Filters<A> {
    fn from(filters: [Filter; N]) -> Self {
        Vec::from(filters).into()
    }
}

impl<A> From<Vec<Filter>> for Filters<A> {
    fn from(fixed: Vec<Filter>) -> Self {
        Self { fixed, using: None }
    }
}

impl<A, F, I> From<F> for Filters<A>
where
    F: Fn(&A, Vec<Filter>) -> I + Send + Sync + 'static,
    I: IntoIterator<Item = Filter>,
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
