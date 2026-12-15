mod format;

use std::fmt;
use std::future::Future;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Value, json};

use super::Entry;
use super::entry::{Settings, blank};
use crate::forms::CallbackFuture;
use crate::props::{Prop, Props, non_empty};
use crate::schemas::{Component, ComponentSchema, CustomComponent};
use crate::{Color, Context, FontFamily, FontWeight, IconPosition, TextSize};

type FormatFn = Arc<dyn Fn(Context, Value) -> CallbackFuture<Value> + Send + Sync>;

const DATE: &str = "%b %-d, %Y";
const DATE_TIME: &str = "%b %-d, %Y %H:%M:%S";
const TIME: &str = "%H:%M:%S";
const COPY_MESSAGE: &str = "Copied";

/// Displays a labelled value, or a list of values, as text without registering a form field.
///
/// The server resolves formats, limits, `prefix()`, `suffix()`, `copyable_state()`,
/// `separator()`, `timezone()`, `html()`, `markdown()`, `line_clamp()`,
/// `copy_message_duration()`, `limit_list()` and `expandable_limited_list()` once per render,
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
        let mut component = Entry::custom(path, CustomComponent::new("text-entry", ()));
        component.text_mut();
        Self { component }
    }

    fn text(&mut self) -> &mut TextSettings {
        self.component.text_mut()
    }

    /// Formats each value on the server. The callback receives the value, which
    /// [`Context::entry_state`] also holds, and returns what to display.
    /// Replaces [`Self::date`], [`Self::numeric`], [`Self::money`] and the other formats.
    #[must_use]
    pub fn format_state_using<F, Fut, T>(mut self, callback: F) -> Self
    where
        F: Fn(Context, Value) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
        T: Into<Value>,
    {
        let callback: FormatFn = Arc::new(move |context, state| {
            let future = callback(context, state);
            Box::pin(async move { future.await.map(Into::into) })
        });
        self.text().format = Some(Format::Using(callback));
        self
    }

    /// Formats `YYYY-MM-DD HH:MM:SS` (read as UTC) and RFC 3339 strings and Unix timestamps
    /// with a strftime format, by default `%b %-d, %Y` ("Mar 4, 2026"), in `timezone`
    /// (otherwise the entry's [`Self::timezone`] or UTC). Other values display unchanged.
    #[must_use]
    pub fn date(
        self,
        format: impl Into<Prop<Option<String>>>,
        timezone: impl Into<Prop<Option<String>>>,
    ) -> Self {
        self.date_format(Some((format.into(), DATE)), timezone.into())
    }

    /// Formats dates as [`Self::date`] does, by default with `%b %-d, %Y %H:%M:%S`.
    #[must_use]
    pub fn date_time(
        self,
        format: impl Into<Prop<Option<String>>>,
        timezone: impl Into<Prop<Option<String>>>,
    ) -> Self {
        self.date_format(Some((format.into(), DATE_TIME)), timezone.into())
    }

    /// Formats dates as [`Self::date`] does, by default with `%H:%M:%S`.
    #[must_use]
    pub fn time(
        self,
        format: impl Into<Prop<Option<String>>>,
        timezone: impl Into<Prop<Option<String>>>,
    ) -> Self {
        self.date_format(Some((format.into(), TIME)), timezone.into())
    }

    /// Describes dates relative to now in English, such as "2 days ago".
    #[must_use]
    pub fn since(self, timezone: impl Into<Prop<Option<String>>>) -> Self {
        self.date_format(None, timezone.into())
    }

    fn date_format(
        mut self,
        pattern: Option<(Prop<Option<String>>, &'static str)>,
        timezone: Prop<Option<String>>,
    ) -> Self {
        self.text().format = Some(Format::Date(DateFormatter { pattern, timezone }));
        self
    }

    /// Replaces the tooltip with the date formatted as [`Self::date`] does.
    #[must_use]
    pub fn date_tooltip(
        self,
        format: impl Into<Prop<Option<String>>>,
        timezone: impl Into<Prop<Option<String>>>,
    ) -> Self {
        self.tooltip_format(Some((format.into(), DATE)), timezone.into())
    }

    /// Replaces the tooltip with the date formatted as [`Self::date_time`] does.
    #[must_use]
    pub fn date_time_tooltip(
        self,
        format: impl Into<Prop<Option<String>>>,
        timezone: impl Into<Prop<Option<String>>>,
    ) -> Self {
        self.tooltip_format(Some((format.into(), DATE_TIME)), timezone.into())
    }

    /// Replaces the tooltip with the time formatted as [`Self::time`] does.
    #[must_use]
    pub fn time_tooltip(
        self,
        format: impl Into<Prop<Option<String>>>,
        timezone: impl Into<Prop<Option<String>>>,
    ) -> Self {
        self.tooltip_format(Some((format.into(), TIME)), timezone.into())
    }

    /// Replaces the tooltip with the date described relative to now, as [`Self::since`] does.
    #[must_use]
    pub fn since_tooltip(self, timezone: impl Into<Prop<Option<String>>>) -> Self {
        self.tooltip_format(None, timezone.into())
    }

    fn tooltip_format(
        mut self,
        pattern: Option<(Prop<Option<String>>, &'static str)>,
        timezone: Prop<Option<String>>,
    ) -> Self {
        self.component = self
            .component
            .date_tooltip(DateFormatter { pattern, timezone });
        self
    }

    /// Sets the timezone that dates display in when their format doesn't name one. Defaults to UTC.
    #[must_use]
    pub fn timezone(mut self, timezone: impl Into<Prop<Option<String>>>) -> Self {
        self.text().timezone = timezone.into();
        self
    }

    /// Formats numbers and numeric strings in English, with exactly `decimal_places` or at
    /// most `max_decimal_places` (by default at most 3), rounding half to even. Either
    /// separator replaces `.` or `,`. Other values display unchanged.
    #[must_use]
    pub fn numeric(
        mut self,
        decimal_places: impl Into<Prop<Option<usize>>>,
        decimal_separator: impl Into<Prop<Option<String>>>,
        thousands_separator: impl Into<Prop<Option<String>>>,
        max_decimal_places: impl Into<Prop<Option<usize>>>,
    ) -> Self {
        self.text().format = Some(Format::Numeric {
            decimal_places: decimal_places.into(),
            decimal_separator: decimal_separator.into(),
            thousands_separator: thousands_separator.into(),
            max_decimal_places: max_decimal_places.into(),
        });
        self
    }

    /// Formats numbers and numeric strings as an amount of an ISO 4217 `currency` in
    /// English, such as `€1,234.56`, after dividing by `divide_by` unless it's 0. Uses the
    /// currency's decimal places unless `decimal_places` is set. Other values display unchanged.
    #[must_use]
    pub fn money(
        mut self,
        currency: impl Into<Prop<String>>,
        divide_by: impl Into<Prop<u32>>,
        decimal_places: impl Into<Prop<Option<usize>>>,
    ) -> Self {
        self.text().format = Some(Format::Money {
            currency: currency.into(),
            divide_by: divide_by.into(),
            decimal_places: decimal_places.into(),
        });
        self
    }

    /// Shortens text longer than `length` characters and appends `end`. `None` removes the
    /// limit. HTML and Markdown aren't shortened.
    #[must_use]
    pub fn limit(
        mut self,
        length: impl Into<Prop<Option<usize>>>,
        end: impl Into<Prop<String>>,
    ) -> Self {
        let length = length.into();
        self.text().limit = (length.value() != Some(&None)).then(|| (length, end.into()));
        self
    }

    /// Keeps the first `words` words of longer text and appends `end`. `None` removes the
    /// limit. HTML and Markdown aren't shortened.
    #[must_use]
    pub fn words(
        mut self,
        words: impl Into<Prop<Option<usize>>>,
        end: impl Into<Prop<String>>,
    ) -> Self {
        let words = words.into();
        self.text().words = (words.value() != Some(&None)).then(|| (words, end.into()));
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

    /// Replaces the `prefixActions` slot, shown before the value.
    #[must_use]
    pub fn prefix_actions<Kind>(self, actions: impl Into<ComponentSchema<Kind>>) -> Self {
        self.slot("prefixActions", actions)
    }

    /// Replaces the `suffixActions` slot, shown after the value.
    #[must_use]
    pub fn suffix_actions<Kind>(self, actions: impl Into<ComponentSchema<Kind>>) -> Self {
        self.slot("suffixActions", actions)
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
    pub fn color(mut self, color: impl Into<Prop<Option<Color>>>) -> Self {
        self.text().color = color.into();
        self
    }

    /// Sets the icon beside the text. A callback runs for each value of a list.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<Option<String>>>) -> Self {
        self.text().icon = icon.into();
        self
    }

    /// Sets the icon color, by default the text color. A callback runs for each value of a list.
    #[must_use]
    pub fn icon_color(mut self, color: impl Into<Prop<Option<Color>>>) -> Self {
        self.text().icon_color = color.into();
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
    pub fn size(mut self, size: impl Into<Prop<Option<TextSize>>>) -> Self {
        self.text().size = size.into();
        self
    }

    /// Sets the font weight.
    #[must_use]
    pub fn weight(mut self, weight: impl Into<Prop<Option<FontWeight>>>) -> Self {
        self.text().weight = weight.into();
        self
    }

    /// Sets the font family.
    #[must_use]
    pub fn font_family(mut self, family: impl Into<Prop<Option<FontFamily>>>) -> Self {
        self.text().font_family = family.into();
        self
    }

    /// Truncates the text after this many lines. A zero count fails at render time.
    #[must_use]
    pub fn line_clamp(mut self, lines: impl Into<Prop<Option<usize>>>) -> Self {
        self.text().line_clamp = lines.into();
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
        self.text().copy_message = message.into().or_if_blank(COPY_MESSAGE);
        self
    }

    /// Sets how many milliseconds the copy message shows. Defaults to 2000. Zero fails at render time.
    #[must_use]
    pub fn copy_message_duration(mut self, milliseconds: impl Into<Prop<usize>>) -> Self {
        self.text().copy_message_duration = milliseconds.into();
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
    pub fn limit_list(mut self, limit: impl Into<Prop<Option<usize>>>) -> Self {
        self.text().limit_list = limit.into();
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

/// Formats an entry's dates for its text or tooltip.
#[derive(Clone, Debug)]
pub(super) struct DateFormatter {
    /// A strftime pattern with its default, or `None` to describe the time relative to now.
    pattern: Option<(Prop<Option<String>>, &'static str)>,
    timezone: Prop<Option<String>>,
}

impl DateFormatter {
    pub(super) fn has_expression(&self) -> bool {
        self.timezone.is_expression()
            || self
                .pattern
                .as_ref()
                .is_some_and(|(pattern, _)| pattern.is_expression())
    }

    /// The formatted date, or `None` when the value isn't a date.
    async fn format(
        &self,
        context: &Context,
        state: &Value,
        entry_timezone: &Prop<Option<String>>,
    ) -> laravel::Result<Option<String>> {
        let Some(moment) = format::moment(state) else {
            return Ok(None);
        };
        let timezone = match self.timezone.resolve(context).await? {
            Some(timezone) => timezone,
            None => entry_timezone
                .resolve(context)
                .await?
                .unwrap_or_else(|| "UTC".to_owned()),
        };
        let pattern = match &self.pattern {
            Some((pattern, default)) => Some(
                pattern
                    .resolve(context)
                    .await?
                    .unwrap_or_else(|| (*default).to_owned()),
            ),
            None => None,
        };

        format::date(moment, &timezone, pattern.as_deref()).map(Some)
    }
}

#[derive(Clone)]
enum Format {
    Using(FormatFn),
    Date(DateFormatter),
    Numeric {
        decimal_places: Prop<Option<usize>>,
        decimal_separator: Prop<Option<String>>,
        thousands_separator: Prop<Option<String>>,
        max_decimal_places: Prop<Option<usize>>,
    },
    Money {
        currency: Prop<String>,
        divide_by: Prop<u32>,
        decimal_places: Prop<Option<usize>>,
    },
}

impl Format {
    /// What's wrong with an expression among the arguments, which only the server resolves.
    fn expression_problem(&self) -> Option<&'static str> {
        match self {
            Self::Using(_) => None,
            Self::Date(date) => date.has_expression().then_some(
                "a text entry's date format and timezone take text or a closure, not an expression",
            ),
            Self::Numeric {
                decimal_places,
                decimal_separator,
                thousands_separator,
                max_decimal_places,
            } => (decimal_places.is_expression()
                || decimal_separator.is_expression()
                || thousands_separator.is_expression()
                || max_decimal_places.is_expression())
            .then_some("a text entry's numeric() takes values or closures, not expressions"),
            Self::Money {
                currency,
                divide_by,
                decimal_places,
            } => (currency.is_expression()
                || divide_by.is_expression()
                || decimal_places.is_expression())
            .then_some("a text entry's money() takes values or closures, not expressions"),
        }
    }

    async fn apply(
        &self,
        context: &Context,
        item: &Value,
        timezone: &Prop<Option<String>>,
    ) -> laravel::Result<Value> {
        match self {
            Self::Using(callback) => callback(context.clone(), item.clone()).await,
            Self::Date(date) => Ok(date
                .format(context, item, timezone)
                .await?
                .map_or_else(|| item.clone(), Value::String)),
            Self::Numeric {
                decimal_places,
                decimal_separator,
                thousands_separator,
                max_decimal_places,
            } => {
                let Some(number) = format::numeric(item) else {
                    return Ok(item.clone());
                };
                let (minimum, maximum) = match (
                    max_decimal_places.resolve(context).await?,
                    decimal_places.resolve(context).await?,
                ) {
                    (Some(maximum), _) => (0, maximum),
                    (None, Some(places)) => (places, places),
                    (None, None) => (0, 3),
                };
                let decimal_separator = decimal_separator.resolve(context).await?;
                let thousands_separator = thousands_separator.resolve(context).await?;
                let text = format::number(number, minimum, maximum);
                if decimal_separator.is_none() && thousands_separator.is_none() {
                    return Ok(Value::String(text));
                }

                let mut separated = String::with_capacity(text.len());
                for character in text.chars() {
                    match character {
                        ',' => separated.push_str(thousands_separator.as_deref().unwrap_or(",")),
                        '.' => separated.push_str(decimal_separator.as_deref().unwrap_or(".")),
                        character => separated.push(character),
                    }
                }
                Ok(Value::String(separated))
            }
            Self::Money {
                currency,
                divide_by,
                decimal_places,
            } => {
                let Some(mut amount) = format::numeric(item) else {
                    return Ok(item.clone());
                };
                let mut currency = currency.resolve(context).await?.to_uppercase();
                if currency.is_empty() {
                    "USD".clone_into(&mut currency);
                }
                let divide_by = divide_by.resolve(context).await?;
                if divide_by != 0 {
                    amount /= f64::from(divide_by);
                }

                Ok(Value::String(format::money(
                    amount,
                    &currency,
                    decimal_places.resolve(context).await?,
                )))
            }
        }
    }
}

impl fmt::Debug for Format {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Using(_) => formatter.write_str("<callback>"),
            Self::Date(date) => date.fmt(formatter),
            Self::Numeric { .. } => formatter.write_str("Numeric"),
            Self::Money { currency, .. } => write!(formatter, "Money({currency:?})"),
        }
    }
}

/// The settings a [`TextEntry`] adds to its [`Entry`].
#[derive(Clone, Debug)]
pub(super) struct TextSettings {
    format: Option<Format>,
    timezone: Prop<Option<String>>,
    limit: Option<(Prop<Option<usize>>, Prop<String>)>,
    words: Option<(Prop<Option<usize>>, Prop<String>)>,
    prefix: Option<Prop<String>>,
    suffix: Option<Prop<String>>,
    html: Prop<bool>,
    markdown: Prop<bool>,
    prose: Prop<bool>,
    color: Prop<Option<Color>>,
    icon: Prop<Option<String>>,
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
    copy_message_duration: Prop<usize>,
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
        let limit = |setting: &Option<(Prop<Option<usize>>, Prop<String>)>| {
            setting
                .as_ref()
                .is_some_and(|(count, end)| count.is_expression() || end.is_expression())
        };

        if let Some(problem) = self.format.as_ref().and_then(Format::expression_problem) {
            return Some(problem);
        }
        [
            (
                self.timezone.is_expression(),
                "a text entry's timezone() takes text or a closure, not an expression",
            ),
            (
                limit(&self.limit),
                "a text entry's limit() takes values or closures, not expressions",
            ),
            (
                limit(&self.words),
                "a text entry's words() takes values or closures, not expressions",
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
                self.copy_message_duration.is_expression(),
                "a text entry's copy_message_duration() takes a duration or a closure, not an expression",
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
            && self.html.is_local()
            && self.markdown.is_local()
            && self.prose.is_local()
            && self.color.is_local()
            && self.icon.is_local()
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
            && self.copy_message_duration.is_local()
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
        let html = self.html.resolve(context).await? || self.markdown.resolve(context).await?;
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
                Some(date) => props.insert("tooltip", self.date_text(date, context, state).await?),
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
                .prop("color", &self.color, context)
                .await?
                .prop("icon", &self.icon, context)
                .await?
                .prop("iconColor", &self.icon_color, context)
                .await?
        };

        let line_clamp = self.line_clamp.resolve(context).await?;
        if line_clamp == Some(0) {
            return Err(laravel::Error::msg("a line clamp must be positive"));
        }
        let copy_message_duration = self.copy_message_duration.resolve(context).await?;
        if copy_message_duration == 0 {
            return Err(laravel::Error::msg(
                "a copy message duration must be positive",
            ));
        }
        let copyable = self.copyable.resolve(context).await?;
        let list_with_line_breaks = self.list_with_line_breaks.resolve(context).await?;
        let bulleted = self.bulleted.resolve(context).await?;
        let list_with_line_breaks = list_with_line_breaks || bulleted;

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
            .insert("markdown", self.markdown.resolve(context).await?)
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
            .insert("copyMessageDuration", copy_message_duration)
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
            && list_with_line_breaks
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
                    items.push(self.list_item(context, entry, value, html).await?);
                }
                Some(items)
            }
            _ if self.can_display_state_in_browser() => None,
            // A single value takes its color, icon, link and tooltip from the entry's props,
            // which follow their expressions.
            _ => Some(vec![self.format_item(context, state, html).await?]),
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
    ) -> laravel::Result<TextItem> {
        let mut context = context.clone();
        context.entry_state = Some(Arc::new(value.clone()));
        let tooltip = match &entry.tooltip_date {
            Some(date) => self.date_text(date, &context, value).await?,
            None => non_empty(entry.tooltip.resolve(&context).await?),
        };

        Ok(TextItem {
            color: self.color.resolve(&context).await?,
            icon: self.icon.resolve(&context).await?,
            icon_color: self.icon_color.resolve(&context).await?,
            url: non_empty(entry.url.resolve(&context).await?),
            tooltip,
            ..self.format_item(&context, value, html).await?
        })
    }

    async fn format_item(
        &self,
        context: &Context,
        item: &Value,
        html: bool,
    ) -> laravel::Result<TextItem> {
        let formatted = match &self.format {
            Some(format) => format.apply(context, item, &self.timezone).await?,
            None => item.clone(),
        };
        let mut text = format::text(&formatted)?;

        if !html {
            if let Some((length, end)) = &self.limit
                && let Some(length) = length.resolve(context).await?
                && length > 0
            {
                text = format::limit(&text, length, &end.resolve(context).await?);
            }
            if let Some((words, end)) = &self.words
                && let Some(words) = words.resolve(context).await?
                && words > 0
            {
                text = format::words(&text, words, &end.resolve(context).await?);
            }
        }

        Ok(TextItem {
            prefix: optional_text(self.prefix.as_ref(), context).await?,
            text,
            suffix: optional_text(self.suffix.as_ref(), context).await?,
            copyable_state: optional_text(self.copyable_state.as_ref(), context).await?,
            color: None,
            icon: None,
            icon_color: None,
            url: None,
            tooltip: None,
        })
    }

    /// The value as a date, or as text when it isn't one.
    async fn date_text(
        &self,
        date: &DateFormatter,
        context: &Context,
        state: &Value,
    ) -> laravel::Result<Option<String>> {
        Ok(match date.format(context, state, &self.timezone).await? {
            Some(text) => Some(text),
            None => non_empty(format::text(state)?),
        })
    }
}

impl Default for TextSettings {
    fn default() -> Self {
        Self {
            format: None,
            timezone: Prop::fixed(None),
            limit: None,
            words: None,
            prefix: None,
            suffix: None,
            html: false.into(),
            markdown: false.into(),
            prose: false.into(),
            color: Prop::fixed(None),
            icon: Prop::fixed(None),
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
            copy_message: COPY_MESSAGE.into(),
            copy_message_duration: 2000.into(),
            list_with_line_breaks: false.into(),
            bulleted: false.into(),
            limit_list: Prop::fixed(None),
            expandable_limited_list: false.into(),
            separator: None,
        }
    }
}

fn default_props() -> [(&'static str, Value); 20] {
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
        ("copyMessageDuration", json!(2000)),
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
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct TextItem {
    prefix: Option<String>,
    text: String,
    suffix: Option<String>,
    copyable_state: Option<String>,
    color: Option<Color>,
    icon: Option<String>,
    icon_color: Option<Color>,
    url: Option<String>,
    tooltip: Option<String>,
}
