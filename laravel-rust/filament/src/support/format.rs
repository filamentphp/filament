//! Formatting that produces the same English text as Laravel's `Number` and `Str` helpers.

use std::str::FromStr;

use bigdecimal::{BigDecimal, RoundingMode};
use serde_json::Value;

use crate::Context;
use crate::props::{Prop, non_empty};

/// Currencies whose English symbol replaces the code, as ICU writes them.
const SYMBOLS: [(&str, &str); 21] = [
    ("AUD", "A$"),
    ("BRL", "R$"),
    ("CAD", "CA$"),
    ("CNY", "CN¥"),
    ("EUR", "€"),
    ("GBP", "£"),
    ("HKD", "HK$"),
    ("ILS", "₪"),
    ("INR", "₹"),
    ("JPY", "¥"),
    ("KRW", "₩"),
    ("MXN", "MX$"),
    ("NZD", "NZ$"),
    ("PHP", "₱"),
    ("TWD", "NT$"),
    ("USD", "$"),
    ("VND", "₫"),
    ("XAF", "FCFA"),
    ("XCD", "EC$"),
    ("XOF", "F\u{202f}CFA"),
    ("XPF", "CFPF"),
];

const NO_DECIMAL_CURRENCIES: [&str; 30] = [
    "AFN", "ALL", "BIF", "CLP", "DJF", "GNF", "IQD", "IRR", "ISK", "JPY", "KMF", "KPW", "KRW",
    "LAK", "LBP", "MGA", "MMK", "PYG", "RSD", "RWF", "SLL", "SOS", "SYP", "UGX", "UYI", "VND",
    "VUV", "XAF", "XOF", "XPF",
];

const THREE_DECIMAL_CURRENCIES: [&str; 6] = ["BHD", "JOD", "KWD", "LYD", "OMR", "TND"];

const FOUR_DECIMAL_CURRENCIES: [&str; 2] = ["CLF", "UYW"];

/// The settings `numeric()` reads.
#[derive(Clone, Debug, Default)]
pub(crate) struct NumericSettings {
    pub(crate) locale: Option<Prop<String>>,
    pub(crate) decimal_places: Option<Prop<usize>>,
    pub(crate) decimal_separator: Option<Prop<String>>,
    pub(crate) thousands_separator: Option<Prop<String>>,
    pub(crate) max_decimal_places: Option<Prop<usize>>,
}

impl NumericSettings {
    /// Whether any setting is an expression, which only the browser could follow.
    pub(crate) fn has_expression(&self) -> bool {
        [&self.decimal_places, &self.max_decimal_places]
            .into_iter()
            .flatten()
            .any(Prop::is_expression)
            || [
                &self.locale,
                &self.decimal_separator,
                &self.thousands_separator,
            ]
            .into_iter()
            .flatten()
            .any(Prop::is_expression)
    }

    /// Formats a number or numeric string in English with at most 3 decimal places by default,
    /// rounding half to even, or returns `None` for other values.
    pub(crate) async fn format(
        &self,
        value: &Value,
        context: &Context,
    ) -> laravel::Result<Option<FormattedNumber>> {
        let Some(number) = decimal(value) else {
            return Ok(None);
        };
        let (minimum, maximum) = numeric_places(
            optional(self.max_decimal_places.as_ref(), context).await?,
            optional(self.decimal_places.as_ref(), context).await?,
        );
        let decimal_separator = optional(self.decimal_separator.as_ref(), context).await?;
        let thousands_separator = optional(self.thousands_separator.as_ref(), context).await?;
        if decimal_separator.is_none() && thousands_separator.is_none() {
            let locale = optional_text(self.locale.as_ref(), context).await?;
            return Ok(Some(FormattedNumber {
                text: digits(&number, minimum, maximum, locale.is_none()),
                number_locale: locale,
                currency: None,
            }));
        }

        let text = digits(&number, minimum, maximum, true);
        Ok(Some(
            separate(
                &text,
                decimal_separator.as_deref(),
                thousands_separator.as_deref(),
            )
            .into(),
        ))
    }
}

/// The least and most decimal places `numeric()` shows: at most `maximum`, exactly `places`,
/// or up to 3 by default.
pub(crate) fn numeric_places(maximum: Option<usize>, places: Option<usize>) -> (usize, usize) {
    match (maximum, places) {
        (Some(maximum), _) => (0, maximum),
        (None, Some(places)) => (places, places),
        (None, None) => (0, 3),
    }
}

/// Replaces the separators of English digits, keeping English ones that aren't replaced.
pub(crate) fn separate(text: &str, decimal: Option<&str>, thousands: Option<&str>) -> String {
    let mut separated = String::with_capacity(text.len());
    for character in text.chars() {
        match character {
            ',' => separated.push_str(thousands.unwrap_or(",")),
            '.' => separated.push_str(decimal.unwrap_or(".")),
            character => separated.push(character),
        }
    }
    separated
}

/// An uppercase ISO 4217 code, `USD` when empty.
pub(crate) fn currency_code(currency: &str) -> String {
    if currency.is_empty() {
        "USD".to_owned()
    } else {
        currency.to_uppercase()
    }
}

/// Divides an amount by `divide_by`, such as `100` for cents, unless it's zero.
pub(crate) fn divide(amount: &mut BigDecimal, divide_by: u32) {
    if divide_by != 0 {
        *amount /= divide_by;
    }
}

/// The settings `money()` reads besides its currency.
#[derive(Clone, Debug)]
pub(crate) struct MoneySettings {
    pub(crate) locale: Option<Prop<String>>,
    pub(crate) divide_by: Prop<u32>,
    pub(crate) decimal_places: Option<Prop<usize>>,
}

impl MoneySettings {
    /// Whether any setting is an expression, which only the browser could follow.
    pub(crate) fn has_expression(&self) -> bool {
        self.divide_by.is_expression()
            || self.locale.as_ref().is_some_and(Prop::is_expression)
            || self
                .decimal_places
                .as_ref()
                .is_some_and(Prop::is_expression)
    }

    /// Formats a number or numeric string as an amount of the ISO 4217 `currency` in English,
    /// with the currency's decimal places by default, or returns `None` for other values.
    pub(crate) async fn format(
        &self,
        currency: &Prop<String>,
        value: &Value,
        context: &Context,
    ) -> laravel::Result<Option<FormattedNumber>> {
        let Some(mut amount) = decimal(value) else {
            return Ok(None);
        };
        let currency = currency_code(&currency.resolve(context).await?);
        divide(&mut amount, self.divide_by.resolve(context).await?);
        let places = optional(self.decimal_places.as_ref(), context)
            .await?
            .unwrap_or_else(|| currency_places(&currency));
        let locale = optional_text(self.locale.as_ref(), context).await?;
        let text = digits(&amount, places, places, locale.is_none());
        if locale.is_some() {
            return Ok(Some(FormattedNumber {
                text,
                number_locale: locale,
                currency: Some(currency),
            }));
        }

        Ok(Some(money(&text, &currency).into()))
    }
}

impl Default for MoneySettings {
    fn default() -> Self {
        Self {
            locale: None,
            divide_by: 0.into(),
            decimal_places: None,
        }
    }
}

/// A number that `numeric()` or `money()` formatted. With a locale, the browser formats the
/// digits for it, so the text is ungrouped.
pub(crate) struct FormattedNumber {
    pub(crate) text: String,
    pub(crate) number_locale: Option<String>,
    pub(crate) currency: Option<String>,
}

impl From<String> for FormattedNumber {
    fn from(text: String) -> Self {
        Self {
            text,
            number_locale: None,
            currency: None,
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

async fn optional_text(
    setting: Option<&Prop<String>>,
    context: &Context,
) -> laravel::Result<Option<String>> {
    match setting {
        Some(setting) => Ok(non_empty(setting.resolve(context).await?)),
        None => Ok(None),
    }
}

/// Retains the original digits of a JSON number or numeric string for arithmetic and rounding.
pub(crate) fn decimal(value: &Value) -> Option<BigDecimal> {
    match value {
        Value::Number(number) => BigDecimal::from_str(&number.to_string()).ok(),
        Value::String(text) => {
            let text = text.trim_matches([' ', '\t', '\n', '\r', '\u{b}', '\u{c}']);
            if text.is_empty()
                || !text
                    .bytes()
                    .all(|byte| byte.is_ascii_digit() || b"+-.eE".contains(&byte))
            {
                return None;
            }
            // Check the range before expanding exponents, including values that underflow to zero.
            match text.parse::<f64>().ok()? {
                0.0 => Some(BigDecimal::default()),
                number if number.is_finite() => BigDecimal::from_str(text).ok(),
                _ => None,
            }
        }
        _ => None,
    }
}

/// Rounds half to even, keeping at least `min` and at most `max` decimal places.
pub(crate) fn digits(decimal: &BigDecimal, min: usize, max: usize, grouped: bool) -> String {
    let max = i64::try_from(max)
        .unwrap_or(i64::MAX)
        .min(decimal.fractional_digit_count().max(0));
    let rounded = decimal
        .with_scale_round(max, RoundingMode::HalfEven)
        .to_plain_string();
    let (negative, digits) = match rounded.strip_prefix('-') {
        Some(digits) => (true, digits),
        None => (false, rounded.as_str()),
    };
    let (integer, fraction) = digits.split_once('.').unwrap_or((digits, ""));
    let mut fraction = fraction.trim_end_matches('0').to_owned();
    while fraction.len() < min {
        fraction.push('0');
    }

    let mut text = String::with_capacity(digits.len() + digits.len() / 3 + 1);
    if negative
        && (integer.bytes().any(|byte| byte != b'0') || fraction.bytes().any(|byte| byte != b'0'))
    {
        text.push('-');
    }
    for (index, digit) in integer.chars().enumerate() {
        if grouped && index > 0 && (integer.len() - index).is_multiple_of(3) {
            text.push(',');
        }
        text.push(digit);
    }
    if !fraction.is_empty() {
        text.push('.');
        text.push_str(&fraction);
    }
    text
}

pub(crate) fn currency_places(currency: &str) -> usize {
    if NO_DECIMAL_CURRENCIES.contains(&currency) {
        0
    } else if THREE_DECIMAL_CURRENCIES.contains(&currency) {
        3
    } else if FOUR_DECIMAL_CURRENCIES.contains(&currency) {
        4
    } else {
        2
    }
}

/// Writes an amount of `currency`, an uppercase ISO 4217 code, with its English symbol or code.
pub(crate) fn money(text: &str, currency: &str) -> String {
    let (sign, digits) = match text.strip_prefix('-') {
        Some(digits) => ("-", digits),
        None => ("", text),
    };

    let symbol = SYMBOLS
        .iter()
        .find(|(code, _)| *code == currency)
        .map_or(currency, |(_, symbol)| symbol);
    // A symbol that ends in a letter, such as a code, is followed by a no-break space.
    let space = if symbol.ends_with(char::is_alphabetic) {
        "\u{a0}"
    } else {
        ""
    };

    format!("{sign}{symbol}{space}{digits}")
}

/// Shortens text longer than `limit` characters, trimming trailing whitespace before `end`.
pub(crate) fn limit(text: &str, limit: usize, end: &str) -> Option<String> {
    let (index, _) = text.char_indices().nth(limit)?;
    Some(format!("{}{end}", php_rtrim(&text[..index])))
}

/// Keeps the first `words` words of text with more, trimming trailing whitespace before `end`.
pub(crate) fn words(text: &str, words: usize, end: &str) -> String {
    let mut rest = text.trim_start();
    let mut kept = 0;
    while kept < words && !rest.is_empty() {
        let word = rest.find(char::is_whitespace).unwrap_or(rest.len());
        rest = rest[word..].trim_start();
        kept += 1;
    }
    if kept == 0 || rest.is_empty() {
        return text.to_owned();
    }
    format!("{}{end}", text[..text.len() - rest.len()].trim_end())
}

/// Writes a JSON scalar as PHP's string conversion does.
pub(crate) fn text(value: &Value) -> laravel::Result<String> {
    Ok(match value {
        Value::Null => String::new(),
        Value::Bool(value) => value.to_string(),
        Value::String(text) => text.clone(),
        Value::Number(number) if number.is_f64() => float(number.as_f64().unwrap_or_default()),
        Value::Number(number) => number.to_string(),
        Value::Array(_) | Value::Object(_) => {
            return Err(laravel::Error::msg(
                "a formatted value must be a string, number, boolean or null",
            ));
        }
    })
}

/// A float with 14 significant digits, in exponent form from 1.0E+14 or below 1.0E-4.
fn float(number: f64) -> String {
    if number == 0.0 {
        return if number.is_sign_negative() { "-0" } else { "0" }.to_owned();
    }
    let scientific = format!("{number:.13e}");
    let (mantissa, exponent) = scientific.split_once('e').expect("an exponent");
    let exponent: i32 = exponent.parse().expect("a numeric exponent");
    let (sign, mantissa) = match mantissa.strip_prefix('-') {
        Some(mantissa) => ("-", mantissa),
        None => ("", mantissa),
    };
    let digits = mantissa.replace('.', "");
    let digits = digits.trim_end_matches('0');

    if !(-4..14).contains(&exponent) {
        let fraction = if digits.len() > 1 { &digits[1..] } else { "0" };
        let exponent_sign = if exponent < 0 { '-' } else { '+' };
        return format!(
            "{sign}{}.{fraction}E{exponent_sign}{}",
            &digits[..1],
            exponent.abs()
        );
    }

    let point = usize::try_from(exponent + 1).unwrap_or(0);
    if exponent < 0 {
        let zeros = "0".repeat(exponent.unsigned_abs() as usize - 1);
        format!("{sign}0.{zeros}{digits}")
    } else if digits.len() <= point {
        format!("{sign}{digits}{}", "0".repeat(point - digits.len()))
    } else {
        format!("{sign}{}.{}", &digits[..point], &digits[point..])
    }
}

fn php_rtrim(text: &str) -> &str {
    text.trim_end_matches([' ', '\t', '\n', '\r', '\0', '\u{b}'])
}
