//! Named conditions and equality filters for a resource's lists.

mod filter;
mod filter_form;
mod indicator;
mod query_builder;

#[cfg(feature = "database")]
use std::any::{Any, TypeId};
use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::db::{self, Expr, IntoExpr};
#[cfg(feature = "database")]
use laravel::model::{Column, Field, Model};
use serde::Serialize;
#[cfg(feature = "database")]
use serde::de::DeserializeOwned;
use serde_json::Value;

use super::{AttributeName, IntoItems, Rule, invalid_selection};
use crate::forms::{Select, SelectOption, TextInput};
use crate::props::Prop;
use crate::schemas::Component;
use crate::{Attribute, Attributes};
pub use filter::Filter;
pub(crate) use filter_form::{FilterForm, InitialFilters, sent_input};
pub use indicator::Indicator;
pub use query_builder::QueryBuilder;

#[derive(Debug)]
pub(crate) enum FilterDefaults {
    All,
    Named(BTreeSet<String>),
}

impl FilterDefaults {
    pub(super) fn includes(&self, name: &str) -> bool {
        match self {
            Self::All => true,
            Self::Named(names) => names.contains(name),
        }
    }
}

type Options = Arc<[SelectOption]>;
type OptionRule<A> = Arc<Rule<A, laravel::Result<Options>>>;
#[cfg(feature = "database")]
type Bind = fn(&Value) -> laravel::Result<Expr>;

#[cfg(feature = "database")]
fn bind_typed<T: DeserializeOwned + IntoExpr + 'static>(value: &Value) -> laravel::Result<Expr> {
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

    // Serde can round a nonzero input to zero or infinity when narrowing to `f32`.
    let number = scalar::<f32>(&parsed)
        .map(f64::from)
        .or_else(|| scalar::<f64>(&parsed));
    if let Some(number) = number {
        let underflows = number == 0.0
            && match value {
                Value::String(text) => text
                    .bytes()
                    .take_while(|byte| !matches!(byte, b'e' | b'E'))
                    .any(|byte| matches!(byte, b'1'..=b'9')),
                _ => value.as_f64().is_some_and(|input| input != 0.0),
            };
        if !number.is_finite() || underflows {
            return Err(laravel::Error::msg("resource filter number out of range"));
        }
    }
    Ok(db::expr(parsed))
}

#[cfg(feature = "database")]
fn scalar<T: Copy + 'static>(value: &dyn Any) -> Option<T> {
    value
        .downcast_ref::<T>()
        .copied()
        .or_else(|| *value.downcast_ref::<Option<T>>()?)
}

fn option_key(value: &Value) -> Option<String> {
    match value {
        Value::String(key) => Some(key.clone()),
        Value::Number(key) if !key.is_f64() => Some(key.to_string()),
        _ => None,
    }
}

type FilterDefault<A> = Rule<A, laravel::Result<Option<String>>>;

/// A fixed filter key or a callback returning a key or `None`. `Kind` is inferred.
pub trait IntoFilterDefault<A, Kind> {
    #[doc(hidden)]
    fn into_filter_default(self) -> FilterDefault<A>;
}

impl<A, K, I: FilterValue<K>> IntoFilterDefault<A, (K,)> for I {
    fn into_filter_default(self) -> FilterDefault<A> {
        let value = self
            .filter_value()
            .unwrap_or_else(|error| panic!("{error}"));
        Rule::from(move |_: &A| Ok(Some(value.clone())))
    }
}

impl<A, K, I: FilterValue<K>, F: Fn(&A) -> I + Send + Sync + 'static> IntoFilterDefault<A, (K, I)>
    for F
{
    fn into_filter_default(self) -> FilterDefault<A> {
        Rule::from(move |access: &A| self(access).filter_value().map(Some))
    }
}

impl<A, K, I: FilterValue<K>, F: Fn(&A) -> Option<I> + Send + Sync + 'static>
    IntoFilterDefault<A, Option<(K, I)>> for F
{
    fn into_filter_default(self) -> FilterDefault<A> {
        Rule::from(move |access: &A| self(access).map(FilterValue::filter_value).transpose())
    }
}

trait FilterValue<Kind> {
    fn filter_value(self) -> laravel::Result<String>;
}

macro_rules! filter_defaults {
    ($($value:ty),+) => { $(
        impl FilterValue<()> for $value {
            fn filter_value(self) -> laravel::Result<String> {
                Ok(self.to_string())
            }
        }
    )+ };
}

filter_defaults!(
    &str, String, i8, i16, i32, i64, i128, isize, u8, u16, u32, u64, u128, usize
);

impl<T: laravel::Enum + Serialize> FilterValue<(T,)> for T {
    fn filter_value(self) -> laravel::Result<String> {
        option_key(&serde_json::to_value(self)?)
            .ok_or_else(|| laravel::Error::msg("filter defaults must be strings or integers"))
    }
}

/// A filter's field name, optionally supplied by a typed Laravel model column.
#[derive(Clone, Copy, Debug)]
pub struct FilterAttribute {
    pub(crate) field: AttributeName,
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
pub struct TextFilter<A> {
    name: FilterAttribute,
    attribute: Option<FilterAttribute>,
    #[cfg(feature = "database")]
    api_attribute: Option<FilterAttribute>,
    default: Option<Arc<FilterDefault<A>>>,
    options: Option<OptionRule<A>>,
    api_options: Option<OptionRule<A>>,
    resolved: Option<Options>,
    attribute_case: Option<Arc<Attribute>>,
}

impl<A> TextFilter<A> {
    /// Matches the attribute of the same name. A column such as `Project::status`
    /// supplies both the Rust field name and the value type.
    #[must_use]
    pub fn new(name: impl Into<FilterAttribute>) -> Self {
        Self {
            name: name.into(),
            attribute: None,
            #[cfg(feature = "database")]
            api_attribute: None,
            default: None,
            options: None,
            api_options: None,
            resolved: None,
            attribute_case: None,
        }
    }

    /// Matches the attribute that `case` describes, as [`TextFilter::new()`] does with its name
    /// or typed column.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let attribute = case.attribute();
        let mut filter = Self::new(attribute.filter_attribute());
        filter.attribute_case = Some(Arc::new(attribute));
        filter
    }

    /// The attribute definition [`TextFilter::from_attribute()`] built the filter from, or
    /// `None` for a filter built with [`TextFilter::new()`].
    #[must_use]
    pub fn attribute_case(&self) -> Option<&Attribute> {
        self.attribute_case.as_deref()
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

    /// Applies a value when the table first loads and when the user resets its filters.
    #[must_use]
    pub fn default<Kind>(mut self, value: impl IntoFilterDefault<A, Kind>) -> Self {
        self.default = Some(Arc::new(value.into_filter_default()));
        self
    }

    /// Removes the table's initial value.
    #[must_use]
    pub fn without_default(mut self) -> Self {
        self.default = None;
        self
    }

    pub(super) fn default_state(&self, access: &A) -> laravel::Result<Option<Value>> {
        let Some(default) = &self.default else {
            return Ok(None);
        };
        Ok((default.0)(access)?
            .filter(|key| !key.trim().is_empty())
            .map(Value::String))
    }

    pub(crate) fn attribute_name(&self) -> &'static str {
        self.attribute.unwrap_or(self.name).field.name
    }

    #[cfg(feature = "database")]
    pub(super) fn validate<M: Model>(&self) -> laravel::Result<()> {
        self.name.field.resolve::<M>()?;
        for attribute in self.attribute.into_iter().chain(self.api_attribute) {
            attribute.field.resolve::<M>()?;
        }
        Ok(())
    }

    pub(super) fn options(&mut self, access: &A) -> laravel::Result<Option<&Options>> {
        if self.resolved.is_none()
            && let Some(options) = self.api_options.as_ref().or(self.options.as_ref())
        {
            let mut options = (options.0)(access)?;
            if self.api_options.is_some()
                && let Some(limit) = &self.options
            {
                let allowed = (limit.0)(access)?;
                // Compare wire keys, but bind the source value (e.g. 7 rather than "7").
                let mut values = BTreeMap::new();
                for option in allowed.iter() {
                    values.entry(option.value()).or_insert(option.key());
                }
                options = options
                    .iter()
                    .filter_map(|option| {
                        let &key = values.get(option.value())?;
                        let mut option = option.clone();
                        option.key.clone_from(key);
                        Some(option)
                    })
                    .collect();
            }
            self.resolved = Some(options);
        }
        Ok(self.resolved.as_ref())
    }

    pub(crate) fn field(&mut self, access: &A) -> laravel::Result<Component> {
        let name = self.name();
        Ok(if let Some(options) = self.options(access)? {
            Select::new(name)
                .placeholder(Prop::translated(
                    "filament-tables::table.filters.select.placeholder",
                ))
                .options(options.to_vec())
                .into()
        } else {
            TextInput::new(name).into()
        })
    }

    /// Returns `None` if a select option is no longer available.
    pub(super) fn value<'a>(
        &'a mut self,
        access: &A,
        value: &'a Value,
    ) -> laravel::Result<Option<&'a Value>> {
        let name = self.name();
        let invalid = || invalid_selection(format!("filters.{name}"));
        let bind_option = self.options.is_some();
        if let Some(options) = self.options(access)? {
            let key = option_key(value).ok_or_else(invalid)?;
            return Ok(options
                .iter()
                .find(|option| option.value() == key)
                .map(|option| if bind_option { option.key() } else { value }));
        }
        match value {
            Value::Null | Value::Array(_) | Value::Object(_) => Err(invalid()),
            _ => Ok(Some(value)),
        }
    }

    #[cfg(feature = "database")]
    pub(super) fn input_binding<M: Model>(&self, field: &Field<M>) -> Option<(Bind, TypeId)> {
        if let Some(binding) = self.binding(field) {
            // A source select binds its native option, not the string key.
            return self.options.is_none().then_some(binding);
        }
        let target = self.api_attribute?;
        target.bind.zip(target.field.value_type)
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
        // An additional typed API constraint checks the HTTP input, never the
        // source's native option value. Only the source binds the query.
        if binding.is_none()
            && let Some((check, _)) = self.input_binding(field)
        {
            check(value).map_err(|_| invalid_selection(format!("filters.{name}")))?;
        }
        let value = self
            .value(access, value)?
            .ok_or_else(|| invalid_selection(format!("filters.{name}")))?;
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

impl<A> Clone for TextFilter<A> {
    fn clone(&self) -> Self {
        Self {
            name: self.name,
            attribute: self.attribute,
            #[cfg(feature = "database")]
            api_attribute: self.api_attribute,
            default: self.default.clone(),
            options: self.options.clone(),
            api_options: self.api_options.clone(),
            resolved: None,
            attribute_case: self.attribute_case.clone(),
        }
    }
}

/// A key and label or one of an enum's variants for [`SelectFilter::options`].
pub trait IntoFilterOption {
    #[doc(hidden)]
    fn into_filter_option(self) -> laravel::Result<SelectOption>;
}

impl<K: Into<Value>, L: Into<String>> IntoFilterOption for (K, L) {
    fn into_filter_option(self) -> laravel::Result<SelectOption> {
        let key = self.0.into();
        if option_key(&key).is_none() {
            return Err(laravel::Error::msg(
                "select filter keys must be strings or integers",
            ));
        }
        Ok(SelectOption::new(key, self.1.into()))
    }
}

impl<T: laravel::Enum + Clone + Into<SelectOption>> IntoFilterOption for &T {
    fn into_filter_option(self) -> laravel::Result<SelectOption> {
        self.clone().into().into_filter_option()
    }
}

impl IntoFilterOption for SelectOption {
    fn into_filter_option(self) -> laravel::Result<SelectOption> {
        if option_key(self.key()).is_none() {
            return Err(laravel::Error::msg(
                "select filter keys must be strings or integers",
            ));
        }
        Ok(self)
    }
}

/// An equality filter restricted to the string or integer keys of its options.
#[derive(Debug)]
pub struct SelectFilter<A>(pub(crate) TextFilter<A>);

impl<A> SelectFilter<A> {
    /// Accepts a name or column as in [`TextFilter::new()`], with no permitted options yet.
    #[must_use]
    pub fn new(name: impl Into<FilterAttribute>) -> Self {
        Self(TextFilter {
            options: Some(Arc::new(Rule(Box::new(|_| Ok(Options::default())), None))),
            ..TextFilter::new(name)
        })
    }

    /// Matches the attribute that `case` describes, as [`TextFilter::from_attribute()`] does,
    /// permitting its options when they're a fixed list of string or integer values without
    /// groups, leaving out disabled options. Otherwise it permits no options, as
    /// [`SelectFilter::new()`] does.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let attribute = case.attribute();
        // An options callback or expression takes the form's context, which filtering a list
        // doesn't have.
        let options: Vec<_> = attribute
            .option_list()
            .and_then(Prop::value)
            .filter(|options| {
                options
                    .iter()
                    .all(|option| option.options().is_none() && option_key(option.key()).is_some())
            })
            .into_iter()
            .flatten()
            .filter(|option| !option.is_disabled())
            .cloned()
            .collect();
        let mut filter = Self::new(attribute.filter_attribute()).options(options);
        filter.0.attribute_case = Some(Arc::new(attribute));
        filter
    }

    /// The attribute definition [`SelectFilter::from_attribute()`] built the filter from, or
    /// `None` for a filter built with [`SelectFilter::new()`].
    #[must_use]
    pub fn attribute_case(&self) -> Option<&Attribute> {
        self.0.attribute_case()
    }

    /// Identifies this filter when amending inherited filters.
    #[must_use]
    pub fn name(&self) -> &'static str {
        self.0.name()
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

    /// Selects an available option when the table first loads and when the user resets its filters.
    #[must_use]
    pub fn default<Kind>(self, value: impl IntoFilterDefault<A, Kind>) -> Self {
        Self(self.0.default(value))
    }

    /// Removes the table's initial selection.
    #[must_use]
    pub fn without_default(self) -> Self {
        Self(self.0.without_default())
    }

    /// Replaces the permitted keys and their labels. For a typed column, each
    /// key must deserialize to the column's value type.
    ///
    /// # Panics
    ///
    /// Panics if a fixed key isn't a string or integer.
    #[must_use]
    pub fn options<I, Kind>(mut self, options: impl IntoItems<A, I, Kind>) -> Self
    where
        I: IntoIterator<Item: IntoFilterOption>,
    {
        self.0.options = Some(Arc::new(options.collect_using(|options| {
            options
                .into_iter()
                .map(IntoFilterOption::into_filter_option)
                .filter(|option| !option.as_ref().is_ok_and(SelectOption::is_disabled))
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

impl<A> TryFrom<BaseFilter<A>> for SelectFilter<A> {
    type Error = BaseFilter<A>;

    fn try_from(filter: BaseFilter<A>) -> Result<Self, Self::Error> {
        match filter {
            BaseFilter::Select(filter) => Ok(filter),
            other => Err(other),
        }
    }
}

/// A filter in a list, including inherited definitions.
#[derive(Debug)]
pub enum BaseFilter<A> {
    /// A named condition, optionally with a form.
    Filter(Filter<A>),
    /// Nested groups of conditions on readable attributes.
    QueryBuilder(QueryBuilder<A>),
    /// An exact match against an attribute.
    Text(TextFilter<A>),
    /// An exact match limited to select options.
    Select(SelectFilter<A>),
}

impl<A> BaseFilter<A> {
    /// Identifies this filter when amending inherited filters.
    #[must_use]
    pub fn name(&self) -> &'static str {
        match self {
            Self::Filter(filter) => filter.name(),
            Self::QueryBuilder(filter) => filter.name(),
            Self::Text(filter) | Self::Select(SelectFilter(filter)) => filter.name(),
        }
    }

    /// The attribute match of a text or select filter.
    pub(crate) fn comparison(&self) -> Option<&TextFilter<A>> {
        match self {
            Self::Filter(_) | Self::QueryBuilder(_) => None,
            Self::Text(filter) | Self::Select(SelectFilter(filter)) => Some(filter),
        }
    }

    pub(crate) fn comparison_mut(&mut self) -> Option<&mut TextFilter<A>> {
        match self {
            Self::Filter(_) | Self::QueryBuilder(_) => None,
            Self::Text(filter) | Self::Select(SelectFilter(filter)) => Some(filter),
        }
    }
}

impl<A> Clone for BaseFilter<A> {
    fn clone(&self) -> Self {
        match self {
            Self::Filter(filter) => Self::Filter(filter.clone()),
            Self::QueryBuilder(filter) => Self::QueryBuilder(filter.clone()),
            Self::Text(filter) => Self::Text(filter.clone()),
            Self::Select(filter) => Self::Select(filter.clone()),
        }
    }
}

impl<A> From<Filter<A>> for BaseFilter<A> {
    fn from(filter: Filter<A>) -> Self {
        Self::Filter(filter)
    }
}

impl<A> From<QueryBuilder<A>> for BaseFilter<A> {
    fn from(filter: QueryBuilder<A>) -> Self {
        Self::QueryBuilder(filter)
    }
}

impl<A> From<TextFilter<A>> for BaseFilter<A> {
    fn from(filter: TextFilter<A>) -> Self {
        Self::Text(filter)
    }
}

impl<A> From<SelectFilter<A>> for BaseFilter<A> {
    fn from(filter: SelectFilter<A>) -> Self {
        Self::Select(filter)
    }
}

type Amend<A> = Box<dyn Fn(&A, Vec<BaseFilter<A>>) -> Vec<BaseFilter<A>> + Send + Sync>;

/// A replacement set of filters or a callback amending inherited filters.
pub struct Filters<A> {
    fixed: Vec<BaseFilter<A>>,
    using: Option<Amend<A>>,
}

impl<A> Filters<A> {
    pub(super) fn resolve<'a>(
        mut layers: impl Iterator<Item = &'a Self>,
        access: &A,
    ) -> laravel::Result<Vec<BaseFilter<A>>>
    where
        A: 'a,
    {
        let Some(filters) = layers.next() else {
            return Ok(Vec::new());
        };
        filters.apply(access, || Self::resolve(layers, access))
    }

    fn apply(
        &self,
        access: &A,
        inherited: impl FnOnce() -> laravel::Result<Vec<BaseFilter<A>>>,
    ) -> laravel::Result<Vec<BaseFilter<A>>> {
        let filters = if let Some(amend) = &self.using {
            amend(access, inherited()?)
        } else {
            self.fixed.clone()
        };
        let mut names = BTreeSet::new();
        for filter in &filters {
            if filter.name().is_empty() || !names.insert(filter.name()) {
                return Err(laravel::Error::msg("invalid or duplicate resource filter"));
            }
        }
        Ok(filters)
    }

    #[cfg(feature = "database")]
    pub(super) fn narrow_source(
        &self,
        allowed: &mut [BaseFilter<A>],
        access: &A,
    ) -> laravel::Result<Vec<BaseFilter<A>>> {
        let mut selected = self.apply(access, || Ok(allowed.to_vec()))?;
        let unsupported =
            || laravel::Error::msg("source filters may only narrow existing filters and options");
        for filter in &mut selected {
            let source = allowed
                .iter_mut()
                .find(|candidate| candidate.name() == filter.name())
                .ok_or_else(unsupported)?;
            if std::mem::discriminant(source) != std::mem::discriminant(filter) {
                return Err(unsupported());
            }
            if let (Some(choice), Some(original)) =
                (filter.comparison_mut(), source.comparison_mut())
            {
                if choice.attribute_name() != original.attribute_name() {
                    return Err(unsupported());
                }
                if let (Some(options), Some(limit)) = (&choice.options, &original.options)
                    && !Arc::ptr_eq(options, limit)
                {
                    let options = choice.options(access)?.ok_or_else(unsupported)?;
                    let limit = original.options(access)?.ok_or_else(unsupported)?;
                    if options
                        .iter()
                        .any(|option| !limit.iter().any(|allowed| allowed.key() == option.key()))
                    {
                        return Err(unsupported());
                    }
                }
                choice.attribute_case.clone_from(&original.attribute_case);
            } else {
                filter.clone_from(source);
            }
        }
        Ok(selected)
    }

    pub(super) fn restricted_to(
        &self,
        allowed: &[BaseFilter<A>],
        access: &A,
    ) -> laravel::Result<Vec<BaseFilter<A>>> {
        let filters = self.apply(access, || Ok(allowed.to_vec()))?;
        let sources: BTreeMap<_, _> = allowed
            .iter()
            .map(|filter| (filter.name(), filter))
            .collect();
        Ok(filters
            .into_iter()
            .filter_map(|filter| {
                let source = sources.get(filter.name())?;
                if let BaseFilter::Filter(condition) = source {
                    return matches!(filter, BaseFilter::Filter(_))
                        .then(|| BaseFilter::Filter(condition.clone()));
                }
                if let BaseFilter::QueryBuilder(builder) = source {
                    return matches!(filter, BaseFilter::QueryBuilder(_))
                        .then(|| BaseFilter::QueryBuilder(builder.clone()));
                }
                let (
                    Some(source),
                    BaseFilter::Text(mut filter) | BaseFilter::Select(SelectFilter(mut filter)),
                ) = (source.comparison(), filter)
                else {
                    return None;
                };
                if source.attribute_name() != filter.attribute_name() {
                    return None;
                }
                #[cfg(feature = "database")]
                {
                    filter.api_attribute = Some(filter.attribute.unwrap_or(filter.name));
                    filter.attribute = Some(source.attribute.unwrap_or(source.name));
                }
                // An API select narrows the inputs, but only a source select supplies
                // a native option value. Inherited options share the same loader.
                filter.api_options = filter.options.take().filter(|options| {
                    source
                        .options
                        .as_ref()
                        .is_none_or(|limit| !Arc::ptr_eq(options, limit))
                });
                filter.options.clone_from(&source.options);
                Some(if filter.options.is_some() {
                    BaseFilter::Select(SelectFilter(filter))
                } else {
                    BaseFilter::Text(filter)
                })
            })
            .collect())
    }
}

impl<A> fmt::Debug for Filters<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Filters").finish_non_exhaustive()
    }
}

impl<A, F: Into<BaseFilter<A>>, const N: usize> From<[F; N]> for Filters<A> {
    fn from(filters: [F; N]) -> Self {
        filters
            .into_iter()
            .map(Into::into)
            .collect::<Vec<_>>()
            .into()
    }
}

impl<A> From<Vec<BaseFilter<A>>> for Filters<A> {
    fn from(fixed: Vec<BaseFilter<A>>) -> Self {
        Self { fixed, using: None }
    }
}

// Mixed filter types go in a tuple, since the items of an array share one type.
macro_rules! filters {
    ($($item:ident $index:tt),+) => {
        impl<A, $($item: Into<BaseFilter<A>>),+> From<($($item,)+)> for Filters<A> {
            fn from(filters: ($($item,)+)) -> Self {
                vec![$(filters.$index.into()),+].into()
            }
        }
    };
}

filters!(B 0);
filters!(B 0, C 1);
filters!(B 0, C 1, D 2);
filters!(B 0, C 1, D 2, E 3);
filters!(B 0, C 1, D 2, E 3, F 4);
filters!(B 0, C 1, D 2, E 3, F 4, G 5);
filters!(B 0, C 1, D 2, E 3, F 4, G 5, H 6);
filters!(B 0, C 1, D 2, E 3, F 4, G 5, H 6, I 7);
filters!(B 0, C 1, D 2, E 3, F 4, G 5, H 6, I 7, J 8);
filters!(B 0, C 1, D 2, E 3, F 4, G 5, H 6, I 7, J 8, K 9);
filters!(B 0, C 1, D 2, E 3, F 4, G 5, H 6, I 7, J 8, K 9, L 10);
filters!(B 0, C 1, D 2, E 3, F 4, G 5, H 6, I 7, J 8, K 9, L 10, N 11);

impl<A, F, I> From<F> for Filters<A>
where
    F: Fn(&A, Vec<BaseFilter<A>>) -> I + Send + Sync + 'static,
    I: IntoIterator<Item = BaseFilter<A>>,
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
