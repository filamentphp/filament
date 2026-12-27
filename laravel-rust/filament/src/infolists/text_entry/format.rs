//! Formatting that produces the same English text as Laravel's `Number`, `Str` and Carbon helpers.

use std::str::FromStr;

use bigdecimal::{BigDecimal, RoundingMode};
use jiff::civil::DateTime;
use jiff::fmt::strtime;
use jiff::tz::TimeZone;
use jiff::{Timestamp, Unit, ZonedDateTime};
use serde_json::Value;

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

/// Retains the original digits of a JSON number or numeric string for arithmetic and rounding.
pub(super) fn decimal(value: &Value) -> Option<BigDecimal> {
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
pub(super) fn digits(decimal: &BigDecimal, min: usize, max: usize, grouped: bool) -> String {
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

pub(super) fn currency_places(currency: &str) -> usize {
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
pub(super) fn money(text: &str, currency: &str) -> String {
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

/// The moment in a `YYYY-MM-DD HH:MM:SS` string read as UTC, an RFC 3339 string, or a Unix
/// timestamp in seconds.
pub(super) fn moment(value: &Value) -> Option<Timestamp> {
    match value {
        Value::String(text) => text.parse::<Timestamp>().ok().or_else(|| {
            text.parse::<DateTime>()
                .ok()
                .and_then(|date_time| date_time.to_zoned_datetime(TimeZone::UTC).ok())
                .map(|date_time| date_time.timestamp())
        }),
        Value::Number(number) => number
            .as_i64()
            .and_then(|seconds| Timestamp::from_second(seconds).ok()),
        _ => None,
    }
}

/// Writes `moment` in `time_zone` with a strftime `pattern`, or relative to now without one.
pub(super) fn date(
    moment: Timestamp,
    time_zone: &str,
    pattern: Option<&str>,
) -> laravel::Result<String> {
    let time_zone = TimeZone::get(time_zone)
        .map_err(|error| laravel::Error::msg(format!("unknown timezone `{time_zone}`: {error}")))?;
    let date = moment.to_zoned_datetime(time_zone.clone());

    match pattern {
        Some(pattern) => strtime::format(pattern, &date).map_err(|error| {
            laravel::Error::msg(format!("invalid date format `{pattern}`: {error}"))
        }),
        None => since(&date, &Timestamp::now().to_zoned_datetime(time_zone)),
    }
}

/// Describes the time between `date` and `now` in its largest whole unit, such as "2 days ago"
/// or "1 week from now".
fn since(date: &ZonedDateTime, now: &ZonedDateTime) -> laravel::Result<String> {
    let (from, to, direction) = if date <= now {
        (date, now, "ago")
    } else {
        (now, date, "from now")
    };
    let span = from
        .until((Unit::Year, to))
        .map_err(|error| laravel::Error::msg(format!("cannot compare dates: {error}")))?;
    let days = i64::from(span.get_days());
    let (count, unit) = [
        (i64::from(span.get_years()), "year"),
        (i64::from(span.get_months()), "month"),
        (days / 7, "week"),
        (days, "day"),
        (i64::from(span.get_hours()), "hour"),
        (span.get_minutes(), "minute"),
    ]
    .into_iter()
    .find(|(count, _)| *count > 0)
    .unwrap_or((span.get_seconds(), "second"));
    let plural = if count == 1 { "" } else { "s" };

    Ok(format!("{count} {unit}{plural} {direction}"))
}

/// Shortens text longer than `limit` characters, trimming trailing whitespace before `end`.
pub(super) fn limit(text: &str, limit: usize, end: &str) -> Option<String> {
    let (index, _) = text.char_indices().nth(limit)?;
    Some(format!("{}{end}", php_rtrim(&text[..index])))
}

/// Keeps the first `words` words of text with more, trimming trailing whitespace before `end`.
pub(super) fn words(text: &str, words: usize, end: &str) -> String {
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
pub(super) fn text(value: &Value) -> laravel::Result<String> {
    Ok(match value {
        Value::Null => String::new(),
        Value::Bool(value) => value.to_string(),
        Value::String(text) => text.clone(),
        Value::Number(number) if number.is_f64() => float(number.as_f64().unwrap_or_default()),
        Value::Number(number) => number.to_string(),
        Value::Array(_) | Value::Object(_) => {
            return Err(laravel::Error::msg(
                "a formatted entry value must be a string, number, boolean or null",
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
