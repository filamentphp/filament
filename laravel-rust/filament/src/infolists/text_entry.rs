mod aggregate;
mod format;

use std::fmt;
use std::future::Future;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Value, json};

use super::Entry;
use super::entry::{Settings, blank};
use crate::forms::{CallbackFuture, SelectOption};
use crate::has_label::{TextStyle, option_for};
use crate::props::{Prop, Props, non_empty};
use crate::schemas::{Component, ComponentSchema, CustomComponent};
use crate::support::date;
use crate::{
    Attributes, Color, Context, FontFamily, FontWeight, HtmlString, IconPosition, TextSize,
};
use aggregate::Operation;

type FormatFn = Arc<dyn Fn(Context, Value) -> CallbackFuture<FormattedState> + Send + Sync>;

const DATE: &str = "%b %-d, %Y";
const DATE_TIME: &str = "%b %-d, %Y %H:%M:%S";
const TIME: &str = "%H:%M:%S";
const COPY_MESSAGE: &str = "filament::components/copyable.messages.copied";

/// Displays a labelled value, or a list of values, as text without registering a form field.
///
/// The server resolves formats, limits, `prefix()`, `suffix()`, `copyable_state()`,
/// `separator()`, `timezone()`, `html()`, `markdown()`, `line_clamp()`,
/// `limit_list()` and `expandable_limited_list()` once per render,
/// so they take fixed values or closures. An [`Expression`](crate::expression::Expression)
/// for any of them fails at startup, or on render inside a `schema()` callback.
#[derive(Clone, Debug)]
pub struct TextEntry {
    component: Entry,
}

crate::entry_builders!(TextEntry);

impl TextEntry {
    /// The path supplies the default label and selects a value from a JSON subject or
    /// form state. It doesn't register a key or read attributes from arbitrary structs.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn new(path: impl Into<String>) -> Self {
        Self::custom(path, CustomComponent::new("text-entry", ()))
    }

    /// Selects the attribute that `case` describes by its field name, with the attribute's
    /// label.
    ///
    /// # Panics
    ///
    /// Panics if any segment of the name or the generated label is blank.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self::from_entry(Entry::custom_from_attribute(
            case,
            CustomComponent::new("text-entry", ()),
        ))
    }

    /// Adds the text entry's formatting and presentation settings to a custom component.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn custom(path: impl Into<String>, component: CustomComponent) -> Self {
        Self::from_entry(Entry::custom(path, component))
    }

    fn from_entry(mut component: Entry) -> Self {
        component.text_mut();
        Self { component }
    }

    fn text(&mut self) -> &mut TextSettings {
        self.component.text_mut()
    }

    fn aggregate(mut self, operation: Operation, relationship: Prop<Value>) -> Self {
        self.component = self.component.with_state(operation.state(relationship));
        self
    }

    /// Counts rows already loaded on the current JSON subject. A callback may return a
    /// name or the rows as JSON. Missing or null collections give no state, not zero.
    #[must_use]
    pub fn counts(self, relationship: impl Into<Prop<Value>>) -> Self {
        self.aggregate(Operation::Count, relationship.into())
    }

    /// Sums the non-null values of a column in the rows described by [`Self::counts`].
    #[must_use]
    pub fn sum(
        self,
        relationship: impl Into<Prop<Value>>,
        column: impl Into<Prop<String>>,
    ) -> Self {
        self.aggregate(Operation::Sum(column.into()), relationship.into())
    }

    /// Averages the non-null values of a column in the rows described by [`Self::counts`].
    #[must_use]
    pub fn avg(
        self,
        relationship: impl Into<Prop<Value>>,
        column: impl Into<Prop<String>>,
    ) -> Self {
        self.aggregate(Operation::Avg(column.into()), relationship.into())
    }

    /// Takes the least non-null value of a column in the rows described by [`Self::counts`].
    #[must_use]
    pub fn min(
        self,
        relationship: impl Into<Prop<Value>>,
        column: impl Into<Prop<String>>,
    ) -> Self {
        self.aggregate(Operation::Min(column.into()), relationship.into())
    }

    /// Takes the greatest non-null value of a column in the rows described by [`Self::counts`].
    #[must_use]
    pub fn max(
        self,
        relationship: impl Into<Prop<Value>>,
        column: impl Into<Prop<String>>,
    ) -> Self {
        self.aggregate(Operation::Max(column.into()), relationship.into())
    }

    /// Formats each value on the server. The callback receives the value, which
    /// [`Context::entry_state`] also holds, and returns a scalar or [`HtmlString`].
    /// Replaces [`Self::date`], [`Self::numeric`], [`Self::money`] and the other formats.
    #[must_use]
    pub fn format_state_using<F, Fut, T>(mut self, callback: F) -> Self
    where
        F: Fn(Context, Value) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
        T: Into<FormattedState>,
    {
        let callback: FormatFn = Arc::new(move |context, state| {
            let future = callback(context, state);
            Box::pin(async move { future.await.map(Into::into) })
        });
        self.text().format = Some(Format::Using(callback));
        self
    }

    /// Removes the current formatter, including a date, number or money format.
    #[must_use]
    pub fn without_format_state_using(mut self) -> Self {
        self.text().format = None;
        self
    }

    /// Formats `YYYY-MM-DD HH:MM:SS` (read as UTC) and RFC 3339 strings and Unix timestamps
    /// in the entry's [`Self::timezone`], by default as "Mar 4, 2026". Other values display unchanged.
    #[must_use]
    pub fn date(mut self) -> Self {
        self.text().format = Some(Format::Date(DateFormat::Date));
        self
    }

    /// Sets the strftime format for [`Self::date`], by default `%b %-d, %Y`.
    #[must_use]
    pub fn date_format(mut self, format: impl Into<Prop<String>>) -> Self {
        self.text().date_formats.date = Some(format.into());
        self
    }

    /// Formats dates as [`Self::date`] does, by default as "Mar 4, 2026 14:30:00".
    #[must_use]
    pub fn date_time(mut self) -> Self {
        self.text().format = Some(Format::Date(DateFormat::DateTime));
        self
    }

    /// Sets the strftime format for [`Self::date_time`], by default `%b %-d, %Y %H:%M:%S`.
    #[must_use]
    pub fn date_time_format(mut self, format: impl Into<Prop<String>>) -> Self {
        self.text().date_formats.date_time = Some(format.into());
        self
    }

    /// Formats dates as [`Self::date`] does, by default as "14:30:00".
    #[must_use]
    pub fn time(mut self) -> Self {
        self.text().format = Some(Format::Date(DateFormat::Time));
        self
    }

    /// Sets the strftime format for [`Self::time`], by default `%H:%M:%S`.
    #[must_use]
    pub fn time_format(mut self, format: impl Into<Prop<String>>) -> Self {
        self.text().date_formats.time = Some(format.into());
        self
    }

    /// Describes dates relative to now in the request's locale, such as "2 days ago".
    #[must_use]
    pub fn since(mut self) -> Self {
        self.text().format = Some(Format::Date(DateFormat::Since));
        self
    }

    /// Replaces the tooltip with the date formatted as [`Self::date`] does.
    #[must_use]
    pub fn date_tooltip(mut self) -> Self {
        self.component = self.component.date_tooltip(DateFormat::Date);
        self
    }

    /// Sets the strftime format for [`Self::date_tooltip`], by default `%b %-d, %Y`.
    #[must_use]
    pub fn date_tooltip_format(mut self, format: impl Into<Prop<String>>) -> Self {
        self.text().tooltip_date_formats.date = Some(format.into());
        self
    }

    /// Replaces the tooltip with the date formatted as [`Self::date_time`] does.
    #[must_use]
    pub fn date_time_tooltip(mut self) -> Self {
        self.component = self.component.date_tooltip(DateFormat::DateTime);
        self
    }

    /// Sets the strftime format for [`Self::date_time_tooltip`], by default `%b %-d, %Y %H:%M:%S`.
    #[must_use]
    pub fn date_time_tooltip_format(mut self, format: impl Into<Prop<String>>) -> Self {
        self.text().tooltip_date_formats.date_time = Some(format.into());
        self
    }

    /// Replaces the tooltip with the time formatted as [`Self::time`] does.
    #[must_use]
    pub fn time_tooltip(mut self) -> Self {
        self.component = self.component.date_tooltip(DateFormat::Time);
        self
    }

    /// Sets the strftime format for [`Self::time_tooltip`], by default `%H:%M:%S`.
    #[must_use]
    pub fn time_tooltip_format(mut self, format: impl Into<Prop<String>>) -> Self {
        self.text().tooltip_date_formats.time = Some(format.into());
        self
    }

    /// Replaces the tooltip with the date described relative to now, as [`Self::since`] does.
    #[must_use]
    pub fn since_tooltip(mut self) -> Self {
        self.component = self.component.date_tooltip(DateFormat::Since);
        self
    }

    /// Sets the timezone that dates and date tooltips display in when their format doesn't
    /// name one. Defaults to UTC.
    #[must_use]
    pub fn timezone(mut self, timezone: impl Into<Prop<String>>) -> Self {
        self.text().timezone = timezone.into().optional();
        self
    }

    /// Formats numbers and numeric strings in English with at most 3 decimal places, rounding
    /// half to even. Other values display unchanged.
    #[must_use]
    pub fn numeric(mut self) -> Self {
        self.text().format = Some(Format::Numeric);
        self
    }

    /// Displays numbers in this locale unless a custom separator is set.
    #[must_use]
    pub fn numeric_locale(mut self, locale: impl Into<Prop<String>>) -> Self {
        self.text().numeric.locale = unless_empty(locale.into());
        self
    }

    /// Restores English number formatting.
    #[must_use]
    pub fn without_numeric_locale(mut self) -> Self {
        self.text().numeric.locale = None;
        self
    }

    /// Shows exactly this many decimal places in [`Self::numeric`].
    #[must_use]
    pub fn numeric_decimal_places(mut self, places: impl Into<Prop<usize>>) -> Self {
        self.text().numeric.decimal_places = Some(places.into());
        self
    }

    /// Replaces `.` in [`Self::numeric`].
    #[must_use]
    pub fn numeric_decimal_separator(mut self, separator: impl Into<Prop<String>>) -> Self {
        self.text().numeric.decimal_separator = Some(separator.into());
        self
    }

    /// Clears the custom decimal separator.
    #[must_use]
    pub fn without_numeric_decimal_separator(mut self) -> Self {
        self.text().numeric.decimal_separator = None;
        self
    }

    /// Replaces `,` between thousands in [`Self::numeric`]. Empty text removes it.
    #[must_use]
    pub fn numeric_thousands_separator(mut self, separator: impl Into<Prop<String>>) -> Self {
        self.text().numeric.thousands_separator = Some(separator.into());
        self
    }

    /// Clears the custom thousands separator.
    #[must_use]
    pub fn without_numeric_thousands_separator(mut self) -> Self {
        self.text().numeric.thousands_separator = None;
        self
    }

    /// Shows at most this many decimal places in [`Self::numeric`], without trailing zeros.
    /// Takes precedence over [`Self::numeric_decimal_places`].
    #[must_use]
    pub fn numeric_max_decimal_places(mut self, places: impl Into<Prop<usize>>) -> Self {
        self.text().numeric.max_decimal_places = Some(places.into());
        self
    }

    /// Formats numbers and numeric strings as an amount of an ISO 4217 `currency` in
    /// English, such as `€1,234.56`, with the currency's decimal places. Other values
    /// display unchanged.
    #[must_use]
    pub fn money(mut self, currency: impl Into<Prop<String>>) -> Self {
        self.text().format = Some(Format::Money(currency.into()));
        self
    }

    /// Displays monetary amounts in this locale.
    #[must_use]
    pub fn money_locale(mut self, locale: impl Into<Prop<String>>) -> Self {
        self.text().money.locale = unless_empty(locale.into());
        self
    }

    /// Restores English money formatting.
    #[must_use]
    pub fn without_money_locale(mut self) -> Self {
        self.text().money.locale = None;
        self
    }

    /// Divides amounts before [`Self::money`] formats them, such as by 100 for cents.
    /// 0 leaves them unchanged.
    #[must_use]
    pub fn money_divide_by(mut self, divisor: impl Into<Prop<u32>>) -> Self {
        self.text().money.divide_by = divisor.into();
        self
    }

    /// Shows this many decimal places in [`Self::money`] instead of the currency's.
    #[must_use]
    pub fn money_decimal_places(mut self, places: impl Into<Prop<usize>>) -> Self {
        self.text().money.decimal_places = Some(places.into());
        self
    }

    /// Shortens text longer than `length` characters and appends [`Self::limit_end`].
    /// HTML and Markdown aren't shortened.
    #[must_use]
    pub fn limit(mut self, length: impl Into<Prop<usize>>) -> Self {
        self.text().limit = Some(length.into());
        self
    }

    /// Removes the character limit.
    #[must_use]
    pub fn without_limit(mut self) -> Self {
        self.text().limit = None;
        self
    }

    /// Sets the text that [`Self::limit`] appends, by default `...`.
    #[must_use]
    pub fn limit_end(mut self, end: impl Into<Prop<String>>) -> Self {
        self.text().limit_end = end.into();
        self
    }

    /// Keeps the first `words` words of longer text and appends [`Self::words_end`].
    /// HTML and Markdown aren't shortened.
    #[must_use]
    pub fn words(mut self, words: impl Into<Prop<usize>>) -> Self {
        self.text().words = Some(words.into());
        self
    }

    /// Removes the word limit.
    #[must_use]
    pub fn without_words(mut self) -> Self {
        self.text().words = None;
        self
    }

    /// Sets the text that [`Self::words`] appends, by default `...`.
    #[must_use]
    pub fn words_end(mut self, end: impl Into<Prop<String>>) -> Self {
        self.text().words_end = end.into();
        self
    }

    /// Shows text before each value. Empty text removes it.
    #[must_use]
    pub fn prefix(mut self, prefix: impl Into<Prop<String>>) -> Self {
        self.text().prefix = unless_empty(prefix.into());
        self
    }

    /// Shows text after each value. Empty text removes it.
    #[must_use]
    pub fn suffix(mut self, suffix: impl Into<Prop<String>>) -> Self {
        self.text().suffix = unless_empty(suffix.into());
        self
    }

    /// Adds an action before the value.
    #[must_use]
    pub fn prefix_action(self, action: impl Into<Component>) -> Self {
        self.prefix_actions([action.into()])
    }

    /// Adds actions before the value in registration order.
    #[must_use]
    pub fn prefix_actions<Kind>(mut self, actions: impl Into<ComponentSchema<Kind>>) -> Self {
        self.component = self.component.small_slot("prefixActions", actions);
        self
    }

    /// Adds an action after the value.
    #[must_use]
    pub fn suffix_action(self, action: impl Into<Component>) -> Self {
        self.suffix_actions([action.into()])
    }

    /// Adds actions after the value in registration order.
    #[must_use]
    pub fn suffix_actions<Kind>(mut self, actions: impl Into<ComponentSchema<Kind>>) -> Self {
        self.component = self.component.small_slot("suffixActions", actions);
        self
    }

    /// Sets whether the browser sanitizes the text and renders it as HTML.
    #[must_use]
    pub fn html(mut self, html: impl Into<Prop<bool>>) -> Self {
        self.text().html = html.into();
        self
    }

    /// Sets whether the browser converts the text from Markdown and renders it as sanitized HTML.
    #[must_use]
    pub fn markdown(mut self, markdown: impl Into<Prop<bool>>) -> Self {
        self.text().markdown = markdown.into();
        self
    }

    /// Sets whether HTML and Markdown use prose typography.
    #[must_use]
    pub fn prose(mut self, prose: impl Into<Prop<bool>>) -> Self {
        self.text().prose = prose.into();
        self
    }

    /// Sets the text color. A callback runs for each value of a list.
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.text().style.color = Some(color.into().optional());
        self
    }

    /// Removes the text color, including one supplied by an enum.
    #[must_use]
    pub fn without_color(mut self) -> Self {
        self.text().style.color = Some(Prop::fixed(None));
        self
    }

    /// Sets the icon beside the text. A callback runs for each value of a list.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.text().style.icon = Some(icon.into().optional());
        self
    }

    /// Removes the icon, including one supplied by an enum.
    #[must_use]
    pub fn without_icon(mut self) -> Self {
        self.text().style.icon = Some(Prop::fixed(None));
        self
    }

    /// Sets the icon color, by default the text color. A callback runs for each value of a list.
    #[must_use]
    pub fn icon_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.text().icon_color = color.into().optional();
        self
    }

    /// Sets whether the icon sits before or after the text. Defaults to [`IconPosition::Before`].
    #[must_use]
    pub fn icon_position(mut self, position: impl Into<Prop<IconPosition>>) -> Self {
        self.text().icon_position = position.into();
        self
    }

    /// Sets whether each value appears as a badge.
    #[must_use]
    pub fn badge(mut self, badge: impl Into<Prop<bool>>) -> Self {
        self.text().badge = badge.into();
        self
    }

    /// Sets the font size.
    #[must_use]
    pub fn size(mut self, size: impl Into<Prop<TextSize>>) -> Self {
        self.text().size = size.into().optional();
        self
    }

    /// Sets the font weight.
    #[must_use]
    pub fn weight(mut self, weight: impl Into<Prop<FontWeight>>) -> Self {
        self.text().weight = weight.into().optional();
        self
    }

    /// Sets the font family.
    #[must_use]
    pub fn font_family(mut self, family: impl Into<Prop<FontFamily>>) -> Self {
        self.text().font_family = family.into().optional();
        self
    }

    /// Truncates the text after this many lines. A zero count fails at render time.
    #[must_use]
    pub fn line_clamp(mut self, lines: impl Into<Prop<usize>>) -> Self {
        self.text().line_clamp = lines.into().optional();
        self
    }

    /// Sets whether the text wraps. Defaults to `true`.
    #[must_use]
    pub fn wrap(mut self, wrap: impl Into<Prop<bool>>) -> Self {
        self.text().wrap = wrap.into();
        self
    }

    /// Sets whether clicking a value copies it.
    #[must_use]
    pub fn copyable(mut self, copyable: impl Into<Prop<bool>>) -> Self {
        self.text().copyable = copyable.into();
        self
    }

    /// Copies this text instead of each displayed value. Empty text removes it.
    #[must_use]
    pub fn copyable_state(mut self, state: impl Into<Prop<String>>) -> Self {
        self.text().copyable_state = unless_empty(state.into());
        self
    }

    /// Sets the message shown after copying. Defaults to "Copied", which blank text restores.
    #[must_use]
    pub fn copy_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.text().copy_message = message.into().or_translated_if_blank(COPY_MESSAGE);
        self
    }

    /// Sets whether each value of a list sits on its own line.
    #[must_use]
    pub fn list_with_line_breaks(mut self, enabled: impl Into<Prop<bool>>) -> Self {
        self.text().list_with_line_breaks = enabled.into();
        self
    }

    /// Sets whether each value of a list sits on its own line after a bullet.
    #[must_use]
    pub fn bulleted(mut self, bulleted: impl Into<Prop<bool>>) -> Self {
        self.text().bulleted = bulleted.into();
        self
    }

    /// Shows only this many values of a list, followed by how many more there are.
    /// A zero limit fails at render time.
    #[must_use]
    pub fn limit_list(mut self, limit: impl Into<Prop<usize>>) -> Self {
        self.text().limit_list = limit.into().optional();
        self
    }

    /// Sets whether the user can expand a limited list with line breaks to show every value.
    #[must_use]
    pub fn expandable_limited_list(mut self, expandable: impl Into<Prop<bool>>) -> Self {
        self.text().expandable_limited_list = expandable.into();
        self
    }

    /// Splits text state into a list at this separator. Empty text removes it.
    #[must_use]
    pub fn separator(mut self, separator: impl Into<Prop<String>>) -> Self {
        self.text().separator = unless_empty(separator.into());
        self
    }
}

impl From<TextEntry> for Component {
    fn from(entry: TextEntry) -> Self {
        entry.component.into_text_component()
    }
}

/// What a [`TextEntry::format_state_using`] callback returns.
#[derive(Debug)]
pub enum FormattedState {
    /// Text, a number, a boolean, or null.
    Scalar(Value),
    /// HTML to sanitize and render without applying character or word limits.
    Html(HtmlString),
}

impl<T: Into<Value>> From<T> for FormattedState {
    fn from(value: T) -> Self {
        Self::Scalar(value.into())
    }
}

impl From<HtmlString> for FormattedState {
    fn from(html: HtmlString) -> Self {
        Self::Html(html)
    }
}

/// Which date format an entry's text or tooltip uses.
#[derive(Clone, Copy, Debug)]
pub(super) enum DateFormat {
    Date,
    DateTime,
    Time,
    /// Describes the time relative to now.
    Since,
}

/// The strftime formats set for [`DateFormat`]s, falling back to their defaults.
#[derive(Clone, Debug, Default)]
struct DateFormats {
    date: Option<Prop<String>>,
    date_time: Option<Prop<String>>,
    time: Option<Prop<String>>,
}

impl DateFormats {
    fn has_expression(&self) -> bool {
        [&self.date, &self.date_time, &self.time]
            .into_iter()
            .flatten()
            .any(Prop::is_expression)
    }

    fn is_local(&self) -> bool {
        [&self.date, &self.date_time, &self.time]
            .into_iter()
            .flatten()
            .all(Prop::is_local)
    }

    /// The pattern for `format`, or `None` to describe the time relative to now.
    async fn pattern(
        &self,
        format: DateFormat,
        context: &Context,
    ) -> laravel::Result<Option<String>> {
        let (setting, default) = match format {
            DateFormat::Date => (&self.date, DATE),
            DateFormat::DateTime => (&self.date_time, DATE_TIME),
            DateFormat::Time => (&self.time, TIME),
            DateFormat::Since => return Ok(None),
        };
        Ok(Some(match setting {
            Some(pattern) => pattern.resolve(context).await?,
            None => default.to_owned(),
        }))
    }
}

/// The settings `numeric()` reads.
#[derive(Clone, Debug, Default)]
struct NumericSettings {
    locale: Option<Prop<String>>,
    decimal_places: Option<Prop<usize>>,
    decimal_separator: Option<Prop<String>>,
    thousands_separator: Option<Prop<String>>,
    max_decimal_places: Option<Prop<usize>>,
}

/// The settings `money()` reads besides its currency.
#[derive(Clone, Debug)]
struct MoneySettings {
    locale: Option<Prop<String>>,
    divide_by: Prop<u32>,
    decimal_places: Option<Prop<usize>>,
}

#[derive(Clone)]
enum Format {
    Using(FormatFn),
    Date(DateFormat),
    Numeric,
    Money(Prop<String>),
}

impl fmt::Debug for Format {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Using(_) => formatter.write_str("<callback>"),
            Self::Date(date) => date.fmt(formatter),
            Self::Numeric => formatter.write_str("Numeric"),
            Self::Money(currency) => write!(formatter, "Money({currency:?})"),
        }
    }
}

async fn optional<T: Clone + Send + Sync + 'static>(
    setting: Option<&Prop<T>>,
    context: &Context,
) -> laravel::Result<Option<T>> {
    match setting {
        Some(setting) => Ok(Some(setting.resolve(context).await?)),
        None => Ok(None),
    }
}

/// The settings a [`TextEntry`] adds to its [`Entry`].
#[derive(Clone, Debug)]
pub(super) struct TextSettings {
    format: Option<Format>,
    timezone: Prop<Option<String>>,
    date_formats: DateFormats,
    tooltip_date_formats: DateFormats,
    numeric: NumericSettings,
    money: MoneySettings,
    limit: Option<Prop<usize>>,
    limit_end: Prop<String>,
    words: Option<Prop<usize>>,
    words_end: Prop<String>,
    prefix: Option<Prop<String>>,
    suffix: Option<Prop<String>>,
    html: Prop<bool>,
    markdown: Prop<bool>,
    prose: Prop<bool>,
    style: TextStyle,
    icon_color: Prop<Option<Color>>,
    icon_position: Prop<IconPosition>,
    badge: Prop<bool>,
    size: Prop<Option<TextSize>>,
    weight: Prop<Option<FontWeight>>,
    font_family: Prop<Option<FontFamily>>,
    line_clamp: Prop<Option<usize>>,
    wrap: Prop<bool>,
    copyable: Prop<bool>,
    copyable_state: Option<Prop<String>>,
    copy_message: Prop<String>,
    list_with_line_breaks: Prop<bool>,
    bulleted: Prop<bool>,
    limit_list: Prop<Option<usize>>,
    expandable_limited_list: Prop<bool>,
    separator: Option<Prop<String>>,
}

impl TextSettings {
    /// Whether the browser can display the state itself, so it can follow a state expression.
    pub(super) fn can_display_state_in_browser(&self) -> bool {
        self.format.is_none()
            && self.separator.is_none()
            && self.limit.is_none()
            && self.words.is_none()
            && self.prefix.is_none()
            && self.suffix.is_none()
            && self.copyable_state.is_none()
    }

    /// What's wrong with the first expression among the settings that only the server
    /// resolves, which the browser couldn't follow.
    pub(super) fn expression_problem(&self) -> Option<&'static str> {
        let text =
            |setting: &Option<Prop<String>>| setting.as_ref().is_some_and(Prop::is_expression);
        let set = |setting: Option<&Prop<_>>| setting.is_some_and(Prop::is_expression);
        let count = |setting: Option<&Prop<usize>>| setting.is_some_and(Prop::is_expression);
        let numeric = &self.numeric;

        [
            (
                matches!(&self.format, Some(Format::Money(currency)) if currency.is_expression()),
                "a text entry's money() takes text or a closure, not an expression",
            ),
            (
                self.date_formats.has_expression() || self.tooltip_date_formats.has_expression(),
                "a text entry's date formats take text or a closure, not an expression",
            ),
            (
                count(numeric.decimal_places.as_ref())
                    || text(&numeric.locale)
                    || set(numeric.decimal_separator.as_ref())
                    || set(numeric.thousands_separator.as_ref())
                    || count(numeric.max_decimal_places.as_ref()),
                "a text entry's numeric settings take values or closures, not expressions",
            ),
            (
                self.money.divide_by.is_expression()
                    || text(&self.money.locale)
                    || count(self.money.decimal_places.as_ref()),
                "a text entry's money settings take values or closures, not expressions",
            ),
            (
                self.timezone.is_expression(),
                "a text entry's timezone() takes text or a closure, not an expression",
            ),
            (
                count(self.limit.as_ref()) || self.limit_end.is_expression(),
                "a text entry's limit() and limit_end() take values or closures, not expressions",
            ),
            (
                count(self.words.as_ref()) || self.words_end.is_expression(),
                "a text entry's words() and words_end() take values or closures, not expressions",
            ),
            (
                text(&self.prefix),
                "a text entry's prefix() takes text or a closure, not an expression",
            ),
            (
                text(&self.suffix),
                "a text entry's suffix() takes text or a closure, not an expression",
            ),
            (
                text(&self.copyable_state),
                "a text entry's copyable_state() takes text or a closure, not an expression",
            ),
            (
                text(&self.separator),
                "a text entry's separator() takes text or a closure, not an expression",
            ),
            (
                self.html.is_expression(),
                "a text entry's html() takes a bool or a closure, not an expression",
            ),
            (
                self.markdown.is_expression(),
                "a text entry's markdown() takes a bool or a closure, not an expression",
            ),
            (
                self.line_clamp.is_expression(),
                "a text entry's line_clamp() takes a count or a closure, not an expression",
            ),
            (
                self.limit_list.is_expression(),
                "a text entry's limit_list() takes a count or a closure, not an expression",
            ),
            (
                self.expandable_limited_list.is_expression(),
                "a text entry's expandable_limited_list() takes a bool or a closure, not an expression",
            ),
        ]
        .into_iter()
        .find_map(|(invalid, problem)| invalid.then_some(problem))
    }

    pub(super) fn supports_local_items(&self) -> bool {
        self.can_display_state_in_browser()
            && self.timezone.is_local()
            && self.date_formats.is_local()
            && self.html.is_local()
            && self.markdown.is_local()
            && self.prose.is_local()
            && self.style.color.as_ref().is_none_or(Prop::is_local)
            && self.style.icon.as_ref().is_none_or(Prop::is_local)
            && self.icon_color.is_local()
            && self.icon_position.is_local()
            && self.badge.is_local()
            && self.size.is_local()
            && self.weight.is_local()
            && self.font_family.is_local()
            && self.line_clamp.is_local()
            && self.wrap.is_local()
            && self.copyable.is_local()
            && self.copy_message.is_local()
            && self.list_with_line_breaks.is_local()
            && self.bulleted.is_local()
            && self.limit_list.is_local()
            && self.expandable_limited_list.is_local()
    }

    /// Splits text at the separator and keeps a list's non-blank values. A keyed object is
    /// usually a record, so it fails instead of displaying its values.
    pub(super) async fn normalize(
        &self,
        state: Value,
        context: &Context,
    ) -> laravel::Result<Value> {
        let state = match (&self.separator, state) {
            (Some(separator), Value::String(text)) => {
                let separator = separator.resolve(context).await?;
                if separator.is_empty() {
                    Value::String(text)
                } else {
                    text.split(separator.as_str())
                        .map(|item| Value::String(item.to_owned()))
                        .collect()
                }
            }
            (_, state) => state,
        };

        match state {
            Value::Array(values) => {
                let mut items = Vec::with_capacity(values.len());
                for item in values {
                    if item.is_array() || item.is_object() {
                        return Err(invalid_state());
                    }
                    if !blank(&item) {
                        items.push(item);
                    }
                }
                Ok(if items.is_empty() {
                    Value::Null
                } else {
                    Value::Array(items)
                })
            }
            Value::Object(_) => Err(invalid_state()),
            state => Ok(state),
        }
    }

    #[expect(
        clippy::too_many_lines,
        reason = "the props follow Laravel PHP's order so the two stay easy to compare"
    )]
    pub(super) async fn props(
        &self,
        mut props: Props,
        context: &Context,
        state: &Value,
        entry: &Settings,
    ) -> laravel::Result<Props> {
        let is_list = state.is_array();
        let options = entry.enum_options();
        let option = option_for(options, state);
        let markdown = self.markdown.resolve(context).await?;
        let html = self.html.resolve(context).await? || markdown;
        let list_limit = if is_list {
            self.limit_list.resolve(context).await?
        } else {
            None
        };
        if list_limit == Some(0) {
            return Err(laravel::Error::msg("a list limit must be positive"));
        }

        props = if is_list {
            props
                .insert("tooltip", Value::Null)
                .insert("url", Value::Null)
        } else {
            let props = match &entry.tooltip_date {
                Some(date) => props.insert("tooltip", self.date_text(*date, context, state).await?),
                None => {
                    props
                        .prop_map("tooltip", &entry.tooltip, context, non_empty)
                        .await?
                }
            };
            props
                .prop_map("url", &entry.url, context, non_empty)
                .await?
        };
        props = props
            .prop("openUrlInNewTab", &entry.open_url_in_new_tab, context)
            .await?;

        props = if is_list {
            props
                .insert("color", Value::Null)
                .insert("icon", Value::Null)
                .insert("iconColor", Value::Null)
        } else {
            props
                .prop("color", &self.style.color(option), context)
                .await?
                .prop("icon", &self.style.icon(option), context)
                .await?
                .prop("iconColor", &self.icon_color, context)
                .await?
        };

        let line_clamp = self.line_clamp.resolve(context).await?;
        if line_clamp == Some(0) {
            return Err(laravel::Error::msg("a line clamp must be positive"));
        }
        let copyable = self.copyable.resolve(context).await?;
        let list_with_line_breaks = self.list_with_line_breaks.resolve(context).await?;
        let bulleted = self.bulleted.resolve(context).await?;

        props = props
            .prop("iconPosition", &self.icon_position, context)
            .await?
            .prop("badge", &self.badge, context)
            .await?
            .prop("size", &self.size, context)
            .await?
            .prop("weight", &self.weight, context)
            .await?
            .prop("fontFamily", &self.font_family, context)
            .await?
            .insert("lineClamp", line_clamp)
            .prop("wrap", &self.wrap, context)
            .await?
            .insert("html", html)
            .insert("markdown", markdown)
            .prop("prose", &self.prose, context)
            .await?
            .resolved("copyable", copyable, &self.copyable, context);
        // The copy message is only needed while copying can be on.
        if copyable || self.copyable.is_expression() {
            props = props
                .prop("copyMessage", &self.copy_message, context)
                .await?;
        }
        props = props
            .resolved(
                "listWithLineBreaks",
                list_with_line_breaks,
                &self.list_with_line_breaks,
                context,
            )
            .resolved("bulleted", bulleted, &self.bulleted, context);

        let count = state.as_array().map_or(0, Vec::len);
        let hidden = list_limit.map_or(0, |limit| count.saturating_sub(limit));
        let expandable = hidden > 0
            && (list_with_line_breaks
                || bulleted
                || self.list_with_line_breaks.is_expression()
                || self.bulleted.is_expression())
            && self.expandable_limited_list.resolve(context).await?;

        let items = match state {
            Value::Null => None,
            Value::Array(values) => {
                let shown = match list_limit {
                    Some(limit) if hidden > 0 && !expandable => &values[..limit],
                    _ => &values[..],
                };
                let mut items = Vec::with_capacity(shown.len());
                for value in shown {
                    items.push(
                        self.list_item(context, entry, value, html, option_for(options, value))
                            .await?,
                    );
                }
                Some(items)
            }
            _ if option.is_none() && self.can_display_state_in_browser() => None,
            // A single value takes its color, icon, link and tooltip from the entry's props,
            // which follow their expressions.
            _ => Some(vec![self.format_item(context, state, html, option).await?]),
        };

        // Items built on the server replace the state, which may hold text a formatter hides.
        if items.is_some() {
            props = props.insert("state", Value::Null);
        }
        props = props
            .insert("items", items)
            .insert("limitList", expandable.then_some(list_limit))
            .insert(
                "moreListItemsCount",
                (hidden > 0 && !expandable).then_some(hidden),
            );

        // Text settings are optional props, sent only when they differ from the default.
        for (name, default) in default_props() {
            if props.values.get(name) == Some(&default) {
                props.values.remove(name);
            }
        }

        Ok(props)
    }

    async fn list_item(
        &self,
        context: &Context,
        entry: &Settings,
        value: &Value,
        html: bool,
        option: Option<&SelectOption>,
    ) -> laravel::Result<TextItem> {
        let mut context = context.clone();
        context.entry_state = Some(Arc::new(value.clone()));
        let tooltip = match &entry.tooltip_date {
            Some(date) => self.date_text(*date, &context, value).await?,
            None => non_empty(entry.tooltip.resolve(&context).await?),
        };

        Ok(TextItem {
            color: self.style.color(option).resolve(&context).await?,
            icon: self.style.icon(option).resolve(&context).await?,
            icon_color: self.icon_color.resolve(&context).await?,
            url: non_empty(entry.url.resolve(&context).await?),
            tooltip,
            ..self.format_item(&context, value, html, option).await?
        })
    }

    async fn format_item(
        &self,
        context: &Context,
        item: &Value,
        html: bool,
        option: Option<&SelectOption>,
    ) -> laravel::Result<TextItem> {
        let mut formatted = match &self.format {
            Some(format) => self.apply(format, context, item).await?,
            None if let Some(option) = option => TextItem::from(option.label().into_owned()),
            None => TextItem::from(format::text(item)?),
        };

        if !html && let Value::String(text) = &mut formatted.text {
            if let Some(limit) = &self.limit
                && let length @ 1.. = limit.resolve(context).await?
                && let Some(shortened) =
                    format::limit(text, length, &self.limit_end.resolve(context).await?)
            {
                *text = shortened;
                formatted.number_locale = None;
                formatted.currency = None;
            }
            if let Some(words) = &self.words
                && let words @ 1.. = words.resolve(context).await?
            {
                *text = format::words(text, words, &self.words_end.resolve(context).await?);
            }
        }

        Ok(TextItem {
            prefix: optional_text(self.prefix.as_ref(), context).await?,
            suffix: optional_text(self.suffix.as_ref(), context).await?,
            copyable_state: optional_text(self.copyable_state.as_ref(), context).await?,
            ..formatted
        })
    }

    /// The value as a date in the tooltip's format, or as text when it isn't one.
    async fn date_text(
        &self,
        date: DateFormat,
        context: &Context,
        state: &Value,
    ) -> laravel::Result<Option<String>> {
        let formatted = self
            .format_date(&self.tooltip_date_formats, date, context, state)
            .await?;
        Ok(match formatted {
            Some(text) => Some(text),
            None => non_empty(format::text(state)?),
        })
    }

    /// The formatted date, or `None` when the value isn't a date.
    async fn format_date(
        &self,
        formats: &DateFormats,
        date: DateFormat,
        context: &Context,
        state: &Value,
    ) -> laravel::Result<Option<String>> {
        let Some(moment) = date::moment(state) else {
            return Ok(None);
        };
        let timezone = self
            .timezone
            .resolve(context)
            .await?
            .unwrap_or_else(|| "UTC".to_owned());
        let pattern = formats.pattern(date, context).await?;

        date::date(
            moment,
            &timezone,
            pattern.as_deref(),
            &laravel::lang::locale(),
        )
        .map(Some)
    }

    async fn apply(
        &self,
        format: &Format,
        context: &Context,
        item: &Value,
    ) -> laravel::Result<TextItem> {
        match format {
            Format::Using(callback) => match callback(context.clone(), item.clone()).await? {
                FormattedState::Scalar(value) => Ok(format::text(&value)?.into()),
                FormattedState::Html(html) => Ok(TextItem {
                    text: json!(html),
                    ..TextItem::default()
                }),
            },
            Format::Date(date) => match self
                .format_date(&self.date_formats, *date, context, item)
                .await?
            {
                Some(text) => Ok(text.into()),
                None => Ok(format::text(item)?.into()),
            },
            Format::Numeric => {
                let Some(number) = format::decimal(item) else {
                    return Ok(format::text(item)?.into());
                };
                let numeric = &self.numeric;
                let (minimum, maximum) = match (
                    optional(numeric.max_decimal_places.as_ref(), context).await?,
                    optional(numeric.decimal_places.as_ref(), context).await?,
                ) {
                    (Some(maximum), _) => (0, maximum),
                    (None, Some(places)) => (places, places),
                    (None, None) => (0, 3),
                };
                let decimal_separator =
                    optional(numeric.decimal_separator.as_ref(), context).await?;
                let thousands_separator =
                    optional(numeric.thousands_separator.as_ref(), context).await?;
                if decimal_separator.is_none() && thousands_separator.is_none() {
                    let locale = optional_text(numeric.locale.as_ref(), context).await?;
                    return Ok(TextItem {
                        text: format::digits(&number, minimum, maximum, locale.is_none()).into(),
                        number_locale: locale,
                        ..TextItem::default()
                    });
                }

                let text = format::digits(&number, minimum, maximum, true);
                let mut separated = String::with_capacity(text.len());
                for character in text.chars() {
                    match character {
                        ',' => separated.push_str(thousands_separator.as_deref().unwrap_or(",")),
                        '.' => separated.push_str(decimal_separator.as_deref().unwrap_or(".")),
                        character => separated.push(character),
                    }
                }
                Ok(separated.into())
            }
            Format::Money(currency) => {
                let Some(mut amount) = format::decimal(item) else {
                    return Ok(format::text(item)?.into());
                };
                let mut currency = currency.resolve(context).await?.to_uppercase();
                if currency.is_empty() {
                    "USD".clone_into(&mut currency);
                }
                let divide_by = self.money.divide_by.resolve(context).await?;
                if divide_by != 0 {
                    amount /= divide_by;
                }
                let places = optional(self.money.decimal_places.as_ref(), context)
                    .await?
                    .unwrap_or_else(|| format::currency_places(&currency));
                let locale = optional_text(self.money.locale.as_ref(), context).await?;
                let text = format::digits(&amount, places, places, locale.is_none());
                if locale.is_some() {
                    return Ok(TextItem {
                        text: text.into(),
                        number_locale: locale,
                        currency: Some(currency),
                        ..TextItem::default()
                    });
                }

                Ok(format::money(&text, &currency).into())
            }
        }
    }
}

impl Default for TextSettings {
    fn default() -> Self {
        Self {
            format: None,
            timezone: Prop::fixed(None),
            date_formats: DateFormats::default(),
            tooltip_date_formats: DateFormats::default(),
            numeric: NumericSettings::default(),
            money: MoneySettings {
                locale: None,
                divide_by: 0.into(),
                decimal_places: None,
            },
            limit: None,
            limit_end: "...".into(),
            words: None,
            words_end: "...".into(),
            prefix: None,
            suffix: None,
            html: false.into(),
            markdown: false.into(),
            prose: false.into(),
            style: TextStyle::default(),
            icon_color: Prop::fixed(None),
            icon_position: IconPosition::Before.into(),
            badge: false.into(),
            size: Prop::fixed(None),
            weight: Prop::fixed(None),
            font_family: Prop::fixed(None),
            line_clamp: Prop::fixed(None),
            wrap: true.into(),
            copyable: false.into(),
            copyable_state: None,
            copy_message: Prop::translated(COPY_MESSAGE),
            list_with_line_breaks: false.into(),
            bulleted: false.into(),
            limit_list: Prop::fixed(None),
            expandable_limited_list: false.into(),
            separator: None,
        }
    }
}

fn default_props() -> [(&'static str, Value); 19] {
    [
        ("items", Value::Null),
        ("color", Value::Null),
        ("icon", Value::Null),
        ("iconColor", Value::Null),
        ("iconPosition", json!("before")),
        ("badge", json!(false)),
        ("size", Value::Null),
        ("weight", Value::Null),
        ("fontFamily", Value::Null),
        ("lineClamp", Value::Null),
        ("wrap", json!(true)),
        ("html", json!(false)),
        ("markdown", json!(false)),
        ("prose", json!(false)),
        ("copyable", json!(false)),
        ("listWithLineBreaks", json!(false)),
        ("bulleted", json!(false)),
        ("limitList", Value::Null),
        ("moreListItemsCount", Value::Null),
    ]
}

fn unless_empty(text: Prop<String>) -> Option<Prop<String>> {
    (text.value().is_none_or(|text| !text.is_empty())).then_some(text)
}

async fn optional_text(
    setting: Option<&Prop<String>>,
    context: &Context,
) -> laravel::Result<Option<String>> {
    match setting {
        Some(setting) => Ok(non_empty(setting.resolve(context).await?)),
        None => Ok(None),
    }
}

fn invalid_state() -> laravel::Error {
    laravel::Error::msg(
        "text entry state must be a string, number, boolean, null or a list of them",
    )
}

/// One displayed value of a text entry.
#[derive(Default, Serialize)]
#[serde(rename_all = "camelCase")]
struct TextItem {
    prefix: Option<String>,
    text: Value,
    #[serde(skip_serializing_if = "Option::is_none")]
    number_locale: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    currency: Option<String>,
    suffix: Option<String>,
    copyable_state: Option<String>,
    color: Option<Color>,
    icon: Option<String>,
    icon_color: Option<Color>,
    url: Option<String>,
    tooltip: Option<String>,
}

impl From<String> for TextItem {
    fn from(text: String) -> Self {
        Self {
            text: text.into(),
            ..Self::default()
        }
    }
}
