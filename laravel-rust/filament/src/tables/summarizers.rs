//! Summaries of a list's records, such as sums and ranges, shown under table columns.

mod format;
mod range;

#[cfg(feature = "database")]
use std::any::Any;
use std::fmt;
use std::future::Future;

#[cfg(feature = "database")]
use laravel::db::{Builder, Expr};
#[cfg(feature = "database")]
use laravel::model::Model;
#[cfg(feature = "database")]
use laravel_database::db::BuilderInternals;
use serde::Serialize;
use serde_json::{Map, Value};

use super::ListOptions;
use crate::Context;
#[cfg(feature = "database")]
use crate::forms::BoxFuture;
use crate::forms::CallbackFuture;
use crate::resources::{Record, Rule};
pub(crate) use format::{Formatting, localized_number};
use range::{RangeFormat, RangeSettings};

#[cfg(feature = "database")]
type Using<A> = Box<
    dyn Fn(&A, Box<dyn Any + Send>, Expr) -> laravel::Result<BoxFuture<'static, Value>>
        + Send
        + Sync,
>;
#[cfg(feature = "database")]
type Narrow<A> = Box<dyn Fn(&A, &mut dyn Any) -> laravel::Result<()> + Send + Sync>;
type UsingRecords =
    Box<dyn Fn(Context, ListOptions, SummaryScope) -> CallbackFuture<Value> + Send + Sync>;

/// The records a summary of [`Table::records()`](super::Table::records) covers.
#[derive(Clone, Debug)]
pub enum SummaryScope {
    /// Every record the callback matches.
    All,
    /// The records on the current page.
    Page(Vec<Record<String>>),
}

pub(crate) enum Kind<A> {
    Custom,
    Count,
    Sum,
    Average,
    Range(RangeSettings<A>),
}

/// The settings every summarizer shares.
#[doc(hidden)]
pub struct Settings<A> {
    pub(crate) id: Option<String>,
    pub(crate) kind: Kind<A>,
    #[cfg(feature = "database")]
    using: Option<Using<A>>,
    using_records: Option<UsingRecords>,
    #[cfg(feature = "database")]
    query: Option<Narrow<A>>,
    hidden: Option<Rule<A, bool>>,
    visible: Option<Rule<A, bool>>,
    label: Option<Rule<A, String>>,
    label_hidden: Option<Rule<A, bool>>,
    pub(crate) formatting: Formatting<A>,
}

impl<A> Settings<A> {
    fn new(kind: Kind<A>) -> Self {
        let numeric = matches!(kind, Kind::Count | Kind::Sum | Kind::Average);
        let mut formatting = Formatting::default();
        if numeric {
            formatting.numeric();
        }
        Self {
            id: None,
            kind,
            #[cfg(feature = "database")]
            using: None,
            using_records: None,
            #[cfg(feature = "database")]
            query: None,
            hidden: None,
            visible: None,
            label: None,
            label_hidden: None,
            formatting,
        }
    }

    /// The ID a summary of `attribute` has without `id()`, such as `total_sum`.
    pub(crate) fn default_id(&self, attribute: &str) -> String {
        let name = match self.kind {
            Kind::Custom => "summarizer",
            Kind::Count => "count",
            Kind::Sum => "sum",
            Kind::Average => "average",
            Kind::Range(_) => "range",
        };
        format!("{}_{name}", attribute.replace('.', "_"))
    }

    pub(crate) fn is_hidden(&self, access: &A) -> bool {
        self.hidden.as_ref().is_some_and(|rule| (rule.0)(access))
            || self.visible.as_ref().is_some_and(|rule| !(rule.0)(access))
    }

    // A range's minimal difference and the formatting of its endpoints replace each other.
    fn reset_range_format(&mut self) {
        if let Kind::Range(range) = &mut self.kind {
            range.format = RangeFormat::Endpoints;
        }
    }

    /// Whether the summary runs in its own query instead of with the other built-in summaries.
    #[cfg(feature = "database")]
    pub(crate) fn is_separate(&self) -> bool {
        self.query.is_some() || self.using.is_some()
    }

    #[cfg(feature = "database")]
    pub(crate) fn has_using(&self) -> bool {
        self.using.is_some()
    }

    /// The JSON schema of the summary's raw value. A custom calculation may return any value.
    #[cfg(feature = "database")]
    pub(crate) fn api_schema(&self) -> Value {
        if self.using.is_some() {
            return Value::Object(Map::new());
        }
        match self.kind {
            Kind::Count => serde_json::json!({"type": "integer", "minimum": 0}),
            Kind::Sum | Kind::Average => serde_json::json!({"type": ["number", "null"]}),
            Kind::Range(_) => serde_json::json!({"type": "array", "minItems": 2, "maxItems": 2}),
            Kind::Custom => Value::Object(Map::new()),
        }
    }

    pub(crate) fn has_using_records(&self) -> bool {
        self.using_records.is_some()
    }

    /// Applies `query()` to the summarized records.
    #[cfg(feature = "database")]
    pub(crate) fn narrow<M: Model>(
        &self,
        access: &A,
        query: &mut Builder<M>,
    ) -> laravel::Result<()> {
        match &self.query {
            Some(narrow) => narrow(access, query),
            None => Ok(()),
        }
    }

    /// Runs `using()` over the summarized records.
    #[cfg(feature = "database")]
    pub(crate) async fn calculate<M: Model>(
        &self,
        access: &A,
        query: Builder<M>,
        column: Expr,
    ) -> laravel::Result<Value> {
        let using = self.using.as_ref().expect("a custom calculation");
        using(access, Box::new(query), column)?.await
    }

    pub(crate) async fn calculate_records(
        &self,
        context: Context,
        options: ListOptions,
        scope: SummaryScope,
    ) -> laravel::Result<Value> {
        let using = self.using_records.as_ref().expect("a records calculation");
        using(context, options, scope).await
    }

    /// The label and formatted value under a column.
    pub(crate) fn render(&self, access: &A, state: &Value) -> laravel::Result<Map<String, Value>> {
        let mut props = Map::new();
        let label = match &self.label {
            Some(label) => Some((label.0)(access)).filter(|label| !label.is_empty()),
            None => self.default_label(),
        };
        if let Some(label) = label {
            props.insert("label".to_owned(), label.into());
        }
        if self
            .label_hidden
            .as_ref()
            .is_some_and(|rule| (rule.0)(access))
        {
            props.insert("labelHidden".to_owned(), true.into());
        }
        if let Kind::Range(range) = &self.kind {
            let endpoints = match state {
                Value::Array(values) => [
                    values.first().cloned().unwrap_or_default(),
                    values.get(1).cloned().unwrap_or_default(),
                ],
                _ => [Value::Null, Value::Null],
            };
            let range = range.format(access, &self.formatting, &endpoints)?;
            if range.is_empty() {
                // An empty range shows the placeholder.
                props.extend(self.formatting.format(access, &Value::Null)?);
            } else {
                props.insert("range".to_owned(), range.into());
            }
            return Ok(props);
        }
        props.extend(self.formatting.format(access, state)?);
        Ok(props)
    }

    fn default_label(&self) -> Option<String> {
        let key = match self.kind {
            Kind::Count => "count",
            Kind::Sum => "sum",
            Kind::Average => "average",
            Kind::Custom | Kind::Range(_) => return None,
        };
        Some(crate::localization::get(&format!(
            "filament-tables::table.summary.summarizers.{key}.label"
        )))
    }
}

impl<A> fmt::Debug for Settings<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Summarizer")
            .field("id", &self.id)
            .finish_non_exhaustive()
    }
}

/// One summarizer, or several in an array, `Vec` or mixed tuple, for
/// [`RecordList::summarize()`](crate::resources::RecordList::summarize).
pub trait IntoSummarizers<A, Shape> {
    #[doc(hidden)]
    fn into_summarizers(self) -> Vec<Settings<A>>;
}

/// A summarizer for [`IntoSummarizers`].
pub trait IntoSummarizer<A> {
    #[doc(hidden)]
    fn into_summarizer(self) -> Settings<A>;
}

impl<A, T: IntoSummarizer<A>> IntoSummarizers<A, ()> for T {
    fn into_summarizers(self) -> Vec<Settings<A>> {
        vec![self.into_summarizer()]
    }
}

impl<A, T: IntoSummarizer<A>, const N: usize> IntoSummarizers<A, [T; N]> for [T; N] {
    fn into_summarizers(self) -> Vec<Settings<A>> {
        self.into_iter()
            .map(IntoSummarizer::into_summarizer)
            .collect()
    }
}

impl<A, T: IntoSummarizer<A>> IntoSummarizers<A, Vec<T>> for Vec<T> {
    fn into_summarizers(self) -> Vec<Settings<A>> {
        self.into_iter()
            .map(IntoSummarizer::into_summarizer)
            .collect()
    }
}

macro_rules! summarizer_tuples {
    ($(($($item:ident $index:tt),+)),+) => { $(
        impl<A, $($item: IntoSummarizer<A>),+> IntoSummarizers<A, ($($item,)+)> for ($($item,)+) {
            fn into_summarizers(self) -> Vec<Settings<A>> {
                vec![$(self.$index.into_summarizer()),+]
            }
        }
    )+ };
}

summarizer_tuples!(
    (B 0, C 1),
    (B 0, C 1, D 2),
    (B 0, C 1, D 2, E 3),
    (B 0, C 1, D 2, E 3, F 4),
    (B 0, C 1, D 2, E 3, F 4, G 5),
    (B 0, C 1, D 2, E 3, F 4, G 5, H 6),
    (B 0, C 1, D 2, E 3, F 4, G 5, H 6, I 7)
);

macro_rules! summarizers {
    ($($(#[$meta:meta])* $name:ident => $kind:expr),+ $(,)?) => { $(
        $(#[$meta])*
        pub struct $name<A = Context> {
            settings: Settings<A>,
        }

        impl<A> $name<A> {
            /// Starts the summarizer. Its ID defaults to the attribute and the summarizer's name.
            #[must_use]
            pub fn new() -> Self {
                Self { settings: Settings::new($kind) }
            }

            /// Replaces the summary's ID, which a later summary with the same ID replaces.
            #[must_use]
            pub fn id(mut self, id: impl Into<String>) -> Self {
                self.settings.id = Some(id.into());
                self
            }

            /// Narrows the records the summary covers. The callback receives a query of the
            /// summarized records, named after the model's table.
            ///
            /// The callback may only add conditions to the query it receives.
            #[cfg(feature = "database")]
            #[must_use]
            pub fn query<M: Model>(
                mut self,
                narrow: impl Fn(&A, Builder<M>) -> Builder<M> + Send + Sync + 'static,
            ) -> Self {
                self.settings.query = Some(Box::new(move |access, query| {
                    let query = query.downcast_mut::<Builder<M>>().ok_or_else(|| {
                        laravel::Error::msg("summary query belongs to a different model")
                    })?;
                    let narrowed = narrow(access, query.clone());
                    // Only adding conditions keeps the summary within the scoped records, so
                    // rebuild the query from the conditions the callback added and reject any
                    // other change, such as a join, grouping or limit.
                    let added = narrowed
                        .filters()
                        .get(query.filters().len()..)
                        .unwrap_or_default();
                    let rebuilt = added
                        .iter()
                        .fold(query.clone(), |rebuilt, condition| rebuilt.filter(condition.clone()));
                    let (expected, actual) = (rebuilt.to_sql()?, narrowed.to_sql()?);
                    if expected.text() != actual.text() || expected.bindings() != actual.bindings() {
                        return Err(laravel::Error::msg(
                            "a summary query() callback may only add conditions",
                        ));
                    }
                    *query = rebuilt;
                    Ok(())
                }));
                self
            }

            /// Calculates the summary yourself from a query of the summarized records, named
            /// after the model's table, and the attribute's column in it.
            #[cfg(feature = "database")]
            #[must_use]
            pub fn using<M: Model, F, Fut, T>(mut self, calculate: F) -> Self
            where
                F: Fn(&A, Builder<M>, Expr) -> Fut + Send + Sync + 'static,
                Fut: Future<Output = laravel::Result<T>> + Send + 'static,
                T: Serialize,
            {
                self.settings.using = Some(Box::new(move |access, query, column| {
                    let query = query.downcast::<Builder<M>>().map_err(|_| {
                        laravel::Error::msg("summary query belongs to a different model")
                    })?;
                    let future = calculate(access, *query, column);
                    Ok(Box::pin(async move { Ok(serde_json::to_value(future.await?)?) }))
                }));
                self
            }

            /// Calculates the summary of a table whose
            /// [`records()`](super::Table::records) callback supplies its records. The callback
            /// receives the same options and the records it covers.
            #[must_use]
            pub fn using_records<F, Fut, T>(mut self, calculate: F) -> Self
            where
                F: Fn(Context, ListOptions, SummaryScope) -> Fut + Send + Sync + 'static,
                Fut: Future<Output = laravel::Result<T>> + Send + 'static,
                T: Serialize,
            {
                self.settings.using_records = Some(Box::new(move |context, options, scope| {
                    let future = calculate(context, options, scope);
                    Box::pin(async move { Ok(serde_json::to_value(future.await?)?) })
                }));
                self
            }

            /// Hides the summary from tables, the API and your own code.
            #[must_use]
            pub fn hidden(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
                self.settings.hidden = Some(condition.into());
                self
            }

            /// Shows the summary only when the condition holds.
            #[must_use]
            pub fn visible(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
                self.settings.visible = Some(condition.into());
                self
            }

            /// Replaces the default label. An empty label removes it.
            #[must_use]
            pub fn label(mut self, label: impl Into<Rule<A, String>>) -> Self {
                self.settings.label = Some(label.into());
                self
            }

            /// Restores the default label.
            #[must_use]
            pub fn without_label(mut self) -> Self {
                self.settings.label = None;
                self
            }

            /// Hides the label visually while keeping it for assistive technology.
            #[must_use]
            pub fn hidden_label(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
                self.settings.label_hidden = Some(condition.into());
                self
            }

            /// Formats the raw value before the prefix, suffix and placeholder apply.
            #[must_use]
            pub fn format_state_using<T: Into<Value>>(
                mut self,
                format: impl Fn(&A, &Value) -> T + Send + Sync + 'static,
            ) -> Self {
                self.settings.formatting.format_state_using(format);
                self.settings.reset_range_format();
                self
            }

            /// Formats a number in the locale, with up to three decimal places.
            #[must_use]
            pub fn numeric(mut self) -> Self {
                self.settings.formatting.numeric();
                self.settings.reset_range_format();
                self
            }

            /// Formats numbers in this locale instead of the application's.
            #[must_use]
            pub fn numeric_locale(mut self, locale: impl Into<Rule<A, String>>) -> Self {
                self.settings.formatting.numeric_locale = Some(locale.into());
                self
            }

            /// Shows exactly this many decimal places.
            #[must_use]
            pub fn numeric_decimal_places(mut self, places: impl Into<Rule<A, usize>>) -> Self {
                self.settings.formatting.numeric_decimal_places = Some(places.into());
                self
            }

            /// Shows at most this many decimal places.
            #[must_use]
            pub fn numeric_max_decimal_places(
                mut self,
                places: impl Into<Rule<A, usize>>,
            ) -> Self {
                self.settings.formatting.numeric_max_decimal_places = Some(places.into());
                self
            }

            /// Separates decimals with this text instead of the locale's.
            #[must_use]
            pub fn numeric_decimal_separator(
                mut self,
                separator: impl Into<Rule<A, String>>,
            ) -> Self {
                self.settings.formatting.numeric_decimal_separator = Some(separator.into());
                self
            }

            /// Separates thousands with this text instead of the locale's.
            #[must_use]
            pub fn numeric_thousands_separator(
                mut self,
                separator: impl Into<Rule<A, String>>,
            ) -> Self {
                self.settings.formatting.numeric_thousands_separator = Some(separator.into());
                self
            }

            /// Formats the value as an amount of this ISO 4217 currency, `USD` when empty.
            #[must_use]
            pub fn money(mut self, currency: impl Into<Rule<A, String>>) -> Self {
                self.settings.formatting.money(currency.into());
                self.settings.reset_range_format();
                self
            }

            /// Formats money in this locale instead of the application's.
            #[must_use]
            pub fn money_locale(mut self, locale: impl Into<Rule<A, String>>) -> Self {
                self.settings.formatting.money_locale = Some(locale.into());
                self
            }

            /// Divides the value before formatting it as money, such as `100` for cents.
            #[must_use]
            pub fn money_divide_by(mut self, divisor: impl Into<Rule<A, u32>>) -> Self {
                self.settings.formatting.money_divide_by = Some(divisor.into());
                self
            }

            /// Shows this many decimal places instead of the currency's.
            #[must_use]
            pub fn money_decimal_places(mut self, places: impl Into<Rule<A, usize>>) -> Self {
                self.settings.formatting.money_decimal_places = Some(places.into());
                self
            }

            /// Shortens text longer than this many characters.
            #[must_use]
            pub fn limit(mut self, length: impl Into<Rule<A, usize>>) -> Self {
                self.settings.formatting.limit = Some(length.into());
                self
            }

            /// Replaces the `...` after shortened text.
            #[must_use]
            pub fn limit_end(mut self, end: impl Into<Rule<A, String>>) -> Self {
                self.settings.formatting.limit_end = Some(end.into());
                self
            }

            /// Adds text before the value.
            #[must_use]
            pub fn prefix(mut self, prefix: impl Into<Rule<A, String>>) -> Self {
                self.settings.formatting.prefix = Some(prefix.into());
                self
            }

            /// Adds text after the value.
            #[must_use]
            pub fn suffix(mut self, suffix: impl Into<Rule<A, String>>) -> Self {
                self.settings.formatting.suffix = Some(suffix.into());
                self
            }

            /// Shows this text when the summary is empty.
            #[must_use]
            pub fn placeholder(mut self, placeholder: impl Into<Rule<A, String>>) -> Self {
                self.settings.formatting.placeholder = Some(placeholder.into());
                self
            }

            /// Renders the formatted value as HTML, which the browser sanitizes.
            #[must_use]
            pub fn html(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
                self.settings.formatting.html = Some(condition.into());
                self
            }

            /// Renders the formatted value as Markdown, which the browser sanitizes.
            #[must_use]
            pub fn markdown(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
                self.settings.formatting.markdown = Some(condition.into());
                self
            }
        }

        impl<A> Default for $name<A> {
            fn default() -> Self {
                Self::new()
            }
        }

        impl<A> fmt::Debug for $name<A> {
            fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
                formatter
                    .debug_struct(stringify!($name))
                    .field("id", &self.settings.id)
                    .finish_non_exhaustive()
            }
        }

        impl<A> IntoSummarizer<A> for $name<A> {
            fn into_summarizer(self) -> Settings<A> {
                self.settings
            }
        }
    )+ };
}

summarizers!(
    /// A summary without a built-in calculation, which `using()` or `using_records()` calculates.
    Summarizer => Kind::Custom,
    /// Counts the records.
    Count => Kind::Count,
    /// Adds up the values. The sum of no values is empty.
    Sum => Kind::Sum,
    /// Averages the values that aren't `null`.
    Average => Kind::Average,
    /// Finds the lowest and highest values.
    Range => Kind::Range(RangeSettings::default()),
);

impl<A> Range<A> {
    /// Leaves out `null` values, which is the default, or treats `null` as the lowest value.
    #[must_use]
    pub fn exclude_null(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.range().exclude_null = Some(condition.into());
        self
    }

    /// Shows dates when they fall on different days, and dates with times on the same day.
    /// Identical dates and times appear once.
    #[must_use]
    pub fn minimal_date_time_difference(mut self) -> Self {
        self.settings.formatting.format = None;
        self.range().format = RangeFormat::DateTime;
        self
    }

    /// Shows only the beginning of each text, up to the first character that differs.
    #[must_use]
    pub fn minimal_textual_difference(mut self) -> Self {
        self.settings.formatting.format = None;
        self.range().format = RangeFormat::Text;
        self
    }

    /// Shows timestamps of `minimal_date_time_difference()` in this timezone instead of UTC.
    /// Date-only values never move to another day.
    #[must_use]
    pub fn minimal_date_time_difference_timezone(
        mut self,
        timezone: impl Into<Rule<A, String>>,
    ) -> Self {
        self.range().timezone = Some(timezone.into());
        self
    }

    fn range(&mut self) -> &mut RangeSettings<A> {
        match &mut self.settings.kind {
            Kind::Range(range) => range,
            _ => unreachable!("a range summarizer"),
        }
    }
}
