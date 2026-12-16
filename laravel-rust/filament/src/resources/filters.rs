//! Equality filters for a resource's lists.

use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::sync::Arc;

use serde_json::Value;

type Options = BTreeMap<String, (Value, String)>;

fn option_key(value: &Value) -> Option<String> {
    match value {
        Value::String(key) => Some(key.clone()),
        Value::Number(key) if !key.is_f64() => Some(key.to_string()),
        _ => None,
    }
}

/// Matches a readable attribute against a scalar value.
#[derive(Clone, Debug)]
pub struct Filter {
    name: &'static str,
    attribute: &'static str,
    options: Option<Arc<Options>>,
}

impl Filter {
    /// Matches the attribute of the same name by default.
    #[must_use]
    pub fn new(name: &'static str) -> Self {
        Self {
            name,
            attribute: name,
            options: None,
        }
    }

    /// Identifies this filter when amending inherited filters.
    #[must_use]
    pub fn name(&self) -> &'static str {
        self.name
    }

    /// Maps the filter to another attribute.
    #[must_use]
    pub fn attribute(mut self, name: &'static str) -> Self {
        self.attribute = name;
        self
    }

    /// Restores the attribute of the same name.
    #[must_use]
    pub fn without_attribute(mut self) -> Self {
        self.attribute = self.name;
        self
    }

    pub(super) fn target<'a>(
        &'a self,
        value: &'a Value,
    ) -> laravel::Result<(&'static str, &'a Value)> {
        let Some(options) = &self.options else {
            return Ok((self.attribute, value));
        };
        let (key, _) = option_key(value)
            .and_then(|key| options.get(&key))
            .ok_or_else(|| laravel::Error::msg("invalid resource filter option"))?;
        Ok((self.attribute, key))
    }
}

/// An equality filter restricted to the string or integer keys of its options.
#[derive(Clone, Debug)]
pub struct SelectFilter(Filter);

impl SelectFilter {
    /// Starts with no permitted options.
    #[must_use]
    pub fn new(name: &'static str) -> Self {
        Self(Filter {
            options: Some(Arc::default()),
            ..Filter::new(name)
        })
    }

    /// Maps the filter to another attribute.
    #[must_use]
    pub fn attribute(self, name: &'static str) -> Self {
        Self(self.0.attribute(name))
    }

    /// Restores the attribute of the same name.
    #[must_use]
    pub fn without_attribute(self) -> Self {
        Self(self.0.without_attribute())
    }

    /// Replaces the permitted keys and their labels.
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
    pub(super) fn resolve(
        &self,
        access: &A,
        defaults: Option<&Self>,
    ) -> laravel::Result<Vec<Filter>> {
        let filters = if let Some(amend) = &self.using {
            let inherited = defaults
                .map(|filters| filters.resolve(access, None))
                .transpose()?
                .unwrap_or_default();
            amend(access, inherited)
        } else {
            self.fixed.clone()
        };
        let mut names = BTreeSet::new();
        for filter in &filters {
            if filter.name.is_empty() || !names.insert(filter.name) {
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
