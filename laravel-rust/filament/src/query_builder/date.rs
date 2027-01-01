#[cfg(feature = "database")]
use std::any::TypeId;
use std::sync::Arc;

use jiff::civil::{Date, DateTime};
use jiff::tz::TimeZone;
use jiff::{RoundMode, Span, Timestamp, Unit, ZonedDateTime, ZonedDateTimeRound};
#[cfg(feature = "database")]
use laravel::db::{self, Condition, Driver, Expr};
use serde_json::{Map, Value, json};

use super::operator::Comparison;
use super::{Constraint, IsFilledOperator, Operator, OperatorContext, Related};
use crate::expression::state;
use crate::forms::{DatePicker, DateTimePicker, Select, SelectOption, TextInput};
use crate::resources::AttributeName;
use crate::schemas::{Component, Grid};
use crate::support::date::format;
use crate::{Attributes, Schema};

/// Constructors for constraints with the built-in date operators.
#[derive(Debug)]
pub struct DateConstraint;

impl DateConstraint {
    /// Matches calendar dates, or dates and times with `time(true)`, on a readable field or typed
    /// column.
    #[must_use]
    #[expect(
        clippy::new_ret_no_self,
        reason = "date, text and custom constraints share one builder and can be mixed in an array"
    )]
    pub fn new<A>(name: impl Into<AttributeName>) -> Constraint<A> {
        let mut filled = IsFilledOperator::new().cast_to_string(true);
        filled.requires_nullable = true;
        Constraint::new(name)
            .icon("query-builder::constraints.date")
            .operators([
                IsAfterOperator::new(),
                IsBeforeOperator::new(),
                IsDateOperator::new(),
                IsMonthOperator::new(),
                IsYearOperator::new(),
                filled,
            ])
    }

    /// Matches dates using the attribute's field, label and view decision.
    #[must_use]
    pub fn from_attribute<A>(case: impl Attributes) -> Constraint<A> {
        let case = Arc::new(case.attribute());
        Self::new(case.column_name()).with_case(case)
    }
}

macro_rules! date_operator {
    ($operator:ident, $kind:ident, $name:literal, $translation:literal, $doc:literal) => {
        #[doc = $doc]
        #[derive(Debug)]
        pub struct $operator;

        impl $operator {
            #[doc = concat!("Creates the `", $name, "` operator and its inverse.")]
            #[must_use]
            #[expect(
                clippy::new_ret_no_self,
                reason = "built-in and custom operators share one builder"
            )]
            pub fn new<A>() -> Operator<A> {
                const TRANSLATION: &str = concat!(
                    "filament-query-builder::query-builder.operators.date.",
                    $translation
                );
                let mut operator = Operator::new($name).label(|_: &A, rule: &OperatorContext| {
                    crate::localization::get(if rule.is_inverse {
                        concat!(
                            "filament-query-builder::query-builder.operators.date.",
                            $translation,
                            ".label.inverse"
                        )
                    } else {
                        concat!(
                            "filament-query-builder::query-builder.operators.date.",
                            $translation,
                            ".label.direct"
                        )
                    })
                });
                operator.translation = Some(TRANSLATION);
                let comparison: Arc<dyn Comparison<A>> = Arc::new(DateOperator::new(Kind::$kind));
                operator.comparison = Some(comparison);
                operator
            }
        }
    };
}

date_operator!(
    IsAfterOperator,
    After,
    "isAfter",
    "is_after",
    "Matches dates on or after a date or the start of a rolling window."
);
date_operator!(
    IsBeforeOperator,
    Before,
    "isBefore",
    "is_before",
    "Matches dates on or before a date or the start of a rolling window."
);
date_operator!(
    IsDateOperator,
    Date,
    "isDate",
    "is_date",
    "Matches one calendar day."
);
date_operator!(
    IsMonthOperator,
    Month,
    "isMonth",
    "is_month",
    "Matches a month of any year, read from the stored value."
);
date_operator!(
    IsYearOperator,
    Year,
    "isYear",
    "is_year",
    "Matches one calendar year."
);

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Kind {
    After,
    Before,
    Date,
    Month,
    Year,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum DateUnit {
    Second,
    Minute,
    Hour,
    Day,
    Week,
    Month,
    Quarter,
    Year,
}

impl DateUnit {
    const ALL: [Self; 8] = [
        Self::Second,
        Self::Minute,
        Self::Hour,
        Self::Day,
        Self::Week,
        Self::Month,
        Self::Quarter,
        Self::Year,
    ];

    fn key(self) -> &'static str {
        match self {
            Self::Second => "second",
            Self::Minute => "minute",
            Self::Hour => "hour",
            Self::Day => "day",
            Self::Week => "week",
            Self::Month => "month",
            Self::Quarter => "quarter",
            Self::Year => "year",
        }
    }

    /// The average length, which limits custom offsets before any arithmetic.
    fn seconds(self) -> i64 {
        match self {
            Self::Second => 1,
            Self::Minute => 60,
            Self::Hour => 3_600,
            Self::Day => 86_400,
            Self::Week => 604_800,
            Self::Month => 2_629_746,
            Self::Quarter => 7_889_238,
            Self::Year => 31_556_952,
        }
    }

    fn is_time(self) -> bool {
        matches!(self, Self::Second | Self::Minute | Self::Hour)
    }

    /// Months, quarters and years end on the last day of a shorter month.
    fn span(self, amount: i64) -> Option<Span> {
        let span = Span::new();
        match self {
            Self::Second => span.try_seconds(amount),
            Self::Minute => span.try_minutes(amount),
            Self::Hour => span.try_hours(amount),
            Self::Day => span.try_days(amount),
            Self::Week => span.try_weeks(amount),
            Self::Month => span.try_months(amount),
            Self::Quarter => span.try_months(amount.checked_mul(3)?),
            Self::Year => span.try_years(amount),
        }
        .ok()
    }
}

#[derive(Clone, Copy, Debug)]
enum Shift {
    By(DateUnit, i64),
    StartOf(DateUnit),
    StartOfDecade,
}

impl Shift {
    fn is_time(self) -> bool {
        matches!(self, Self::By(unit, _) | Self::StartOf(unit) if unit.is_time())
    }
}

const PRESETS: [(&str, Shift); 29] = [
    ("past_decade", Shift::By(DateUnit::Year, -10)),
    ("past_5_years", Shift::By(DateUnit::Year, -5)),
    ("past_2_years", Shift::By(DateUnit::Year, -2)),
    ("past_year", Shift::By(DateUnit::Year, -1)),
    ("past_6_months", Shift::By(DateUnit::Month, -6)),
    ("past_quarter", Shift::By(DateUnit::Quarter, -1)),
    ("past_month", Shift::By(DateUnit::Month, -1)),
    ("past_2_weeks", Shift::By(DateUnit::Week, -2)),
    ("past_week", Shift::By(DateUnit::Week, -1)),
    ("past_hour", Shift::By(DateUnit::Hour, -1)),
    ("past_minute", Shift::By(DateUnit::Minute, -1)),
    ("this_decade", Shift::StartOfDecade),
    ("this_year", Shift::StartOf(DateUnit::Year)),
    ("this_quarter", Shift::StartOf(DateUnit::Quarter)),
    ("this_month", Shift::StartOf(DateUnit::Month)),
    ("today", Shift::StartOf(DateUnit::Day)),
    ("this_hour", Shift::StartOf(DateUnit::Hour)),
    ("this_minute", Shift::StartOf(DateUnit::Minute)),
    ("next_minute", Shift::By(DateUnit::Minute, 1)),
    ("next_hour", Shift::By(DateUnit::Hour, 1)),
    ("next_week", Shift::By(DateUnit::Week, 1)),
    ("next_2_weeks", Shift::By(DateUnit::Week, 2)),
    ("next_month", Shift::By(DateUnit::Month, 1)),
    ("next_quarter", Shift::By(DateUnit::Quarter, 1)),
    ("next_6_months", Shift::By(DateUnit::Month, 6)),
    ("next_year", Shift::By(DateUnit::Year, 1)),
    ("next_2_years", Shift::By(DateUnit::Year, 2)),
    ("next_5_years", Shift::By(DateUnit::Year, 5)),
    ("next_decade", Shift::By(DateUnit::Year, 10)),
];

/// A calendar date, or an instant for a constraint with a time.
#[derive(Clone, Copy, Debug)]
enum Point {
    Day(Date),
    Instant(Timestamp),
}

/// A built-in date operator with its constraint's settings, which match a half-open range of
/// dates or times. Inverse rules match values outside it.
#[derive(Clone, Debug)]
struct DateOperator {
    kind: Kind,
    has_time: bool,
    zone: TimeZone,
    /// The type of the constraint's typed column, when it has one.
    #[cfg(feature = "database")]
    target_type: Option<TypeId>,
}

impl<A> Comparison<A> for DateOperator {
    fn resolve(
        &self,
        access: &A,
        constraint: &Constraint<A>,
        _: Option<Related>,
    ) -> laravel::Result<Arc<dyn Comparison<A>>> {
        let timezone = (constraint.timezone.0)(access);
        let zone = TimeZone::get(&timezone).map_err(|error| {
            laravel::Error::msg(format!("unknown timezone `{timezone}`: {error}"))
        })?;
        Ok(Arc::new(Self {
            kind: self.kind,
            has_time: (constraint.time.0)(access),
            zone,
            #[cfg(feature = "database")]
            target_type: constraint.target(access).value_type,
        }))
    }

    fn form(&self) -> Schema {
        match self.kind {
            Kind::Date => [DatePicker::new("date")
                .label(label("form.date.label"))
                .required(true)]
            .into(),
            Kind::Month => [Select::new("month")
                .label(label("form.month.label"))
                .options(
                    (1..=12)
                        .map(|month| SelectOption::new(month, month_label(month)))
                        .collect::<Vec<_>>(),
                )
                .required(true)]
            .into(),
            Kind::Year => [TextInput::new("year")
                .label(label("form.year.label"))
                .integer()
                .min_value(1.0)
                .max_value(9999.0)
                .required(true)]
            .into(),
            Kind::After | Kind::Before => self.point_form(),
        }
    }

    fn validate(&self, settings: &Value) -> Option<(&'static str, String)> {
        if self.kind == Kind::Month || self.point(settings).is_some() {
            return None;
        }
        let field = if settings["mode"] != "relative" {
            "date"
        } else if settings["preset"] == "custom" {
            "relative_value"
        } else {
            "preset"
        };
        let message = crate::localization::get("filament-query-builder::validation.date.range");
        Some((field, message))
    }

    fn summary(&self, settings: &Value) -> Vec<(&'static str, String)> {
        match self.kind {
            Kind::Month => vec![("month", month_label(month(settings)))],
            Kind::Year => vec![("year", year(settings).to_string())],
            Kind::After | Kind::Before | Kind::Date => {
                let point = self.point(settings).expect("validated date settings");
                let (date, pattern) = match point {
                    Point::Day(date) => (zoned(date, TimeZone::UTC), "%b %-d, %Y"),
                    Point::Instant(instant) => (
                        instant.to_zoned_datetime(self.zone.clone()),
                        "%a, %b %-d, %Y %H:%M:%S",
                    ),
                };
                let text =
                    format(&date, pattern, &laravel::lang::locale()).expect("a valid date pattern");
                vec![("date", text)]
            }
        }
    }

    fn describe(&self, rule: &OperatorContext) -> Map<String, Value> {
        let settings = rule.settings;
        if self.kind == Kind::Month {
            return Map::from_iter([("month".to_owned(), json!(month(settings)))]);
        }
        let (from, until) = self.range(settings);
        let text = |bound: Option<Point>| match bound {
            None => Value::Null,
            Some(Point::Day(date)) => date.to_string().into(),
            Some(Point::Instant(instant)) => instant
                .to_zoned_datetime(TimeZone::UTC)
                .strftime("%Y-%m-%dT%H:%M:%S%:z")
                .to_string()
                .into(),
        };
        Map::from_iter([(
            "range".to_owned(),
            json!({"from": text(from), "until": text(until)}),
        )])
    }

    #[cfg(feature = "database")]
    fn condition(
        &self,
        column: Expr,
        value_type: Option<TypeId>,
        rule: &OperatorContext,
        _: Driver,
    ) -> laravel::Result<Condition> {
        if self.kind == Kind::Month {
            let month = column.month();
            return Ok(if rule.is_inverse {
                month.ne(month_value(rule.settings))
            } else {
                month.eq(month_value(rule.settings))
            });
        }
        // A civil date and time column stores UTC wall times without an offset.
        let stores_civil_time = value_type.or(self.target_type).is_some_and(|kind| {
            kind == TypeId::of::<DateTime>() || kind == TypeId::of::<Option<DateTime>>()
        });
        let bind = |bound: Option<Point>| {
            bound.map(|bound| match bound {
                Point::Day(date) => db::Value::Date(Some(date)),
                Point::Instant(instant) if stores_civil_time => {
                    db::Value::DateTime(Some(TimeZone::UTC.to_datetime(instant)))
                }
                Point::Instant(instant) => db::Value::Timestamp(Some(instant)),
            })
        };
        let (from, until) = self.range(rule.settings);
        Ok(match (bind(from), bind(until), rule.is_inverse) {
            (Some(from), Some(until), false) => column.clone().ge(from) & column.lt(until),
            (Some(from), None, false) => column.ge(from),
            (None, Some(until), false) => column.lt(until),
            (None, None, false) => column.is_not_null(),
            (Some(from), Some(until), true) => column.clone().lt(from) | column.ge(until),
            (Some(from), None, true) => column.lt(from),
            (None, Some(until), true) => column.ge(until),
            // The range covers every date, so its opposite matches nothing.
            (None, None, true) => db::any(Vec::<Condition>::new()),
        })
    }
}

impl DateOperator {
    fn new(kind: Kind) -> Self {
        Self {
            kind,
            has_time: false,
            zone: TimeZone::UTC,
            #[cfg(feature = "database")]
            target_type: None,
        }
    }

    fn point_form(&self) -> Schema {
        let is_relative = state("mode").is("relative");
        let option = |key: &'static str, prefix: &str| {
            SelectOption::new(key, label(&format!("{prefix}.{key}")))
        };
        let presets = PRESETS
            .iter()
            .filter(|(_, shift)| self.has_time || !shift.is_time())
            .map(|(key, _)| *key)
            .chain(["custom"])
            .map(|key| option(key, "presets"))
            .collect::<Vec<_>>();
        let units = DateUnit::ALL
            .into_iter()
            .filter(|unit| self.has_time || !unit.is_time())
            .map(|unit| option(unit.key(), "unit_labels"))
            .collect::<Vec<_>>();
        let date: Component = if self.has_time {
            DateTimePicker::new("date")
                .timezone(self.zone.iana_name().unwrap_or("UTC").to_owned())
                .label(label("form.date.label"))
                .hidden(is_relative.clone())
                .required(true)
                .into()
        } else {
            DatePicker::new("date")
                .label(label("form.date.label"))
                .hidden(is_relative.clone())
                .required(true)
                .into()
        };
        (
            Select::new("mode")
                .label(label("form.mode.label"))
                .options([
                    option("absolute", "form.mode.options"),
                    option("relative", "form.mode.options"),
                ])
                .selectable_placeholder(false)
                .default("absolute"),
            date,
            Select::new("preset")
                .label(label("form.preset.label"))
                .options(presets)
                .selectable_placeholder(false)
                .default("past_month")
                .hidden(!is_relative.clone())
                .required(true),
            Grid::new()
                .schema((
                    Select::new("tense")
                        .label(label("form.tense.label"))
                        .options([
                            option("past", "form.tense.options"),
                            option("future", "form.tense.options"),
                        ])
                        .selectable_placeholder(false)
                        .default("past")
                        .required(true)
                        .column_span_full(),
                    TextInput::new("relative_value")
                        .label(label("form.relative_value.label"))
                        .integer()
                        .min_value(1.0)
                        .default("1")
                        .required(true),
                    Select::new("relative_unit")
                        .label(label("form.relative_unit.label"))
                        .options(units)
                        .selectable_placeholder(false)
                        .default(DateUnit::Day.key())
                        .required(true),
                ))
                .hidden((!is_relative).or(state("preset").is_not("custom"))),
        )
            .into()
    }

    /// The first matching value and the first value after the range. `None` leaves a side open.
    fn range(&self, settings: &Value) -> (Option<Point>, Option<Point>) {
        let point = self.point(settings).expect("validated date settings");
        let day = |point: Point| match point {
            Point::Day(date) => date,
            Point::Instant(_) => unreachable!("only rolling windows and times are instants"),
        };
        match self.kind {
            Kind::After => (
                match point {
                    Point::Instant(_) => Some(point),
                    Point::Day(date) => self.start_of_day(date),
                },
                None,
            ),
            // The selected day or second is included.
            Kind::Before => (
                None,
                match point {
                    Point::Instant(instant) => instant
                        .checked_add(Span::new().seconds(1))
                        .ok()
                        .map(Point::Instant),
                    Point::Day(date) => self.next_day(date),
                },
            ),
            Kind::Date => (self.start_of_day(day(point)), self.next_day(day(point))),
            Kind::Year => {
                let next = Date::new(day(point).year() + 1, 1, 1).ok();
                (
                    self.start_of_day(day(point)),
                    next.and_then(|date| self.start_of_day(date)),
                )
            }
            Kind::Month => unreachable!("a month has no range"),
        }
    }

    /// The selected calendar date or time in years 1 to 9999, or `None` outside them.
    fn point(&self, settings: &Value) -> Option<Point> {
        let point = match self.kind {
            Kind::Month => return None,
            Kind::Year => Point::Day(Date::new(i16::try_from(year(settings)).ok()?, 1, 1).ok()?),
            Kind::Date => Point::Day(settings["date"].as_str()?.parse().ok()?),
            Kind::After | Kind::Before if settings["mode"] != "relative" => {
                let text = settings["date"].as_str()?;
                if self.has_time {
                    // Pickers store times in UTC.
                    let time = text.parse::<DateTime>().ok()?;
                    Point::Instant(TimeZone::UTC.to_timestamp(time).ok()?)
                } else {
                    Point::Day(text.parse().ok()?)
                }
            }
            Kind::After | Kind::Before => self.relative_point(settings)?,
        };
        let year = match point {
            Point::Day(date) => date.year(),
            Point::Instant(instant) => instant.to_zoned_datetime(TimeZone::UTC).year(),
        };
        (1..=9999).contains(&year).then_some(point)
    }

    fn relative_point(&self, settings: &Value) -> Option<Point> {
        let now = Timestamp::from_second(laravel::now().timestamp().as_second())
            .ok()?
            .to_zoned_datetime(self.zone.clone());
        let preset = settings["preset"].as_str()?;
        if preset != "custom" {
            let (_, shift) = PRESETS.iter().find(|(key, _)| *key == preset)?;
            return shifted(&now, *shift);
        }
        let unit = DateUnit::ALL
            .into_iter()
            .find(|unit| settings["relative_unit"] == unit.key())?;
        let value = integer(&settings["relative_value"])?;
        // Reject huge offsets before any arithmetic.
        if i128::from(value) * i128::from(unit.seconds())
            > 10_000 * i128::from(DateUnit::Year.seconds())
        {
            return None;
        }
        let value = if settings["tense"] == "future" {
            value
        } else {
            -value
        };
        shifted(&now, Shift::By(unit, value))
    }

    /// Midnight at the start of a calendar day, in the constraint's time zone with a time.
    fn start_of_day(&self, date: Date) -> Option<Point> {
        if !self.has_time {
            return Some(Point::Day(date));
        }
        Some(Point::Instant(
            date.to_zoned_datetime(self.zone.clone()).ok()?.timestamp(),
        ))
    }

    /// The start of the following day, or `None` after the year 9999.
    fn next_day(&self, date: Date) -> Option<Point> {
        self.start_of_day(date.tomorrow().ok()?)
    }
}

/// `now` moved by a rolling window: an instant for time units, or the calendar date reached.
fn shifted(now: &ZonedDateTime, shift: Shift) -> Option<Point> {
    let today = now.date();
    let date = match shift {
        Shift::By(unit, amount) if unit.is_time() => {
            return Some(Point::Instant(
                now.checked_add(unit.span(amount)?).ok()?.timestamp(),
            ));
        }
        Shift::StartOf(unit) if unit.is_time() => {
            let start = ZonedDateTimeRound::new()
                .smallest(unit_of(unit))
                .mode(RoundMode::Trunc);
            return Some(Point::Instant(now.round(start).ok()?.timestamp()));
        }
        Shift::By(unit, amount) => today.checked_add(unit.span(amount)?).ok()?,
        Shift::StartOf(DateUnit::Year) => Date::new(today.year(), 1, 1).ok()?,
        Shift::StartOf(DateUnit::Quarter) => {
            Date::new(today.year(), (today.month() - 1) / 3 * 3 + 1, 1).ok()?
        }
        Shift::StartOf(DateUnit::Month) => today.first_of_month(),
        Shift::StartOf(_) => today,
        Shift::StartOfDecade => Date::new(today.year() - today.year().rem_euclid(10), 1, 1).ok()?,
    };
    Some(Point::Day(date))
}

fn unit_of(unit: DateUnit) -> Unit {
    match unit {
        DateUnit::Second => Unit::Second,
        DateUnit::Minute => Unit::Minute,
        _ => Unit::Hour,
    }
}

fn zoned(date: Date, zone: TimeZone) -> ZonedDateTime {
    date.to_zoned_datetime(zone)
        .expect("midnight in UTC exists")
}

fn integer(value: &Value) -> Option<i64> {
    value
        .as_i64()
        .or_else(|| value.as_str().and_then(|text| text.parse().ok()))
}

fn year(settings: &Value) -> i64 {
    integer(&settings["year"]).expect("a validated year")
}

fn month(settings: &Value) -> i8 {
    integer(&settings["month"])
        .and_then(|month| i8::try_from(month).ok())
        .expect("a validated month")
}

#[cfg(feature = "database")]
fn month_value(settings: &Value) -> i64 {
    i64::from(month(settings))
}

fn label(key: &str) -> String {
    crate::localization::get(&format!(
        "filament-query-builder::query-builder.operators.date.{key}"
    ))
}

/// The month's name in the request's locale.
fn month_label(month: i8) -> String {
    let date = Date::new(2000, month, 1).expect("a month from 1 to 12");
    format(&zoned(date, TimeZone::UTC), "%B", &laravel::lang::locale())
        .expect("a valid date pattern")
}
