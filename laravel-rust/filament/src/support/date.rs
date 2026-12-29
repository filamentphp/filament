use fixed_decimal::{Decimal, Sign};
use icu_casemap::CaseMapper;
use icu_datetime::provider::Baked;
use icu_datetime::provider::names::{
    DatetimeNamesMonthGregorianV1, DayPeriodNamesV1, MonthNames, WeekdayNamesV1,
};
use icu_datetime::provider::semantic_skeletons::marker_attrs::{
    ABBR, ABBR_STANDALONE, WIDE, WIDE_STANDALONE,
};
use icu_experimental::provider::Baked as RelativeData;
use icu_experimental::relativetime::provider as relative;
use icu_experimental::relativetime::{RelativeTimeFormatter, RelativeTimeFormatterOptions};
use icu_locale_core::Locale;
use icu_provider::{
    DataIdentifierBorrowed, DataMarker, DataMarkerAttributes, DataPayload, DataProvider,
    DataRequest,
};
use jiff::civil::DateTime;
use jiff::fmt::strtime;
use jiff::tz::TimeZone;
use jiff::{Timestamp, Unit, ZonedDateTime};
use serde_json::Value;

/// Reads RFC 3339, a civil date-time in UTC, or Unix seconds.
pub(crate) fn moment(value: &Value) -> Option<Timestamp> {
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

pub(crate) fn date(
    moment: Timestamp,
    time_zone: &str,
    pattern: Option<&str>,
    locale: &str,
) -> laravel::Result<String> {
    let time_zone = TimeZone::get(time_zone)
        .map_err(|error| laravel::Error::msg(format!("unknown timezone `{time_zone}`: {error}")))?;
    let date = moment.to_zoned_datetime(time_zone.clone());

    match pattern {
        Some(pattern) => format(&date, pattern, locale),
        None => since(
            &date,
            &Timestamp::now().to_zoned_datetime(time_zone),
            locale,
        ),
    }
}

/// Keeps Jiff's pattern syntax and numeric formatting, translating only textual directives.
pub(crate) fn format(date: &ZonedDateTime, pattern: &str, locale: &str) -> laravel::Result<String> {
    // Validate the complete pattern before interpreting any directives ourselves.
    let native = strtime::format(pattern, date).map_err(|error| {
        laravel::Error::msg(format!("invalid date format `{pattern}`: {error}"))
    })?;
    let Some(language) = translation_locale(locale) else {
        return Ok(native);
    };

    let mut output = String::with_capacity(native.len());
    let mut remaining = pattern;
    let mut previous_is_day = false;
    while let Some(start) = remaining.find('%') {
        let literal = &remaining[..start];
        let separator = literal.strip_prefix('.').unwrap_or(literal);
        let follows_day = previous_is_day && !separator.is_empty() && separator.trim().is_empty();
        output.push_str(literal);
        remaining = &remaining[start..];
        let bytes = remaining.as_bytes();
        let mut end = 1;
        let flag = bytes[end];
        if b"_-0^#".contains(&flag) {
            end += 1;
        }
        while bytes[end].is_ascii_digit() || bytes[end] == b':' || bytes[end] == b'.' {
            end += 1;
        }
        let directive = bytes[end];
        end += 1;
        let token = &remaining[..end];
        remaining = &remaining[end..];
        previous_is_day = matches!(directive, b'd' | b'e' | b'F' | b'x');

        // Jiff's composite formats have fixed layouts, not locale-selected layouts.
        let composite = match directive {
            b'c' if flag == b'^' => Some("%Y M%m %-d, %^a %H:%M:%S"),
            b'c' => Some("%Y M%m %-d, %a %H:%M:%S"),
            b'r' if flag == b'^' => Some("%-I:%M:%S %^p"),
            b'r' => Some("%-I:%M:%S %p"),
            _ => None,
        };
        if let Some(composite) = composite {
            output.push_str(&format(date, composite, locale)?);
        } else if let Some(name) = name(date, directive, &language, follows_day) {
            // Width and numeric padding flags do not affect Jiff's textual directives.
            if flag == b'^' {
                output.push_str(&CaseMapper::new().uppercase_to_string(&name, &language.id));
            } else if directive == b'P' || (flag == b'#' && directive == b'p') {
                output.push_str(&CaseMapper::new().lowercase_to_string(&name, &language.id));
            } else {
                output.push_str(&name);
            }
        } else {
            output.push_str(&strtime::format(token, date).map_err(|error| {
                laravel::Error::msg(format!("invalid date format `{pattern}`: {error}"))
            })?);
        }
    }
    output.push_str(remaining);
    Ok(output)
}

fn translation_locale(tag: &str) -> Option<Locale> {
    let locale = tag.replace('_', "-").parse::<Locale>().ok()?;
    (!locale.id.language.is_unknown() && locale.id.language.as_str() != "en").then_some(locale)
}

// Let ICU resolve regional variants, but keep the existing English fallback instead of
// displaying root data such as `M02` for February or `-2 d` for two days ago.
fn localized<M: DataMarker>(
    provider: &impl DataProvider<M>,
    locale: &Locale,
    attributes: &DataMarkerAttributes,
) -> Option<DataPayload<M>> {
    let response = provider
        // tenantquery:allow load: Read ICU locale data, not a model relationship.
        .load(DataRequest {
            id: DataIdentifierBorrowed::for_marker_attributes_and_locale(
                attributes,
                &locale.into(),
            ),
            ..DataRequest::default()
        })
        .ok()?;
    if response
        .metadata
        .locale
        .is_some_and(|resolved| resolved.is_unknown())
    {
        return None;
    }
    Some(response.payload)
}

fn name(date: &ZonedDateTime, directive: u8, locale: &Locale, has_day: bool) -> Option<String> {
    // Like Carbon, distinguish a month on its own from a month following a day.
    let width = match directive {
        b'B' if !has_day => WIDE_STANDALONE,
        b'b' | b'h' if !has_day => ABBR_STANDALONE,
        b'A' | b'B' => WIDE,
        _ => ABBR,
    };
    match directive {
        b'A' | b'a' => {
            let weekdays = localized::<WeekdayNamesV1>(&Baked, locale, width)?;
            let day = usize::from(date.weekday().to_sunday_zero_offset().unsigned_abs());
            weekdays.get().names.get(day).map(str::to_owned)
        }
        b'B' | b'b' | b'h' => {
            let months = localized::<DatetimeNamesMonthGregorianV1>(&Baked, locale, width)
                .or_else(|| {
                    localized::<DatetimeNamesMonthGregorianV1>(
                        &Baked,
                        locale,
                        if directive == b'B' { WIDE } else { ABBR },
                    )
                })?;
            let MonthNames::Linear(names) = months.get() else {
                return None;
            };
            names
                .get(usize::from(date.month().unsigned_abs()) - 1)
                .map(str::to_owned)
        }
        b'p' | b'P' => {
            let periods = localized::<DayPeriodNamesV1>(&Baked, locale, width)?;
            periods
                .get()
                .names
                .get(usize::from(date.hour() >= 12))
                .map(str::to_owned)
        }
        _ => None,
    }
}

fn since(date: &ZonedDateTime, now: &ZonedDateTime, locale: &str) -> laravel::Result<String> {
    let (from, to, past) = if date <= now {
        (date, now, true)
    } else {
        (now, date, false)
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

    if let Some(locale) = translation_locale(locale) {
        macro_rules! formatter {
            ($marker:ident, $constructor:ident) => {
                localized::<relative::$marker>(
                    &RelativeData,
                    &locale,
                    DataMarkerAttributes::empty(),
                )
                .and_then(|_| {
                    RelativeTimeFormatter::$constructor(
                        (&locale).into(),
                        RelativeTimeFormatterOptions::default(),
                    )
                    .ok()
                })
            };
        }

        let formatter = match unit {
            "year" => formatter!(DatetimeRelativeYearLongV1, try_new_long_year),
            "month" => formatter!(DatetimeRelativeMonthLongV1, try_new_long_month),
            "week" => formatter!(DatetimeRelativeWeekLongV1, try_new_long_week),
            "day" => formatter!(DatetimeRelativeDayLongV1, try_new_long_day),
            "hour" => formatter!(DatetimeRelativeHourLongV1, try_new_long_hour),
            "minute" => formatter!(DatetimeRelativeMinuteLongV1, try_new_long_minute),
            _ => formatter!(DatetimeRelativeSecondLongV1, try_new_long_second),
        };
        if let Some(formatter) = formatter {
            let value =
                Decimal::from(count).with_sign(if past { Sign::Negative } else { Sign::None });
            return Ok(formatter.format(value).to_string());
        }
    }

    let plural = if count == 1 { "" } else { "s" };
    let direction = if past { "ago" } else { "from now" };
    Ok(format!("{count} {unit}{plural} {direction}"))
}
