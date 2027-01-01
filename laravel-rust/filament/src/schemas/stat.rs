use std::cmp::Ordering;
use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Number, Value, json};

use super::text::Content;
use super::{Component, CustomComponent, TextContent};
use crate::forms::CallbackFuture;
use crate::infolists::FormattedState;
use crate::props::{Prop, Props, non_empty, unless_empty};
use crate::support::format::{self, MoneySettings, NumericSettings};
use crate::{Color, Context, IconPosition};

const PLACEHOLDER: &str = "filament-widgets::stats-overview.stat.placeholder";

type FormatFn = Arc<dyn Fn(Context, Value) -> CallbackFuture<FormattedState> + Send + Sync>;

/// A labelled value in a page or form, such as total revenue, with an optional description
/// and trend chart. Lazy loading, polling and real-time updates refresh the whole stat.
#[derive(Clone, Debug)]
pub struct Stat {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(Stat);

impl Stat {
    /// Creates a stat with a label and a value. The label takes plain text, an
    /// [`HtmlString`](crate::HtmlString) or a callback returning either. The value takes text,
    /// a number, a boolean, an [`HtmlString`](crate::HtmlString), `()` for none, or a callback
    /// that reads any of them from the [`Context`] on each read.
    #[must_use]
    pub fn new<LabelKind, ValueKind>(
        label: impl Into<TextContent<LabelKind>>,
        value: impl Into<StatValue<ValueKind>>,
    ) -> Self {
        Self {
            component: CustomComponent::new("stat", ()),
            settings: Settings {
                label: label.into().0,
                value: value.into().0,
                format: None,
                numeric: NumericSettings::default(),
                money: MoneySettings::default(),
                prefix: None,
                suffix: None,
                placeholder: None,
                icon: None,
                description: None,
                description_icon: None,
                description_icon_position: IconPosition::After.into(),
                color: None,
                description_color: None,
                chart_color: None,
                chart: None,
                url: None,
                open_url_in_new_tab: false.into(),
            },
        }
    }

    /// Replaces the label, as [`Self::new`] takes it. When a key is needed, a fixed plain
    /// label and the state path supply it by default.
    #[must_use]
    pub fn label<Kind>(mut self, label: impl Into<TextContent<Kind>>) -> Self {
        self.settings.label = label.into().0;
        self
    }

    /// Replaces the value, as [`Self::new`] takes it. `()`, empty text and whitespace show the
    /// placeholder. Zero and `false` are values.
    #[must_use]
    pub fn value<Kind>(mut self, value: impl Into<StatValue<Kind>>) -> Self {
        self.settings.value = value.into().0;
        self
    }

    /// Formats a value that isn't blank, before the prefix and suffix are added. The callback
    /// receives the value and returns a scalar or [`HtmlString`](crate::HtmlString), and a
    /// blank result shows the placeholder. Replaces [`Self::numeric`] and [`Self::money`]. HTML
    /// values aren't formatted.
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
        self.settings.format = Some(Format::Using(callback));
        self
    }

    /// Removes the current formatter, including a number or money format.
    #[must_use]
    pub fn without_format_state_using(mut self) -> Self {
        self.settings.format = None;
        self
    }

    /// Formats numbers and numeric strings in English with at most 3 decimal places, rounding
    /// half to even. Other values display unchanged.
    #[must_use]
    pub fn numeric(mut self) -> Self {
        self.settings.format = Some(Format::Numeric);
        self
    }

    /// Displays numbers in this locale unless a custom separator is set.
    #[must_use]
    pub fn numeric_locale(mut self, locale: impl Into<Prop<String>>) -> Self {
        self.settings.numeric.locale = unless_empty(locale.into());
        self
    }

    /// Restores English number formatting.
    #[must_use]
    pub fn without_numeric_locale(mut self) -> Self {
        self.settings.numeric.locale = None;
        self
    }

    /// Shows exactly this many decimal places in [`Self::numeric`].
    #[must_use]
    pub fn numeric_decimal_places(mut self, places: impl Into<Prop<usize>>) -> Self {
        self.settings.numeric.decimal_places = Some(places.into());
        self
    }

    /// Replaces `.` in [`Self::numeric`].
    #[must_use]
    pub fn numeric_decimal_separator(mut self, separator: impl Into<Prop<String>>) -> Self {
        self.settings.numeric.decimal_separator = Some(separator.into());
        self
    }

    /// Clears the custom decimal separator.
    #[must_use]
    pub fn without_numeric_decimal_separator(mut self) -> Self {
        self.settings.numeric.decimal_separator = None;
        self
    }

    /// Replaces `,` between thousands in [`Self::numeric`]. Empty text removes it.
    #[must_use]
    pub fn numeric_thousands_separator(mut self, separator: impl Into<Prop<String>>) -> Self {
        self.settings.numeric.thousands_separator = Some(separator.into());
        self
    }

    /// Clears the custom thousands separator.
    #[must_use]
    pub fn without_numeric_thousands_separator(mut self) -> Self {
        self.settings.numeric.thousands_separator = None;
        self
    }

    /// Shows at most this many decimal places in [`Self::numeric`], without trailing zeros.
    /// Takes precedence over [`Self::numeric_decimal_places`].
    #[must_use]
    pub fn numeric_max_decimal_places(mut self, places: impl Into<Prop<usize>>) -> Self {
        self.settings.numeric.max_decimal_places = Some(places.into());
        self
    }

    /// Formats numbers and numeric strings as an amount of an ISO 4217 `currency` in English,
    /// such as `€1,234.56`, with the currency's decimal places. Other values display unchanged.
    #[must_use]
    pub fn money(mut self, currency: impl Into<Prop<String>>) -> Self {
        self.settings.format = Some(Format::Money(currency.into()));
        self
    }

    /// Displays monetary amounts in this locale.
    #[must_use]
    pub fn money_locale(mut self, locale: impl Into<Prop<String>>) -> Self {
        self.settings.money.locale = unless_empty(locale.into());
        self
    }

    /// Restores English money formatting.
    #[must_use]
    pub fn without_money_locale(mut self) -> Self {
        self.settings.money.locale = None;
        self
    }

    /// Divides amounts before [`Self::money`] formats them, such as by 100 for cents.
    /// 0 leaves them unchanged.
    #[must_use]
    pub fn money_divide_by(mut self, divisor: impl Into<Prop<u32>>) -> Self {
        self.settings.money.divide_by = divisor.into();
        self
    }

    /// Shows this many decimal places in [`Self::money`] instead of the currency's.
    #[must_use]
    pub fn money_decimal_places(mut self, places: impl Into<Prop<usize>>) -> Self {
        self.settings.money.decimal_places = Some(places.into());
        self
    }

    /// Adds text before a value that isn't blank, such as a unit.
    #[must_use]
    pub fn prefix(mut self, prefix: impl Into<Prop<String>>) -> Self {
        self.settings.prefix = Some(prefix.into());
        self
    }

    /// Adds text after a value that isn't blank, such as a unit.
    #[must_use]
    pub fn suffix(mut self, suffix: impl Into<Prop<String>>) -> Self {
        self.settings.suffix = Some(suffix.into());
        self
    }

    /// Replaces "No data", which shows when the value is blank, as [`Self::label`] takes it.
    #[must_use]
    pub fn placeholder<Kind>(mut self, placeholder: impl Into<TextContent<Kind>>) -> Self {
        self.settings.placeholder = Some(placeholder.into().0);
        self
    }

    /// Restores the default placeholder, "No data".
    #[must_use]
    pub fn without_placeholder(mut self) -> Self {
        self.settings.placeholder = None;
        self
    }

    /// Sets the icon beside the label: an icon name, such as a [`Heroicon`](crate::Heroicon),
    /// or a callback. Empty text removes it.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.settings.icon = Some(icon.into());
        self
    }

    /// Removes the icon beside the label.
    #[must_use]
    pub fn without_icon(mut self) -> Self {
        self.settings.icon = None;
        self
    }

    /// Sets the text below the value, as [`Self::label`] takes it. Without a description, a
    /// [chart](Self::chart) with two or more values describes its trend.
    #[must_use]
    pub fn description<Kind>(mut self, description: impl Into<TextContent<Kind>>) -> Self {
        self.settings.description = Some(description.into().0);
        self
    }

    /// Removes the description, so a stat with a [chart](Self::chart) describes its trend
    /// again.
    #[must_use]
    pub fn without_description(mut self) -> Self {
        self.settings.description = None;
        self
    }

    /// Sets the icon beside the description: an icon name, such as a
    /// [`Heroicon`](crate::Heroicon), or a callback.
    #[must_use]
    pub fn description_icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.settings.description_icon = Some(icon.into());
        self
    }

    /// Removes the description icon.
    #[must_use]
    pub fn without_description_icon(mut self) -> Self {
        self.settings.description_icon = None;
        self
    }

    /// Puts the description icon [`IconPosition::Before`] or [`IconPosition::After`] the
    /// description. Defaults to after.
    #[must_use]
    pub fn description_icon_position(mut self, position: impl Into<Prop<IconPosition>>) -> Self {
        self.settings.description_icon_position = position.into();
        self
    }

    /// Colors the description and the trend chart.
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings.color = Some(color.into());
        self
    }

    /// Colors only the description, instead of [`Self::color`].
    #[must_use]
    pub fn description_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings.description_color = Some(color.into());
        self
    }

    /// Colors only the trend chart, instead of [`Self::color`].
    #[must_use]
    pub fn chart_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings.chart_color = Some(color.into());
        self
    }

    /// Draws recent values as a small line chart: numbers in order, such as `[7, 2, 10]`, or
    /// labelled, such as `[("Mon", 7), ("Tue", 2)]`. `None` marks a missing value, and
    /// a callback reads the values on each read. No values draw no chart.
    #[must_use]
    pub fn chart<Kind>(mut self, chart: impl Into<StatChart<Kind>>) -> Self {
        self.settings.chart = Some(chart.into().0);
        self
    }

    /// Removes the chart.
    #[must_use]
    pub fn without_chart(mut self) -> Self {
        self.settings.chart = None;
        self
    }

    /// Links the whole stat to a relative or HTTP(S) URL. Validate untrusted destinations first.
    #[must_use]
    pub fn url(mut self, url: impl Into<Prop<String>>) -> Self {
        self.settings.url = Some(url.into());
        self
    }

    /// Removes the link.
    #[must_use]
    pub fn without_url(mut self) -> Self {
        self.settings.url = None;
        self
    }

    /// Sets whether the link opens in a new tab. Defaults to false.
    #[must_use]
    pub fn open_url_in_new_tab(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.open_url_in_new_tab = condition.into();
        self
    }
}

impl From<Stat> for Component {
    fn from(stat: Stat) -> Self {
        let Stat {
            mut component,
            settings,
        } = stat;
        component.assert_leaf(&[]);

        let needs_key = component.needs_key();
        // A stat whose data can change, such as with page filters, refreshes by key.
        let is_dynamic = !settings.value.is_local()
            || settings
                .chart
                .as_ref()
                .is_some_and(|chart| !chart.is_local())
            || match &settings.description {
                Some(Content::Plain(text)) => !text.is_local(),
                Some(Content::Html(html)) => !html.is_local(),
                None => false,
            };
        if (needs_key || is_dynamic)
            && let Content::Plain(label) = &settings.label
        {
            component.infer_key_from_heading(label);
        }

        let has_expression = settings.has_expression();
        component = component.validate_using(move |component| {
            if needs_key && component.get_key().is_none_or(|key| key.trim().is_empty()) {
                return Err(vec!["a stat needs key() or a fixed label".to_owned()]);
            }
            if has_expression {
                return Err(vec!["stat settings do not accept expressions".to_owned()]);
            }
            Ok(())
        });

        let settings = Arc::new(settings);
        component
            .props(move |context: Context| {
                let settings = Arc::clone(&settings);
                async move { settings.props(&context).await }
            })
            .into()
    }
}

#[derive(Clone)]
enum Format {
    Using(FormatFn),
    Numeric,
    Money(Prop<String>),
}

impl fmt::Debug for Format {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Using(_) => formatter.write_str("<callback>"),
            Self::Numeric => formatter.write_str("Numeric"),
            Self::Money(currency) => write!(formatter, "Money({currency:?})"),
        }
    }
}

#[derive(Clone, Debug)]
struct Settings {
    label: Content,
    value: Prop<FormattedState>,
    format: Option<Format>,
    numeric: NumericSettings,
    money: MoneySettings,
    prefix: Option<Prop<String>>,
    suffix: Option<Prop<String>>,
    placeholder: Option<Content>,
    icon: Option<Prop<String>>,
    description: Option<Content>,
    description_icon: Option<Prop<String>>,
    description_icon_position: Prop<IconPosition>,
    color: Option<Prop<Color>>,
    description_color: Option<Prop<Color>>,
    chart_color: Option<Prop<Color>>,
    chart: Option<Prop<Trend>>,
    url: Option<Prop<String>>,
    open_url_in_new_tab: Prop<bool>,
}

impl Settings {
    /// Whether any setting is an expression. The server resolves every setting.
    fn has_expression(&self) -> bool {
        let text =
            |content: &Content| matches!(content, Content::Plain(text) if text.is_expression());

        text(&self.label)
            || [&self.placeholder, &self.description]
                .into_iter()
                .flatten()
                .any(text)
            || [
                &self.prefix,
                &self.suffix,
                &self.icon,
                &self.description_icon,
                &self.url,
            ]
            .into_iter()
            .flatten()
            .any(Prop::is_expression)
            || [&self.color, &self.description_color, &self.chart_color]
                .into_iter()
                .flatten()
                .any(Prop::is_expression)
            || matches!(&self.format, Some(Format::Money(currency)) if currency.is_expression())
            || self.numeric.has_expression()
            || self.money.has_expression()
            || self.description_icon_position.is_expression()
            || self.open_url_in_new_tab.is_expression()
    }

    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let value = self.value(context).await?;
        let chart = match &self.chart {
            Some(chart) => {
                Some(chart.resolve(context).await?).filter(|chart| !chart.values.is_empty())
            }
            None => None,
        };
        let color = optional(self.color.as_ref(), context).await?;
        let description = match &self.description {
            Some(description) => filled(description, context).await?,
            None => None,
        };
        let description = description.or_else(|| {
            chart
                .as_ref()
                .and_then(|chart| describe_trend(&chart.values))
                .map(Value::String)
        });
        let placeholder = match &self.placeholder {
            Some(placeholder) => filled(placeholder, context).await?,
            None => None,
        }
        .unwrap_or_else(|| Value::String(crate::localization::get(PLACEHOLDER)));

        let mut props = value
            .insert("label", content(&self.label, context).await?)
            .insert("placeholder", placeholder);
        if let Some(icon) = &self.icon
            && icon.value().is_none_or(|icon| !icon.is_empty())
        {
            props = props.insert("icon", non_empty(icon.resolve(context).await?));
        }

        Ok(props
            .insert("description", description)
            .insert(
                "descriptionIcon",
                optional_text(self.description_icon.as_ref(), context).await?,
            )
            .insert(
                "descriptionIconPosition",
                self.description_icon_position.resolve(context).await?,
            )
            .insert(
                "descriptionColor",
                optional(self.description_color.as_ref(), context)
                    .await?
                    .or_else(|| color.clone()),
            )
            .insert("chart", chart)
            .insert(
                "chartColor",
                optional(self.chart_color.as_ref(), context)
                    .await?
                    .or(color),
            )
            .insert("url", optional_text(self.url.as_ref(), context).await?)
            .insert(
                "openUrlInNewTab",
                self.open_url_in_new_tab.resolve(context).await?,
            ))
    }

    /// The formatted value with its prefix and suffix, or nulls when the value is blank. A
    /// number formatted for a locale also sends the locale, and its currency for money.
    async fn value(&self, context: &Context) -> laravel::Result<Props> {
        let value = match self.value.resolve(context).await? {
            FormattedState::Html(html) if html.as_str().trim().is_empty() => None,
            FormattedState::Html(html) => Some(DisplayedValue::from(json!(html))),
            FormattedState::Scalar(Value::Null) => None,
            FormattedState::Scalar(Value::String(text)) if text.trim().is_empty() => None,
            FormattedState::Scalar(state) => self.format(state, context).await?,
        };
        let Some(value) = value else {
            return Ok(Props::new()
                .insert("value", Value::Null)
                .insert("prefix", Value::Null)
                .insert("suffix", Value::Null));
        };

        let mut props = Props::new()
            .insert("value", value.text)
            .insert(
                "prefix",
                optional_text(self.prefix.as_ref(), context).await?,
            )
            .insert(
                "suffix",
                optional_text(self.suffix.as_ref(), context).await?,
            );
        if let Some(locale) = value.number_locale {
            props = props.insert("numberLocale", locale);
        }
        if let Some(currency) = value.currency {
            props = props.insert("currency", currency);
        }
        Ok(props)
    }

    /// The formatted value, or `None` when a [`Format::Using`] callback returns a blank one.
    async fn format(
        &self,
        state: Value,
        context: &Context,
    ) -> laravel::Result<Option<DisplayedValue>> {
        let number = match &self.format {
            None => None,
            Some(Format::Numeric) => self.numeric.format(&state, context).await?,
            Some(Format::Money(currency)) => self.money.format(currency, &state, context).await?,
            Some(Format::Using(callback)) => {
                return Ok(match callback(context.clone(), state).await? {
                    FormattedState::Html(html) if html.as_str().trim().is_empty() => None,
                    FormattedState::Html(html) => Some(json!(html).into()),
                    FormattedState::Scalar(value) => {
                        let text = format::text(&value)?;
                        (!text.trim().is_empty()).then(|| Value::String(text).into())
                    }
                });
            }
        };

        Ok(Some(match number {
            Some(number) => DisplayedValue {
                text: Value::String(number.text),
                number_locale: number.number_locale,
                currency: number.currency,
            },
            None => Value::String(format::text(&state)?).into(),
        }))
    }
}

/// The trend's translated summary, comparing its last value with its first.
fn describe_trend(values: &[Option<Number>]) -> Option<String> {
    let mut points = values.iter().flatten().filter_map(Number::as_f64);
    let first = points.next()?;
    let last = points.next_back()?;
    let change = match last.partial_cmp(&first) {
        Some(Ordering::Greater) => "up",
        Some(Ordering::Less) => "down",
        _ => "flat",
    };

    Some(crate::localization::get(&format!(
        "filament-widgets::stats-overview.stat.trend.{change}"
    )))
}

async fn content(setting: &Content, context: &Context) -> laravel::Result<Value> {
    Ok(match setting {
        Content::Plain(text) => Value::String(text.resolve(context).await?),
        Content::Html(html) => json!(html.resolve(context).await?),
    })
}

/// The text or HTML, or `None` when it's blank.
async fn filled(setting: &Content, context: &Context) -> laravel::Result<Option<Value>> {
    Ok(match setting {
        Content::Plain(text) => {
            let text = text.resolve(context).await?;
            (!text.trim().is_empty()).then_some(Value::String(text))
        }
        Content::Html(html) => {
            let html = html.resolve(context).await?;
            (!html.as_str().trim().is_empty()).then(|| json!(html))
        }
    })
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

/// The text, or `None` when it's unset or blank.
async fn optional_text(
    setting: Option<&Prop<String>>,
    context: &Context,
) -> laravel::Result<Option<String>> {
    Ok(optional(setting, context)
        .await?
        .filter(|text| !text.trim().is_empty()))
}

/// A non-blank value as the browser receives it.
struct DisplayedValue {
    text: Value,
    number_locale: Option<String>,
    currency: Option<String>,
}

impl From<Value> for DisplayedValue {
    fn from(text: Value) -> Self {
        Self {
            text,
            number_locale: None,
            currency: None,
        }
    }
}

/// A stat's value: fixed, or a callback that reads it from the [`Context`] on each read.
/// `Kind` is inferred.
#[derive(Debug)]
pub struct StatValue<Kind>(Prop<FormattedState>, PhantomData<fn() -> Kind>);

impl<T: Into<FormattedState>> From<T> for StatValue<()> {
    fn from(value: T) -> Self {
        Self(Prop::fixed(value.into()), PhantomData)
    }
}

impl<F, Fut, T> From<F> for StatValue<(Fut, T)>
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    T: Into<FormattedState> + 'static,
{
    fn from(callback: F) -> Self {
        Self(
            Prop::from(move |context| {
                let future = callback(context);
                async move { future.await.map(Into::into) }
            }),
            PhantomData,
        )
    }
}

/// A stat's trend chart: numbers or `Option`s in order, `(label, value)` pairs, or a callback
/// that returns either from the [`Context`] on each read. `Kind` is inferred.
#[derive(Debug)]
pub struct StatChart<Kind>(Prop<Trend>, PhantomData<fn() -> Kind>);

impl<T: Into<Trend>> From<T> for StatChart<()> {
    fn from(chart: T) -> Self {
        Self(Prop::fixed(chart.into()), PhantomData)
    }
}

impl<F, Fut, T> From<F> for StatChart<(Fut, T)>
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    T: Into<Trend> + 'static,
{
    fn from(callback: F) -> Self {
        Self(
            Prop::from(move |context| {
                let future = callback(context);
                async move { future.await.map(Into::into) }
            }),
            PhantomData,
        )
    }
}

/// The values of a trend chart, with their labels when they have them.
#[derive(Clone, Debug, Serialize)]
struct Trend {
    values: Vec<Option<Number>>,
    labels: Option<Vec<String>>,
}

impl<P: Into<Point>> From<Vec<P>> for Trend {
    fn from(values: Vec<P>) -> Self {
        Self {
            values: values.into_iter().map(|value| value.into().0).collect(),
            labels: None,
        }
    }
}

impl<P: Into<Point>, const N: usize> From<[P; N]> for Trend {
    fn from(values: [P; N]) -> Self {
        Vec::from(values).into()
    }
}

impl<L: Into<String>, P: Into<Point>> From<Vec<(L, P)>> for Trend {
    fn from(points: Vec<(L, P)>) -> Self {
        let (labels, values) = points
            .into_iter()
            .map(|(label, value)| (label.into(), value.into().0))
            .unzip();
        Self {
            values,
            labels: Some(labels),
        }
    }
}

impl<L: Into<String>, P: Into<Point>, const N: usize> From<[(L, P); N]> for Trend {
    fn from(points: [(L, P); N]) -> Self {
        Vec::from(points).into()
    }
}

/// One value of a trend chart: a number, or `None` for a missing value.
#[derive(Clone, Debug)]
struct Point(Option<Number>);

macro_rules! points {
    ($($type:ty),*) => {
        $(
            impl From<$type> for Point {
                fn from(value: $type) -> Self {
                    Self(Some(Number::from(value)))
                }
            }

            impl From<Option<$type>> for Point {
                fn from(value: Option<$type>) -> Self {
                    Self(value.map(Number::from))
                }
            }
        )*
    };
}

points!(i8, i16, i32, i64, isize, u8, u16, u32, u64, usize);

impl From<f64> for Point {
    fn from(value: f64) -> Self {
        Self(Number::from_f64(value))
    }
}

impl From<Option<f64>> for Point {
    fn from(value: Option<f64>) -> Self {
        Self(value.and_then(Number::from_f64))
    }
}

impl From<f32> for Point {
    fn from(value: f32) -> Self {
        f64::from(value).into()
    }
}

impl From<Option<f32>> for Point {
    fn from(value: Option<f32>) -> Self {
        value.map(f64::from).into()
    }
}
