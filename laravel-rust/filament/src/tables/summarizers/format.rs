use std::str::FromStr;

use bigdecimal::BigDecimal;
use fixed_decimal::Decimal as FixedDecimal;
use icu_decimal::DecimalFormatter;
use icu_decimal::options::DecimalFormatterOptions;
use icu_experimental::dimension::currency::CurrencyType;
use icu_experimental::dimension::currency::formatter::CurrencyFormatter;
use icu_experimental::dimension::currency::options::CurrencyFormatterOptions;
use icu_locale_core::Locale;
use serde_json::{Map, Value};

use crate::HtmlString;
use crate::resources::Rule;
use crate::support::format as text;

type FormatUsing<A> = Box<dyn Fn(&A, &Value) -> Value + Send + Sync>;

pub(crate) enum Format<A> {
    Using(FormatUsing<A>),
    Numeric,
    Money(Rule<A, String>),
}

/// The text entry formatting a summary's value shares.
pub(crate) struct Formatting<A> {
    pub(crate) format: Option<Format<A>>,
    pub(crate) numeric_locale: Option<Rule<A, String>>,
    pub(crate) numeric_decimal_places: Option<Rule<A, usize>>,
    pub(crate) numeric_max_decimal_places: Option<Rule<A, usize>>,
    pub(crate) numeric_decimal_separator: Option<Rule<A, String>>,
    pub(crate) numeric_thousands_separator: Option<Rule<A, String>>,
    pub(crate) money_locale: Option<Rule<A, String>>,
    pub(crate) money_divide_by: Option<Rule<A, u32>>,
    pub(crate) money_decimal_places: Option<Rule<A, usize>>,
    pub(crate) limit: Option<Rule<A, usize>>,
    pub(crate) limit_end: Option<Rule<A, String>>,
    pub(crate) prefix: Option<Rule<A, String>>,
    pub(crate) suffix: Option<Rule<A, String>>,
    pub(crate) placeholder: Option<Rule<A, String>>,
    pub(crate) html: Option<Rule<A, bool>>,
    pub(crate) markdown: Option<Rule<A, bool>>,
}

impl<A> Default for Formatting<A> {
    fn default() -> Self {
        Self {
            format: None,
            numeric_locale: None,
            numeric_decimal_places: None,
            numeric_max_decimal_places: None,
            numeric_decimal_separator: None,
            numeric_thousands_separator: None,
            money_locale: None,
            money_divide_by: None,
            money_decimal_places: None,
            limit: None,
            limit_end: None,
            prefix: None,
            suffix: None,
            placeholder: None,
            html: None,
            markdown: None,
        }
    }
}

impl<A> Formatting<A> {
    pub(crate) fn numeric(&mut self) {
        self.format = Some(Format::Numeric);
    }

    pub(crate) fn money(&mut self, currency: Rule<A, String>) {
        self.format = Some(Format::Money(currency));
    }

    pub(crate) fn format_state_using<T: Into<Value>>(
        &mut self,
        format: impl Fn(&A, &Value) -> T + Send + Sync + 'static,
    ) {
        self.format = Some(Format::Using(Box::new(move |access, state| {
            format(access, state).into()
        })));
    }

    /// The formatted `state`, `html` and `markdown` props of a summary value. The browser
    /// sanitizes and renders HTML and Markdown, as it does for text entries.
    pub(crate) fn format(&self, access: &A, state: &Value) -> laravel::Result<Map<String, Value>> {
        let flag =
            |rule: &Option<Rule<A, bool>>| rule.as_ref().is_some_and(|rule| (rule.0)(access));
        let fixed = |rule: &Option<Rule<A, String>>| rule.as_ref().map(|rule| (rule.0)(access));
        let markdown = flag(&self.markdown);
        let html = markdown || flag(&self.html);
        let mut props = Map::new();

        // An empty summary, such as the average of no records, is empty under HTML too.
        let mut formatted = text::text(&self.apply(access, state)?)?;
        if !html
            && let Some(limit) = &self.limit
            && let shortened @ Some(_) = text::limit(
                &formatted,
                (limit.0)(access),
                &fixed(&self.limit_end).unwrap_or_else(|| "...".to_owned()),
            )
        {
            formatted = shortened.expect("shortened text");
        }
        let content = if html {
            HtmlString::new(formatted.clone()).plain().to_owned()
        } else {
            formatted.clone()
        };
        if content.trim().is_empty() {
            let placeholder = fixed(&self.placeholder).filter(|text| !text.is_empty());
            props.insert("state".to_owned(), placeholder.into());
            return Ok(props);
        }

        let prefix = fixed(&self.prefix).unwrap_or_default();
        let suffix = fixed(&self.suffix).unwrap_or_default();
        if !html {
            props.insert(
                "state".to_owned(),
                format!("{prefix}{formatted}{suffix}").into(),
            );
            return Ok(props);
        }
        let state = if markdown {
            format!("{prefix}{formatted}{suffix}")
        } else {
            format!("{}{formatted}{}", escape(&prefix), escape(&suffix))
        };
        props.insert("state".to_owned(), state.into());
        props.insert("html".to_owned(), true.into());
        if markdown {
            props.insert("markdown".to_owned(), true.into());
        }
        Ok(props)
    }

    /// The formatted value as plain text, such as one end of a range.
    pub(crate) fn plain(&self, access: &A, state: &Value) -> laravel::Result<Option<String>> {
        let props = self.format(access, state)?;
        let Some(Value::String(text)) = props.get("state") else {
            return Ok(None);
        };
        Ok(Some(if props.contains_key("html") {
            HtmlString::new(text.clone()).plain().to_owned()
        } else {
            text.clone()
        }))
    }

    fn apply(&self, access: &A, state: &Value) -> laravel::Result<Value> {
        let fixed = |rule: &Option<Rule<A, String>>| rule.as_ref().map(|rule| (rule.0)(access));
        let count = |rule: &Option<Rule<A, usize>>| rule.as_ref().map(|rule| (rule.0)(access));
        match &self.format {
            None => Ok(state.clone()),
            Some(Format::Using(format)) => Ok(format(access, state)),
            Some(Format::Numeric) => {
                let Some(number) = text::decimal(state) else {
                    return Ok(state.clone());
                };
                let (minimum, maximum) = text::numeric_places(
                    count(&self.numeric_max_decimal_places),
                    count(&self.numeric_decimal_places),
                );
                let decimal_separator = fixed(&self.numeric_decimal_separator);
                let thousands_separator = fixed(&self.numeric_thousands_separator);
                if decimal_separator.is_none() && thousands_separator.is_none() {
                    let name = locale_name(fixed(&self.numeric_locale));
                    let locale = locale(&name).filter(|_| !is_english(&name));
                    let Some(locale) = locale else {
                        return Ok(text::digits(&number, minimum, maximum, true).into());
                    };
                    let digits = text::digits(&number, minimum, maximum, false);
                    return Ok(localized(&locale, &digits)?.into());
                }
                let digits = text::digits(&number, minimum, maximum, true);
                Ok(text::separate(
                    &digits,
                    decimal_separator.as_deref(),
                    thousands_separator.as_deref(),
                )
                .into())
            }
            Some(Format::Money(currency)) => {
                let Some(mut amount) = text::decimal(state) else {
                    return Ok(state.clone());
                };
                let currency = text::currency_code(&(currency.0)(access));
                let divide_by = self
                    .money_divide_by
                    .as_ref()
                    .map_or(0, |rule| (rule.0)(access));
                text::divide(&mut amount, divide_by);
                let places = count(&self.money_decimal_places)
                    .unwrap_or_else(|| text::currency_places(&currency));
                let name = locale_name(fixed(&self.money_locale));
                if is_english(&name) {
                    let digits = text::digits(&amount, places, places, true);
                    return Ok(text::money(&digits, &currency).into());
                }
                let Some(locale) = locale(&name) else {
                    let digits = text::digits(&amount, places, places, true);
                    return Ok(text::money(&digits, &currency).into());
                };
                let digits = text::digits(&amount, places, places, false);
                Ok(localized_money(&locale, &digits, &currency)?.into())
            }
        }
    }
}

/// A number in the application's locale, keeping every decimal place it has.
pub(crate) fn localized_number(number: &BigDecimal) -> laravel::Result<String> {
    let places = usize::try_from(number.fractional_digit_count()).unwrap_or(0);
    let name = locale_name(None);
    match locale(&name).filter(|_| !is_english(&name)) {
        None => Ok(text::digits(number, 0, places, true)),
        Some(locale) => localized(&locale, &text::digits(number, 0, places, false)),
    }
}

/// The locale setting, or the application's locale.
fn locale_name(setting: Option<String>) -> String {
    setting
        .filter(|locale| !locale.is_empty())
        .unwrap_or_else(laravel::lang::locale)
}

fn locale(name: &str) -> Option<Locale> {
    Locale::try_from_str(&name.replace('_', "-")).ok()
}

/// Whether Laravel's English number format applies, which the text helpers write.
fn is_english(locale: &str) -> bool {
    matches!(locale, "en" | "en_US" | "en-US")
}

fn localized(locale: &Locale, digits: &str) -> laravel::Result<String> {
    let number = FixedDecimal::from_str(digits)
        .map_err(|error| laravel::Error::msg(format!("invalid summary number: {error}")))?;
    let formatter = DecimalFormatter::try_new(locale.into(), DecimalFormatterOptions::default())
        .map_err(|error| laravel::Error::msg(format!("unsupported number locale: {error}")))?;
    Ok(formatter.format(&number).to_string())
}

fn localized_money(locale: &Locale, digits: &str, currency: &str) -> laravel::Result<String> {
    let number = FixedDecimal::from_str(digits)
        .map_err(|error| laravel::Error::msg(format!("invalid summary amount: {error}")))?;
    let code = CurrencyType::try_from_str(&currency.to_ascii_lowercase())
        .map_err(|error| laravel::Error::msg(format!("invalid currency `{currency}`: {error}")))?;
    let formatter =
        CurrencyFormatter::try_new_symbol(locale.into(), code, CurrencyFormatterOptions::default())
            .map_err(|error| laravel::Error::msg(format!("unsupported money locale: {error}")))?;
    Ok(formatter.format_fixed_decimal(&number).to_string())
}

fn escape(text: &str) -> String {
    let mut escaped = String::with_capacity(text.len());
    for character in text.chars() {
        match character {
            '&' => escaped.push_str("&amp;"),
            '<' => escaped.push_str("&lt;"),
            '>' => escaped.push_str("&gt;"),
            '"' => escaped.push_str("&quot;"),
            '\'' => escaped.push_str("&#039;"),
            character => escaped.push(character),
        }
    }
    escaped
}
