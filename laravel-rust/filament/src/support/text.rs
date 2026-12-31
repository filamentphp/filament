//! The text formatting that text entries and text columns share: formats, limits, affixes,
//! copying, lists and styles. Each owner keeps a [`TextFormatting`], adds its setters with
//! [`text_builders!`] and decides how the formatted values reach the browser.

use std::fmt;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Value, json};

use crate::forms::{CallbackFuture, SelectOption};
use crate::props::{Prop, non_empty};
use crate::support::date;
use crate::support::format::{self, FormattedNumber, MoneySettings, NumericSettings};
use crate::{Color, Context, FontFamily, FontWeight, HtmlString, IconPosition, TextSize};

pub(crate) type FormatFn =
    Arc<dyn Fn(Context, Value) -> CallbackFuture<FormattedState> + Send + Sync>;

pub(crate) const COPY_MESSAGE: &str = "filament::components/copyable.messages.copied";
const DATE: &str = "%b %-d, %Y";
const DATE_TIME: &str = "%b %-d, %Y %H:%M:%S";
const TIME: &str = "%H:%M:%S";

/// What a `format_state_using()` callback of a
/// [`TextEntry`](crate::infolists::TextEntry) or [`TextColumn`](crate::tables::TextColumn)
/// returns.
#[derive(Clone, Debug)]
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

/// Which date format a value or its tooltip uses.
#[derive(Clone, Copy, Debug)]
pub(crate) enum DateFormat {
    Date,
    DateTime,
    Time,
    /// Describes the time relative to now.
    Since,
}

/// The strftime formats set for [`DateFormat`]s, falling back to their defaults.
#[derive(Clone, Debug, Default)]
pub(crate) struct DateFormats {
    pub(crate) date: Option<Prop<String>>,
    pub(crate) date_time: Option<Prop<String>>,
    pub(crate) time: Option<Prop<String>>,
}

impl DateFormats {
    pub(crate) fn has_expression(&self) -> bool {
        [&self.date, &self.date_time, &self.time]
            .into_iter()
            .flatten()
            .any(Prop::is_expression)
    }

    pub(crate) fn is_local(&self) -> bool {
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

#[derive(Clone)]
pub(crate) enum Format {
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

/// The formatting settings that [`text_builders!`] sets.
#[derive(Clone, Debug)]
pub(crate) struct TextFormatting {
    pub(crate) format: Option<Format>,
    pub(crate) timezone: Prop<Option<String>>,
    pub(crate) date_formats: DateFormats,
    pub(crate) tooltip_date_formats: DateFormats,
    pub(crate) numeric: NumericSettings,
    pub(crate) money: MoneySettings,
    pub(crate) limit: Option<Prop<usize>>,
    pub(crate) limit_end: Prop<String>,
    pub(crate) words: Option<Prop<usize>>,
    pub(crate) words_end: Prop<String>,
    pub(crate) prefix: Option<Prop<String>>,
    pub(crate) suffix: Option<Prop<String>>,
    pub(crate) html: Prop<bool>,
    pub(crate) markdown: Prop<bool>,
    pub(crate) icon_color: Prop<Option<Color>>,
    pub(crate) icon_position: Prop<IconPosition>,
    pub(crate) badge: Prop<bool>,
    pub(crate) size: Prop<Option<TextSize>>,
    pub(crate) weight: Prop<Option<FontWeight>>,
    pub(crate) font_family: Prop<Option<FontFamily>>,
    pub(crate) line_clamp: Prop<Option<usize>>,
    pub(crate) copyable: Prop<bool>,
    pub(crate) copyable_state: Option<Prop<String>>,
    pub(crate) copy_message: Prop<String>,
    pub(crate) bulleted: Prop<bool>,
    pub(crate) limit_list: Prop<Option<usize>>,
    pub(crate) expandable_limited_list: Prop<bool>,
    pub(crate) separator: Option<Prop<String>>,
}

impl Default for TextFormatting {
    fn default() -> Self {
        Self {
            format: None,
            timezone: Prop::fixed(None),
            date_formats: DateFormats::default(),
            tooltip_date_formats: DateFormats::default(),
            numeric: NumericSettings::default(),
            money: MoneySettings::default(),
            limit: None,
            limit_end: "...".into(),
            words: None,
            words_end: "...".into(),
            prefix: None,
            suffix: None,
            html: false.into(),
            markdown: false.into(),
            icon_color: Prop::fixed(None),
            icon_position: IconPosition::Before.into(),
            badge: false.into(),
            size: Prop::fixed(None),
            weight: Prop::fixed(None),
            font_family: Prop::fixed(None),
            line_clamp: Prop::fixed(None),
            copyable: false.into(),
            copyable_state: None,
            copy_message: Prop::translated(COPY_MESSAGE),
            bulleted: false.into(),
            limit_list: Prop::fixed(None),
            expandable_limited_list: false.into(),
            separator: None,
        }
    }
}

impl TextFormatting {
    /// Whether a plain value needs the server to format it, rather than the browser
    /// displaying it as it is.
    pub(crate) fn needs_formatting(&self) -> bool {
        self.format.is_some()
            || self.separator.is_some()
            || self.limit.is_some()
            || self.words.is_some()
            || self.prefix.is_some()
            || self.suffix.is_some()
            || self.copyable_state.is_some()
    }

    /// Whether no setting is an application callback.
    pub(crate) fn is_local(&self) -> bool {
        let optional = |setting: &Option<Prop<String>>| setting.as_ref().is_none_or(Prop::is_local);
        let count = |setting: &Option<Prop<usize>>| setting.as_ref().is_none_or(Prop::is_local);

        !matches!(&self.format, Some(Format::Using(_)))
            && !matches!(&self.format, Some(Format::Money(currency)) if !currency.is_local())
            && self.timezone.is_local()
            && self.date_formats.is_local()
            && self.tooltip_date_formats.is_local()
            && optional(&self.numeric.locale)
            && count(&self.numeric.decimal_places)
            && optional(&self.numeric.decimal_separator)
            && optional(&self.numeric.thousands_separator)
            && count(&self.numeric.max_decimal_places)
            && optional(&self.money.locale)
            && self.money.divide_by.is_local()
            && count(&self.money.decimal_places)
            && count(&self.limit)
            && self.limit_end.is_local()
            && count(&self.words)
            && self.words_end.is_local()
            && optional(&self.prefix)
            && optional(&self.suffix)
            && self.html.is_local()
            && self.markdown.is_local()
            && self.icon_color.is_local()
            && self.icon_position.is_local()
            && self.badge.is_local()
            && self.size.is_local()
            && self.weight.is_local()
            && self.font_family.is_local()
            && self.line_clamp.is_local()
            && self.copyable.is_local()
            && optional(&self.copyable_state)
            && self.copy_message.is_local()
            && self.bulleted.is_local()
            && self.limit_list.is_local()
            && self.expandable_limited_list.is_local()
            && optional(&self.separator)
    }

    /// Splits text into a list at the separator.
    pub(crate) async fn split(&self, state: Value, context: &Context) -> laravel::Result<Value> {
        if let (Some(separator), Value::String(text)) = (&self.separator, &state)
            && let separator = separator.resolve(context).await?
            && !separator.is_empty()
        {
            return Ok(text.split(separator.as_str()).map(Value::from).collect());
        }
        Ok(state)
    }

    /// The list limit, which must be positive.
    pub(crate) async fn list_limit(&self, context: &Context) -> laravel::Result<Option<usize>> {
        let limit = self.limit_list.resolve(context).await?;
        if limit == Some(0) {
            return Err(laravel::Error::msg("a list limit must be positive"));
        }
        Ok(limit)
    }

    /// The line clamp, which must be positive.
    pub(crate) async fn line_clamp(&self, context: &Context) -> laravel::Result<Option<usize>> {
        let lines = self.line_clamp.resolve(context).await?;
        if lines == Some(0) {
            return Err(laravel::Error::msg("a line clamp must be positive"));
        }
        Ok(lines)
    }

    /// Formats one value, unless the owner supplies its `text`, then applies the limits and
    /// affixes.
    pub(crate) async fn format_item(
        &self,
        context: &Context,
        item: &Value,
        html: bool,
        option: Option<&SelectOption>,
        text: Option<TextItem>,
    ) -> laravel::Result<TextItem> {
        let mut formatted = match (text, &self.format) {
            (Some(text), _) => text,
            (None, Some(format)) => self.apply(format, context, item).await?,
            (None, None) if let Some(option) = option => {
                TextItem::from(option.label().into_owned())
            }
            (None, None) => TextItem::from(format::text(item)?),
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
    pub(crate) async fn date_text(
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
                FormattedState::Html(html) => Ok(html.into()),
            },
            Format::Date(date) => match self
                .format_date(&self.date_formats, *date, context, item)
                .await?
            {
                Some(text) => Ok(text.into()),
                None => Ok(format::text(item)?.into()),
            },
            Format::Numeric => Ok(match self.numeric.format(item, context).await? {
                Some(number) => number.into(),
                None => format::text(item)?.into(),
            }),
            Format::Money(currency) => {
                Ok(match self.money.format(currency, item, context).await? {
                    Some(amount) => amount.into(),
                    None => format::text(item)?.into(),
                })
            }
        }
    }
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

/// One displayed value, as a text entry sends it.
#[derive(Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct TextItem {
    pub(crate) prefix: Option<String>,
    pub(crate) text: Value,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(crate) number_locale: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(crate) currency: Option<String>,
    pub(crate) suffix: Option<String>,
    pub(crate) copyable_state: Option<String>,
    pub(crate) color: Option<Color>,
    pub(crate) icon: Option<String>,
    pub(crate) icon_color: Option<Color>,
    pub(crate) url: Option<String>,
    pub(crate) tooltip: Option<String>,
}

impl From<String> for TextItem {
    fn from(text: String) -> Self {
        Self {
            text: text.into(),
            ..Self::default()
        }
    }
}

impl From<HtmlString> for TextItem {
    fn from(html: HtmlString) -> Self {
        Self {
            text: json!(html),
            ..Self::default()
        }
    }
}

impl From<FormattedNumber> for TextItem {
    fn from(number: FormattedNumber) -> Self {
        Self {
            text: number.text.into(),
            number_locale: number.number_locale,
            currency: number.currency,
            ..Self::default()
        }
    }
}

/// Adds the shared text formatting setters to `$owner`, which provides
/// `fn formatting(&mut self) -> &mut TextFormatting` and
/// `fn set_date_tooltip(self, DateFormat) -> Self`.
macro_rules! text_builders {
    ($owner:ty $(, $generic:ident)?) => {
        impl$(<$generic>)? $owner {
            /// Removes the current formatter, including a date, number or money format.
            #[must_use]
            pub fn without_format_state_using(mut self) -> Self {
                self.formatting().format = None;
                self
            }

            /// Formats `YYYY-MM-DD HH:MM:SS` (read as UTC) and RFC 3339 strings and Unix
            /// timestamps in the [`Self::timezone`], by default as "Mar 4, 2026". Other values
            /// display unchanged.
            #[must_use]
            pub fn date(mut self) -> Self {
                self.formatting().format = Some($crate::support::text::Format::Date(
                    $crate::support::text::DateFormat::Date,
                ));
                self
            }

            /// Sets the strftime format for [`Self::date`], by default `%b %-d, %Y`.
            #[must_use]
            pub fn date_format(mut self, format: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().date_formats.date = Some(format.into());
                self
            }

            /// Formats dates as [`Self::date`] does, by default as "Mar 4, 2026 14:30:00".
            #[must_use]
            pub fn date_time(mut self) -> Self {
                self.formatting().format = Some($crate::support::text::Format::Date(
                    $crate::support::text::DateFormat::DateTime,
                ));
                self
            }

            /// Sets the strftime format for [`Self::date_time`], by default `%b %-d, %Y %H:%M:%S`.
            #[must_use]
            pub fn date_time_format(
                mut self,
                format: impl Into<$crate::props::Prop<String>>,
            ) -> Self {
                self.formatting().date_formats.date_time = Some(format.into());
                self
            }

            /// Formats dates as [`Self::date`] does, by default as "14:30:00".
            #[must_use]
            pub fn time(mut self) -> Self {
                self.formatting().format = Some($crate::support::text::Format::Date(
                    $crate::support::text::DateFormat::Time,
                ));
                self
            }

            /// Sets the strftime format for [`Self::time`], by default `%H:%M:%S`.
            #[must_use]
            pub fn time_format(mut self, format: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().date_formats.time = Some(format.into());
                self
            }

            /// Describes dates relative to now in the request's locale, such as "2 days ago".
            #[must_use]
            pub fn since(mut self) -> Self {
                self.formatting().format = Some($crate::support::text::Format::Date(
                    $crate::support::text::DateFormat::Since,
                ));
                self
            }

            /// Replaces the tooltip with the date formatted as [`Self::date`] does.
            #[must_use]
            pub fn date_tooltip(self) -> Self {
                self.set_date_tooltip($crate::support::text::DateFormat::Date)
            }

            /// Sets the strftime format for [`Self::date_tooltip`], by default `%b %-d, %Y`.
            #[must_use]
            pub fn date_tooltip_format(
                mut self,
                format: impl Into<$crate::props::Prop<String>>,
            ) -> Self {
                self.formatting().tooltip_date_formats.date = Some(format.into());
                self
            }

            /// Replaces the tooltip with the date formatted as [`Self::date_time`] does.
            #[must_use]
            pub fn date_time_tooltip(self) -> Self {
                self.set_date_tooltip($crate::support::text::DateFormat::DateTime)
            }

            /// Sets the strftime format for [`Self::date_time_tooltip`], by default
            /// `%b %-d, %Y %H:%M:%S`.
            #[must_use]
            pub fn date_time_tooltip_format(
                mut self,
                format: impl Into<$crate::props::Prop<String>>,
            ) -> Self {
                self.formatting().tooltip_date_formats.date_time = Some(format.into());
                self
            }

            /// Replaces the tooltip with the time formatted as [`Self::time`] does.
            #[must_use]
            pub fn time_tooltip(self) -> Self {
                self.set_date_tooltip($crate::support::text::DateFormat::Time)
            }

            /// Sets the strftime format for [`Self::time_tooltip`], by default `%H:%M:%S`.
            #[must_use]
            pub fn time_tooltip_format(
                mut self,
                format: impl Into<$crate::props::Prop<String>>,
            ) -> Self {
                self.formatting().tooltip_date_formats.time = Some(format.into());
                self
            }

            /// Replaces the tooltip with the date described relative to now, as
            /// [`Self::since`] does.
            #[must_use]
            pub fn since_tooltip(self) -> Self {
                self.set_date_tooltip($crate::support::text::DateFormat::Since)
            }

            /// Sets the timezone that dates and date tooltips display in when their format
            /// doesn't name one. Defaults to UTC.
            #[must_use]
            pub fn timezone(mut self, timezone: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().timezone = timezone.into().optional();
                self
            }

            /// Formats numbers and numeric strings in English with at most 3 decimal places,
            /// rounding half to even. Other values display unchanged.
            #[must_use]
            pub fn numeric(mut self) -> Self {
                self.formatting().format = Some($crate::support::text::Format::Numeric);
                self
            }

            /// Displays numbers in this locale unless a custom separator is set.
            #[must_use]
            pub fn numeric_locale(mut self, locale: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().numeric.locale = $crate::props::unless_empty(locale.into());
                self
            }

            /// Restores English number formatting.
            #[must_use]
            pub fn without_numeric_locale(mut self) -> Self {
                self.formatting().numeric.locale = None;
                self
            }

            /// Shows exactly this many decimal places in [`Self::numeric`].
            #[must_use]
            pub fn numeric_decimal_places(
                mut self,
                places: impl Into<$crate::props::Prop<usize>>,
            ) -> Self {
                self.formatting().numeric.decimal_places = Some(places.into());
                self
            }

            /// Replaces `.` in [`Self::numeric`].
            #[must_use]
            pub fn numeric_decimal_separator(
                mut self,
                separator: impl Into<$crate::props::Prop<String>>,
            ) -> Self {
                self.formatting().numeric.decimal_separator = Some(separator.into());
                self
            }

            /// Clears the custom decimal separator.
            #[must_use]
            pub fn without_numeric_decimal_separator(mut self) -> Self {
                self.formatting().numeric.decimal_separator = None;
                self
            }

            /// Replaces `,` between thousands in [`Self::numeric`]. Empty text removes it.
            #[must_use]
            pub fn numeric_thousands_separator(
                mut self,
                separator: impl Into<$crate::props::Prop<String>>,
            ) -> Self {
                self.formatting().numeric.thousands_separator = Some(separator.into());
                self
            }

            /// Clears the custom thousands separator.
            #[must_use]
            pub fn without_numeric_thousands_separator(mut self) -> Self {
                self.formatting().numeric.thousands_separator = None;
                self
            }

            /// Shows at most this many decimal places in [`Self::numeric`], without trailing
            /// zeros. Takes precedence over [`Self::numeric_decimal_places`].
            #[must_use]
            pub fn numeric_max_decimal_places(
                mut self,
                places: impl Into<$crate::props::Prop<usize>>,
            ) -> Self {
                self.formatting().numeric.max_decimal_places = Some(places.into());
                self
            }

            /// Formats numbers and numeric strings as an amount of an ISO 4217 `currency` in
            /// English, such as `€1,234.56`, with the currency's decimal places. Other values
            /// display unchanged.
            #[must_use]
            pub fn money(mut self, currency: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().format =
                    Some($crate::support::text::Format::Money(currency.into()));
                self
            }

            /// Displays monetary amounts in this locale.
            #[must_use]
            pub fn money_locale(mut self, locale: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().money.locale = $crate::props::unless_empty(locale.into());
                self
            }

            /// Restores English money formatting.
            #[must_use]
            pub fn without_money_locale(mut self) -> Self {
                self.formatting().money.locale = None;
                self
            }

            /// Divides amounts before [`Self::money`] formats them, such as by 100 for cents.
            /// 0 leaves them unchanged.
            #[must_use]
            pub fn money_divide_by(mut self, divisor: impl Into<$crate::props::Prop<u32>>) -> Self {
                self.formatting().money.divide_by = divisor.into();
                self
            }

            /// Shows this many decimal places in [`Self::money`] instead of the currency's.
            #[must_use]
            pub fn money_decimal_places(
                mut self,
                places: impl Into<$crate::props::Prop<usize>>,
            ) -> Self {
                self.formatting().money.decimal_places = Some(places.into());
                self
            }

            /// Shortens text longer than `length` characters and appends [`Self::limit_end`].
            /// HTML and Markdown aren't shortened.
            #[must_use]
            pub fn limit(mut self, length: impl Into<$crate::props::Prop<usize>>) -> Self {
                self.formatting().limit = Some(length.into());
                self
            }

            /// Removes the character limit.
            #[must_use]
            pub fn without_limit(mut self) -> Self {
                self.formatting().limit = None;
                self
            }

            /// Sets the text that [`Self::limit`] appends, by default `...`.
            #[must_use]
            pub fn limit_end(mut self, end: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().limit_end = end.into();
                self
            }

            /// Keeps the first `words` words of longer text and appends [`Self::words_end`].
            /// HTML and Markdown aren't shortened.
            #[must_use]
            pub fn words(mut self, words: impl Into<$crate::props::Prop<usize>>) -> Self {
                self.formatting().words = Some(words.into());
                self
            }

            /// Removes the word limit.
            #[must_use]
            pub fn without_words(mut self) -> Self {
                self.formatting().words = None;
                self
            }

            /// Sets the text that [`Self::words`] appends, by default `...`.
            #[must_use]
            pub fn words_end(mut self, end: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().words_end = end.into();
                self
            }

            /// Shows text before each value. Empty text removes it.
            #[must_use]
            pub fn prefix(mut self, prefix: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().prefix = $crate::props::unless_empty(prefix.into());
                self
            }

            /// Shows text after each value. Empty text removes it.
            #[must_use]
            pub fn suffix(mut self, suffix: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().suffix = $crate::props::unless_empty(suffix.into());
                self
            }

            /// Sets whether the browser sanitizes the text and renders it as HTML.
            #[must_use]
            pub fn html(mut self, html: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.formatting().html = html.into();
                self
            }

            /// Sets whether the browser converts the text from Markdown and renders it as
            /// sanitized HTML.
            #[must_use]
            pub fn markdown(mut self, markdown: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.formatting().markdown = markdown.into();
                self
            }

            /// Sets the icon color, by default the text color. A callback runs for each value
            /// of a list.
            #[must_use]
            pub fn icon_color(mut self, color: impl Into<$crate::props::Prop<$crate::Color>>) -> Self {
                self.formatting().icon_color = color.into().optional();
                self
            }

            /// Sets whether the icon sits before or after the text. Defaults to
            /// [`IconPosition::Before`](crate::IconPosition::Before).
            #[must_use]
            pub fn icon_position(
                mut self,
                position: impl Into<$crate::props::Prop<$crate::IconPosition>>,
            ) -> Self {
                self.formatting().icon_position = position.into();
                self
            }

            /// Sets whether each value appears as a badge.
            #[must_use]
            pub fn badge(mut self, badge: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.formatting().badge = badge.into();
                self
            }

            /// Sets the font size.
            #[must_use]
            pub fn size(mut self, size: impl Into<$crate::props::Prop<$crate::TextSize>>) -> Self {
                self.formatting().size = size.into().optional();
                self
            }

            /// Sets the font weight.
            #[must_use]
            pub fn weight(
                mut self,
                weight: impl Into<$crate::props::Prop<$crate::FontWeight>>,
            ) -> Self {
                self.formatting().weight = weight.into().optional();
                self
            }

            /// Sets the font family.
            #[must_use]
            pub fn font_family(
                mut self,
                family: impl Into<$crate::props::Prop<$crate::FontFamily>>,
            ) -> Self {
                self.formatting().font_family = family.into().optional();
                self
            }

            /// Truncates the text after this many lines. A zero count fails at render time.
            #[must_use]
            pub fn line_clamp(mut self, lines: impl Into<$crate::props::Prop<usize>>) -> Self {
                self.formatting().line_clamp = lines.into().optional();
                self
            }

            /// Sets whether clicking a value copies it.
            #[must_use]
            pub fn copyable(mut self, copyable: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.formatting().copyable = copyable.into();
                self
            }

            /// Copies this text instead of each displayed value. Empty text removes it.
            #[must_use]
            pub fn copyable_state(mut self, state: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().copyable_state = $crate::props::unless_empty(state.into());
                self
            }

            /// Sets the message shown after copying. Defaults to "Copied", which blank text
            /// restores.
            #[must_use]
            pub fn copy_message(mut self, message: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().copy_message = message
                    .into()
                    .or_translated_if_blank($crate::support::text::COPY_MESSAGE);
                self
            }

            /// Sets whether each value of a list sits on its own line after a bullet.
            #[must_use]
            pub fn bulleted(mut self, bulleted: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.formatting().bulleted = bulleted.into();
                self
            }

            /// Shows only this many values of a list, followed by how many more there are.
            /// A zero limit fails at render time.
            #[must_use]
            pub fn limit_list(mut self, limit: impl Into<$crate::props::Prop<usize>>) -> Self {
                self.formatting().limit_list = limit.into().optional();
                self
            }

            /// Sets whether the user can expand a limited list with line breaks to show every
            /// value.
            #[must_use]
            pub fn expandable_limited_list(
                mut self,
                expandable: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                self.formatting().expandable_limited_list = expandable.into();
                self
            }

            /// Splits text state into a list at this separator. Empty text removes it.
            #[must_use]
            pub fn separator(mut self, separator: impl Into<$crate::props::Prop<String>>) -> Self {
                self.formatting().separator = $crate::props::unless_empty(separator.into());
                self
            }
        }
    };
}
pub(crate) use text_builders;
