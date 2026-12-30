use std::fmt::Write as _;

use bigdecimal::{BigDecimal, Zero};
use jiff::civil::{Date, DateTime, Time, date};
use jiff::fmt::strtime;
use jiff::tz::{AmbiguousOffset, TimeZone};
use jiff::{Timestamp, ZonedDateTime};
use serde_json::{Value, json};

use crate::support::date::format;

#[derive(Clone, Copy, Debug)]
pub(super) enum Parts {
    Date,
    Time,
    DateTime,
}

impl Parts {
    pub(super) fn has_date(self) -> bool {
        !matches!(self, Self::Time)
    }

    pub(super) fn has_time(self) -> bool {
        !matches!(self, Self::Date)
    }

    pub(super) fn pattern(self, seconds: bool) -> &'static str {
        match (self, seconds) {
            (Self::Date, _) => "%F",
            (Self::DateTime, true) => "%FT%T",
            (Self::DateTime, false) => "%FT%R",
            (Self::Time, true) => "%T",
            (Self::Time, false) => "%R",
        }
    }
}

pub(super) struct DateLimit {
    pub(super) local: String,
    instant: Option<Timestamp>,
}

impl DateLimit {
    pub(super) fn is_repeated(&self, zone: &TimeZone) -> bool {
        self.instant.is_some_and(|instant| {
            matches!(
                zone.to_ambiguous_timestamp(zone.to_datetime(instant))
                    .offset(),
                AmbiguousOffset::Fold { .. }
            )
        })
    }

    pub(super) fn compare(&self, value: &ZonedDateTime, pattern: &str) -> std::cmp::Ordering {
        // The same local clock time can occur twice during a daylight saving transition.
        if let Some(instant) = self.instant {
            return instant
                .strftime(pattern)
                .to_string()
                .cmp(&value.timestamp().strftime(pattern).to_string());
        }
        self.local.cmp(&value.strftime(pattern).to_string())
    }
}

pub(super) struct DateTimeState {
    pub(super) parts: Parts,
    pub(super) seconds: bool,
    pub(super) range: bool,
    pub(super) storage: String,
    pub(super) zone: TimeZone,
}

impl DateTimeState {
    pub(super) fn limit(&self, text: &str) -> laravel::Result<Option<DateLimit>> {
        if text.trim().is_empty() {
            return Ok(None);
        }
        let invalid = || laravel::Error::msg(format!("invalid picker limit `{text}`"));
        if !self.parts.has_time() {
            let day = text
                .parse::<Date>()
                .or_else(|_| {
                    text.parse::<Timestamp>()
                        .map(|instant| TimeZone::UTC.to_datetime(instant).date())
                })
                .map_err(|_| invalid())?;
            return Ok(Some(DateLimit {
                local: day.to_string(),
                instant: None,
            }));
        }
        let instant = text
            .parse::<ZonedDateTime>()
            .ok()
            .map(|date| date.timestamp())
            .or_else(|| iso_timestamp(text, self.parts.has_date()));
        let wall = match instant {
            Some(instant) => self.zone.to_datetime(instant),
            None => civil_value(text, self.parts.has_date()).ok_or_else(invalid)?,
        };
        Ok(Some(DateLimit {
            local: wall.strftime(self.parts.pattern(self.seconds)).to_string(),
            instant: instant.filter(|_| self.parts.has_date()),
        }))
    }

    pub(super) fn browser(&self, value: &Value, filling: bool) -> Value {
        let convert = |value: &Value| {
            let text = match value {
                Value::String(text) => text.as_str(),
                Value::Number(number) if number.is_i64() => &number.to_string(),
                _ => return None,
            };
            if !filling {
                // Keep edits such as February 30 visible until validation, without shifting them.
                if matches!(self.parts, Parts::Date) && date_shape(text)
                    || matches!(self.parts, Parts::Time) && time_shape(text)
                {
                    return Some(value.clone());
                }
                // A live change of mode adds or drops one part in the display zone.
                if matches!(self.parts, Parts::DateTime) {
                    if date_shape(text) {
                        let midnight = if self.seconds { "00:00:00" } else { "00:00" };
                        return Some(Value::String(format!("{text}T{midnight}")));
                    }
                    if time_shape(text) {
                        let today = laravel::now().with_time_zone(self.zone.clone()).date();
                        return Some(Value::String(format!("{today}T{text}")));
                    }
                }
                if !self.range
                    && let Some((day, clock, _)) = split_date_time(text)
                {
                    return Some(Value::from(match self.parts {
                        Parts::DateTime => text,
                        Parts::Date => day,
                        Parts::Time => clock,
                    }));
                }
            }
            self.fill(text).map(Value::String)
        };

        if !self.range {
            return convert(value).unwrap_or_default();
        }
        if value.as_object().is_some_and(|range| range.len() == 2)
            && let Some(start) = convert(&value["start"])
            && let Some(end) = convert(&value["end"])
            && start.as_str() <= end.as_str()
        {
            return json!({"start": start, "end": end});
        }
        Value::Null
    }

    pub(super) fn fill(&self, text: &str) -> Option<String> {
        if text.trim().is_empty() {
            return None;
        }
        let stored = strtime::parse(&self.storage, text)
            .ok()
            .and_then(|mut parsed| {
                // Supply a date before resolving an offset or zone on a stored clock.
                if !self.parts.has_date() && parsed.year().is_none() {
                    let today = laravel::now().date();
                    parsed.set_year(Some(today.year())).ok()?;
                    parsed.set_month(Some(today.month())).ok()?;
                    parsed.set_day(Some(today.day())).ok()?;
                }
                if parsed.iana_time_zone().is_some() {
                    return Some(
                        parsed
                            .to_zoned_datetime()
                            .ok()?
                            .with_time_zone(TimeZone::UTC)
                            .datetime(),
                    );
                }
                if let Ok(instant) = parsed.to_timestamp() {
                    return Some(TimeZone::UTC.to_datetime(instant));
                }
                // A partial date such as a birthday gets its omitted parts from today's UTC date.
                if !self.parts.has_time() && parsed.to_date().is_err() {
                    let today = laravel::now().date();
                    parsed
                        .set_year(Some(parsed.year().unwrap_or(today.year())))
                        .ok()?;
                    if parsed.day_of_year().is_none() {
                        parsed
                            .set_month(Some(parsed.month().unwrap_or(today.month())))
                            .ok()?;
                        parsed
                            .set_day(Some(parsed.day().unwrap_or(today.day())))
                            .ok()?;
                    }
                }
                parsed.to_datetime().ok()
            })
            .or_else(|| iso_value(text, self.parts.has_date()))?;
        let date = TimeZone::UTC
            .to_zoned_datetime(stored)
            .ok()?
            .with_time_zone(self.zone.clone());
        if date.year() <= 0 {
            return None;
        }

        // A model can supply microseconds even when the field stores whole seconds.
        let fraction = self.parts.has_time()
            && date.millisecond() != 0
            && self
                .storage
                .split("%%")
                .flat_map(|part| part.split('%').skip(1))
                .any(|directive| {
                    directive
                        .trim_start_matches(|ch| matches!(ch, '.' | '-' | '_' | '0'..='9'))
                        .starts_with(['f', 'N'])
                });
        let mut value = date
            .strftime(
                self.parts
                    .pattern(self.seconds || date.second() != 0 || fraction),
            )
            .to_string();
        if fraction {
            write!(value, ".{:03}", date.millisecond()).ok()?;
        }
        // A new wall time means the first occurrence. Only the second needs an offset.
        if matches!(self.parts, Parts::DateTime)
            && let AmbiguousOffset::Fold { after, .. } =
                self.zone.to_ambiguous_timestamp(date.datetime()).offset()
            && date.offset() == after
        {
            value.push_str(&date.strftime("%:z").to_string());
        }
        Some(value)
    }

    fn wall<'a>(&self, text: &'a str) -> Option<(DateTime, Option<&'a str>)> {
        let (day, clock, offset) = match self.parts {
            Parts::Date => (calendar_day(text)?, Time::midnight(), None),
            Parts::Time => (laravel::now().date(), clock_time(text)?, None),
            Parts::DateTime => {
                let (day, time, offset) = split_date_time(text)?;
                (calendar_day(day)?, clock_time(time)?, offset)
            }
        };
        Some((DateTime::from_parts(day, clock), offset))
    }

    fn parse(&self, value: &Value) -> Option<ZonedDateTime> {
        let (wall, offset) = self.wall(value.as_str()?)?;
        if !self.parts.has_time() {
            return TimeZone::UTC.to_zoned_datetime(wall).ok();
        }
        let local = self.zone.to_ambiguous_zoned_datetime(wall);
        let date = match local.offset() {
            AmbiguousOffset::Gap { .. } => return None,
            AmbiguousOffset::Fold { .. } if let Some(offset) = offset => {
                let later = local.clone().later().ok()?;
                if later.strftime("%:z").to_string() == offset {
                    return Some(later);
                }
                local.earlier()
            }
            _ => local.earlier(),
        }
        .ok()?;
        offset
            .is_none_or(|text| text == date.strftime("%:z").to_string())
            .then_some(date)
    }

    pub(super) fn selection(&self, value: &Value) -> Option<Selection> {
        if !self.range {
            return Some(Selection {
                start: self.parse(value)?,
                end: None,
            });
        }
        if value.as_object()?.len() != 2 {
            return None;
        }
        let start = self.parse(&value["start"])?;
        let end = self.parse(&value["end"])?;
        (start <= end).then_some(Selection {
            start,
            end: Some(end),
        })
    }

    pub(super) fn stored(&self, value: &Value) -> laravel::Result<Value> {
        let Some(selection) = self.selection(value) else {
            return Ok(Value::Null);
        };
        let store = |date: &ZonedDateTime| -> laravel::Result<String> {
            let stored = if self.parts.has_time() {
                date.with_time_zone(TimeZone::UTC)
            } else {
                self.zone
                    .to_zoned_datetime(date.datetime())
                    .map_err(|error| laravel::Error::msg(error.to_string()))?
            };
            strtime::format(&self.storage, &stored).map_err(|error| {
                laravel::Error::msg(format!("invalid picker format `{}`: {error}", self.storage))
            })
        };
        let start = store(&selection.start)?;
        match selection.end {
            Some(end) => Ok(json!({"start": start, "end": store(&end)?})),
            None => Ok(Value::String(start)),
        }
    }
}

pub(super) struct Selection {
    pub(super) start: ZonedDateTime,
    pub(super) end: Option<ZonedDateTime>,
}

impl Selection {
    pub(super) fn display(&self, pattern: &str, locale: &str) -> laravel::Result<String> {
        let start = format(&self.start, pattern, locale)?;
        match &self.end {
            Some(end) => Ok(format!("{start} – {}", format(end, pattern, locale)?)),
            None => Ok(start),
        }
    }

    pub(super) fn on_step(&self, parts: Parts, min: Option<&str>, step: &BigDecimal) -> bool {
        // HTML counts wall-clock seconds, or days for dates, relative to the minimum or epoch.
        let epoch = date(1970, 1, 1).at(0, 0, 0, 0);
        let base = min
            .and_then(|text| iso_value(text, parts.has_date()))
            .unwrap_or(epoch);
        let delta = if parts.has_date() {
            self.start.datetime().duration_since(base)
        } else {
            self.start.time().duration_since(base.time())
        };
        let scale = if parts.has_time() { 1000 } else { 86_400_000 };
        (BigDecimal::from(delta.as_millis()) % (step * BigDecimal::from(scale))).is_zero()
    }
}

fn iso_timestamp(text: &str, has_date: bool) -> Option<Timestamp> {
    if !has_date && text.as_bytes().get(2) == Some(&b':') && text.contains(['+', '-', 'Z', 'z']) {
        let today = laravel::now().date();
        return format!("{today}T{text}").parse().ok();
    }
    text.parse().ok()
}

fn iso_value(text: &str, has_date: bool) -> Option<DateTime> {
    iso_timestamp(text, has_date)
        .map(|instant| TimeZone::UTC.to_datetime(instant))
        .or_else(|| civil_value(text, has_date))
}

fn civil_value(text: &str, has_date: bool) -> Option<DateTime> {
    if let Ok(wall) = text.parse::<DateTime>() {
        return Some(wall);
    }
    if !has_date {
        let today = laravel::now().date();
        return Some(DateTime::from_parts(today, text.parse().ok()?));
    }
    Some(calendar_day(text)?.at(0, 0, 0, 0))
}

pub(super) fn calendar_day(text: &str) -> Option<Date> {
    date_shape(text).then(|| text.parse().ok())?
}

fn matches_shape(text: &str, shape: &str) -> bool {
    text.len() == shape.len()
        && text.bytes().zip(shape.bytes()).all(|(byte, expected)| {
            if expected == b'#' {
                byte.is_ascii_digit()
            } else {
                byte == expected
            }
        })
}

fn date_shape(text: &str) -> bool {
    !text.starts_with("0000") && matches_shape(text, "####-##-##")
}

fn time_shape(text: &str) -> bool {
    if let Some((clock, fraction)) = text.split_once('.') {
        return matches_shape(clock, "##:##:##")
            && (1..=3).contains(&fraction.len())
            && fraction.bytes().all(|byte| byte.is_ascii_digit());
    }
    matches_shape(text, "##:##") || matches_shape(text, "##:##:##")
}

fn split_date_time(text: &str) -> Option<(&str, &str, Option<&str>)> {
    let (day, time) = text.split_once('T')?;
    let (time, offset) = match time.find(['+', '-']) {
        Some(index) if matches_shape(&time[index + 1..], "##:##") => {
            (&time[..index], Some(&time[index..]))
        }
        Some(_) => return None,
        None => (time, None),
    };
    (date_shape(day) && time_shape(time)).then_some((day, time, offset))
}

fn clock_time(text: &str) -> Option<Time> {
    // Jiff maps a leap second to 59; browsers require seconds in 0..=59.
    if !time_shape(text) || text.get(6..8) == Some("60") {
        return None;
    }
    text.parse().ok()
}
