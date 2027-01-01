use std::collections::BTreeMap;
use std::future::Future;
use std::sync::Arc;

use bigdecimal::BigDecimal;
use jiff::civil::{Date, DateTime, Time};
use jiff::tz::TimeZone;
use jiff::{Timestamp, ZonedDateTime};
use laravel::lang;
use serde_json::{Value, json};

use super::date_range_picker::RangeSettings;
use super::date_time_state::{DateTimeState, Parts};
use super::{Affixes, BoxFuture, Field, FieldBase, FieldName, ResolvedField};
use crate::props::{Prop, Props, attributes, non_empty};
use crate::schemas::Method;
use crate::{Attributes, Context, HtmlString};

/// A setting that accepts several native input types, such as a civil date or an ISO date
/// string. A closure may return the same types as a fixed setting.
#[derive(Clone, Debug)]
pub struct PickerSetting<T>(pub(super) Prop<T>);

impl<T, F, Fut, U> From<F> for PickerSetting<T>
where
    T: Clone + Send + Sync + 'static,
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<U>> + Send + 'static,
    U: Into<Self> + Send,
{
    fn from(callback: F) -> Self {
        Self(Prop::from(move |context: Context| {
            let result = callback(context.clone());
            async move { result.await?.into().0.resolve(&context).await }
        }))
    }
}

macro_rules! picker_dates {
    ($($type:ty),*) => {$(
        impl From<$type> for PickerSetting<String> {
            fn from(value: $type) -> Self {
                Self(Prop::fixed(value.to_string()))
            }
        }

        impl From<Vec<$type>> for PickerSetting<Vec<String>> {
            fn from(values: Vec<$type>) -> Self {
                Self(Prop::fixed(values.iter().map(ToString::to_string).collect()))
            }
        }

        impl<const N: usize> From<[$type; N]> for PickerSetting<Vec<String>> {
            fn from(values: [$type; N]) -> Self {
                Vec::from(values).into()
            }
        }
    )*};
}

picker_dates!(&str, String, Date, DateTime, Time, Timestamp, ZonedDateTime);

macro_rules! picker_steps {
    ($($type:ty),*) => {$(
        impl From<$type> for PickerSetting<Value> {
            fn from(value: $type) -> Self {
                Self(Prop::fixed(Value::from(value)))
            }
        }
    )*};
}

picker_steps!(&str, String, i32, u32, u64, usize);

impl From<f64> for PickerSetting<Value> {
    fn from(value: f64) -> Self {
        // JSON would silently turn a non-finite interval into an unset step.
        Self(Prop::fixed(if value.is_finite() {
            Value::from(value)
        } else {
            Value::String(value.to_string())
        }))
    }
}

pub(super) const DATE: u8 = 1;
pub(super) const TIME: u8 = 2;
pub(super) const RANGE: u8 = 3;

/// A date and time, with a native input by default and a calendar and clock with `native(false)`.
pub type DateTimePicker = Picker<0>;

field_builders!(DateTimePicker);
crate::affix_builders!(DateTimePicker, affixes);

macro_rules! setting {
    ($name:ident, $type:ty, $doc:literal) => {
        #[doc = $doc]
        #[must_use]
        pub fn $name(mut self, value: impl Into<Prop<$type>>) -> Self {
            self.$name = value.into();
            self
        }
    };
    ($name:ident, $type:ty, $doc:literal, $reset:ident, $default:expr) => {
        setting!($name, $type, $doc);
        #[doc = concat!("Restores the default for `", stringify!($name), "()`.")]
        #[must_use]
        pub fn $reset(self) -> Self {
            self.$name($default)
        }
    };
}

macro_rules! date_setting {
    ($name:ident, $reset:ident, $doc:literal) => {
        #[doc = $doc]
        #[must_use]
        pub fn $name(mut self, value: impl Into<PickerSetting<String>>) -> Self {
            self.$name = value.into().0;
            self
        }

        #[doc = concat!("Removes the value set with `", stringify!($name), "()`.")]
        #[must_use]
        pub fn $reset(self) -> Self {
            self.$name("")
        }
    };
}

/// The settings shared by the four picker types. Only the range picker offers presets and day counts.
#[derive(Clone, Debug)]
pub struct Picker<const KIND: u8> {
    field: FieldBase,
    pub(super) affixes: Affixes,
    pub(super) range: RangeSettings,
    placeholder: Prop<String>,
    read_only: Prop<bool>,
    native: Prop<bool>,
    date: Prop<bool>,
    time: Prop<bool>,
    seconds: Prop<bool>,
    format: Prop<String>,
    display_format: Prop<String>,
    default_date_display_format: Prop<String>,
    default_date_time_display_format: Prop<String>,
    default_date_time_with_seconds_display_format: Prop<String>,
    default_time_display_format: Prop<String>,
    default_time_with_seconds_display_format: Prop<String>,
    timezone: Prop<String>,
    locale: Prop<String>,
    first_day_of_week: i32,
    close_on_date_selection: Prop<bool>,
    min_date: Prop<String>,
    max_date: Prop<String>,
    default_focused_date: Prop<String>,
    disabled_dates: Prop<Vec<String>>,
    step: Prop<Value>,
    hours_step: Prop<u32>,
    minutes_step: Prop<u32>,
    seconds_step: Prop<u32>,
    datalist: Prop<Vec<String>>,
    loading_placeholder: Prop<Option<HtmlString>>,
    extra_trigger_attributes: Vec<Prop<BTreeMap<String, Value>>>,
}

impl<const KIND: u8> Picker<KIND> {
    /// Creates a picker for a state path or model column.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        let kind = if KIND == RANGE {
            "date-range-picker"
        } else {
            "date-time-picker"
        };
        Self {
            field: FieldBase::new(kind, name),
            affixes: Affixes::default(),
            range: RangeSettings::default(),
            placeholder: "".into(),
            read_only: false.into(),
            native: true.into(),
            date: true.into(),
            time: true.into(),
            seconds: true.into(),
            format: "".into(),
            display_format: "".into(),
            default_date_display_format: "%b %-d, %Y".into(),
            default_date_time_display_format: "%b %-d, %Y %R".into(),
            default_date_time_with_seconds_display_format: "%b %-d, %Y %T".into(),
            default_time_display_format: "%R".into(),
            default_time_with_seconds_display_format: "%T".into(),
            timezone: "".into(),
            locale: "".into(),
            first_day_of_week: 1,
            close_on_date_selection: (KIND == RANGE).into(),
            min_date: "".into(),
            max_date: "".into(),
            default_focused_date: "".into(),
            disabled_dates: Prop::fixed(Vec::new()),
            step: Prop::fixed(Value::Null),
            hours_step: 1.into(),
            minutes_step: 1.into(),
            seconds_step: 1.into(),
            datalist: Prop::fixed(Vec::new()),
            loading_placeholder: Prop::fixed(None),
            extra_trigger_attributes: Vec::new(),
        }
    }

    /// Uses the attribute's name, label, rules and access decisions.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    /// Creates a picker for a value stored on the link to the owner of a related record action,
    /// as [`from_pivot_attribute`](super::from_pivot_attribute) describes. Its state path is
    /// `pivot.` and the attribute's name.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        super::from_pivot_attribute(case, Self::new)
    }

    setting!(
        placeholder,
        String,
        "Sets the empty input hint.",
        without_placeholder,
        ""
    );
    setting!(
        read_only,
        bool,
        "Prevents editing without excluding the value from submission."
    );
    setting!(
        native,
        bool,
        "Uses the browser's picker unless false. Ranges always use the calendar."
    );
    setting!(
        date,
        bool,
        "Includes a calendar date. Time pickers never include one."
    );
    setting!(
        time,
        bool,
        "Includes a clock. Date and range pickers never include one."
    );
    setting!(
        seconds,
        bool,
        "Shows seconds and includes them in the default storage format."
    );
    setting!(
        format,
        String,
        "Sets the Jiff strftime format for loading and submission.",
        without_format,
        ""
    );
    setting!(
        display_format,
        String,
        "Sets the calendar's localized strftime pattern.",
        without_display_format,
        ""
    );
    setting!(
        default_date_display_format,
        String,
        "Sets the default display pattern for dates."
    );
    setting!(
        default_time_display_format,
        String,
        "Sets the default display pattern for times without seconds."
    );
    setting!(
        default_time_with_seconds_display_format,
        String,
        "Sets the default display pattern for times with seconds."
    );
    setting!(
        default_date_time_display_format,
        String,
        "Sets the default display pattern for dates and times without seconds."
    );
    setting!(
        default_date_time_with_seconds_display_format,
        String,
        "Sets the default display pattern for dates and times with seconds."
    );
    setting!(
        timezone,
        String,
        "Displays times in this IANA time zone instead of UTC.",
        without_timezone,
        ""
    );
    setting!(
        locale,
        String,
        "Overrides the request locale for this calendar.",
        without_locale,
        ""
    );
    setting!(
        close_on_date_selection,
        bool,
        "Closes the calendar once a date or range is selected."
    );
    setting!(
        hours_step,
        u32,
        "Sets the interval between hours.",
        without_hours_step,
        1
    );
    setting!(
        minutes_step,
        u32,
        "Sets the interval between minutes.",
        without_minutes_step,
        1
    );
    setting!(
        seconds_step,
        u32,
        "Sets the interval between seconds.",
        without_seconds_step,
        1
    );
    setting!(
        datalist,
        Vec<String>,
        "Suggests values in an editable native input.",
        without_datalist,
        Vec::<String>::new()
    );
    date_setting!(
        min_date,
        without_min_date,
        "Sets the first allowed date or time, inclusive."
    );
    date_setting!(
        max_date,
        without_max_date,
        "Sets the last allowed date or time, inclusive."
    );
    date_setting!(
        default_focused_date,
        without_default_focused_date,
        "Opens an empty calendar on this date without selecting it."
    );

    /// Excludes the given dates, including dates inside a range.
    #[must_use]
    pub fn disabled_dates(mut self, dates: impl Into<PickerSetting<Vec<String>>>) -> Self {
        self.disabled_dates = dates.into().0;
        self
    }

    /// Clears the disabled dates.
    #[must_use]
    pub fn without_disabled_dates(self) -> Self {
        self.disabled_dates(Vec::<String>::new())
    }

    /// Overrides the native interval with a positive number of seconds (days for dates), or `"any"`.
    #[must_use]
    pub fn step(mut self, value: impl Into<PickerSetting<Value>>) -> Self {
        self.step = value.into().0;
        self
    }

    /// Calculates the native interval from the clock settings again.
    #[must_use]
    pub fn without_step(mut self) -> Self {
        self.step = Prop::fixed(Value::Null);
        self
    }

    /// Sets the first weekday from Sunday (`0` or `7`) through Saturday (`6`).
    #[must_use]
    pub fn first_day_of_week(mut self, day: i32) -> Self {
        self.first_day_of_week = if (0..=7).contains(&day) { day } else { 1 };
        self
    }

    /// Starts each week on Sunday.
    #[must_use]
    pub fn week_starts_on_sunday(self) -> Self {
        self.first_day_of_week(7)
    }

    /// Starts each week on Monday.
    #[must_use]
    pub fn week_starts_on_monday(self) -> Self {
        self.first_day_of_week(1)
    }

    /// Restores the default Monday start.
    #[must_use]
    pub fn reset_first_day_of_week(self) -> Self {
        self.week_starts_on_monday()
    }

    /// Shows trusted HTML while the calendar loads.
    #[must_use]
    pub fn loading_placeholder(mut self, html: impl Into<Prop<Option<HtmlString>>>) -> Self {
        self.loading_placeholder = html.into();
        self
    }

    /// Restores the calendar's default loading placeholder.
    #[must_use]
    pub fn without_loading_placeholder(mut self) -> Self {
        self.loading_placeholder = Prop::fixed(None);
        self
    }

    /// Replaces the additional HTML attributes on the calendar button.
    #[must_use]
    pub fn extra_trigger_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.extra_trigger_attributes = vec![attributes.into()];
        self
    }

    /// Adds attributes to the calendar button, joining classes and replacing other values.
    #[must_use]
    pub fn merge_extra_trigger_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.extra_trigger_attributes.push(attributes.into());
        self
    }

    async fn state(&self, context: &Context) -> laravel::Result<DateTimeState> {
        let date = KIND == RANGE || (KIND != TIME && self.date.resolve(context).await?);
        let time = !matches!(KIND, DATE | RANGE) && self.time.resolve(context).await?;
        let parts = match (date, time) {
            (true, true) => Parts::DateTime,
            (true, false) => Parts::Date,
            (false, true) => Parts::Time,
            _ => return Err(laravel::Error::msg("a picker must include a date or time")),
        };
        let seconds = self.seconds.resolve(context).await?;
        let storage = non_empty(self.format.resolve(context).await?)
            .unwrap_or_else(|| parts.pattern(seconds).replace("%FT", "%F "));
        let zone = if time || storage.split("%%").any(|part| part.contains("%s")) {
            let name = self.timezone.resolve(context).await?;
            if name.is_empty() {
                TimeZone::UTC
            } else {
                TimeZone::get(&name).map_err(|error| {
                    laravel::Error::msg(format!("unknown timezone `{name}`: {error}"))
                })?
            }
        } else {
            TimeZone::UTC
        };
        Ok(DateTimeState {
            parts,
            seconds,
            range: KIND == RANGE,
            storage,
            zone,
        })
    }

    async fn display(
        &self,
        context: &Context,
        state: &DateTimeState,
        value: &Value,
        locale: &str,
    ) -> laravel::Result<Option<String>> {
        let Some(selection) = state.selection(value) else {
            return Ok(None);
        };
        let mut pattern = self.display_format.resolve(context).await?;
        if pattern.is_empty() {
            pattern = match (state.parts, state.seconds) {
                (Parts::Date, _) => &self.default_date_display_format,
                (Parts::Time, true) => &self.default_time_with_seconds_display_format,
                (Parts::Time, false) => &self.default_time_display_format,
                (Parts::DateTime, true) => &self.default_date_time_with_seconds_display_format,
                (Parts::DateTime, false) => &self.default_date_time_display_format,
            }
            .resolve(context)
            .await?;
        }
        selection.display(&pattern, locale).map(Some)
    }

    async fn calendar_locale(&self, context: &Context) -> laravel::Result<String> {
        Ok(non_empty(self.locale.resolve(context).await?).unwrap_or_else(lang::locale))
    }

    async fn excluded(&self, context: &Context) -> laravel::Result<Vec<String>> {
        self.disabled_dates
            .resolve(context)
            .await?
            .iter()
            .map(|text| {
                text.parse::<Date>()
                    .or_else(|_| {
                        text.parse::<Timestamp>()
                            .map(|instant| TimeZone::UTC.to_datetime(instant).date())
                    })
                    .map(|date| date.to_string())
                    .map_err(|_| laravel::Error::msg(format!("invalid disabled date `{text}`")))
            })
            .collect()
    }

    async fn interval(&self, context: &Context, state: &DateTimeState) -> laravel::Result<Value> {
        let step = self.step.resolve(context).await?;
        if !step.is_null() && step != "" {
            decimal_step(&step)?;
            return Ok(step);
        }
        if state.parts.has_time() {
            for (setting, scale) in [
                (&self.seconds_step, 1_u64),
                (&self.minutes_step, 60),
                (&self.hours_step, 3600),
            ] {
                let count = setting.resolve(context).await?;
                if count > 1 {
                    return Ok(Value::from(u64::from(count) * scale));
                }
            }
            if state.seconds {
                return Ok(Value::from(1));
            }
        }
        Ok(Value::Null)
    }

    async fn error(
        &self,
        context: &Context,
        value: &Value,
        field: &ResolvedField,
    ) -> laravel::Result<Option<String>> {
        if value.is_null() || (KIND != RANGE && value == "") {
            return Ok(field.required_error(value));
        }
        let state = self.state(context).await?;
        let Some(selection) = state.selection(value) else {
            return Ok(Some(field.validation_message(
                "date",
                "The :attribute field must be a valid date.",
            )));
        };
        let start = &selection.start;
        let end = selection.end.as_ref().unwrap_or(start);
        let pattern = state.parts.pattern(state.seconds);
        let min = state.limit(&self.min_date.resolve(context).await?)?;
        if let Some(min) = &min
            && min.compare(start, pattern).is_gt()
        {
            return Ok(Some(field.validation_message_with(
                "after_or_equal",
                "The :attribute field must be a date after or equal to :date.",
                vec![("date", min.local.clone())],
            )));
        }
        if let Some(max) = state.limit(&self.max_date.resolve(context).await?)?
            && max.compare(end, pattern).is_lt()
        {
            return Ok(Some(field.validation_message_with(
                "before_or_equal",
                "The :attribute field must be a date before or equal to :date.",
                vec![("date", max.local)],
            )));
        }
        if state.parts.has_date() {
            let first = start.date().to_string();
            let last = end.date().to_string();
            if self
                .excluded(context)
                .await?
                .iter()
                .any(|day| day >= &first && day <= &last)
            {
                return Ok(Some(field.validation_message(
                    "not_in",
                    "The selected :attribute is invalid.",
                )));
            }
        }
        if KIND == RANGE {
            let days = end.date().duration_since(start.date()).as_hours() / 24 + 1;
            if let Some(min) = self.range.min_days.resolve(context).await?
                && days < i64::from(min)
            {
                return Ok(Some(field.validation_message_with(
                    "min",
                    "filament-forms::components.date_range_picker.validation.min_days",
                    vec![("min", min.to_string())],
                )));
            }
            if let Some(max) = self.range.max_days.resolve(context).await?
                && days > i64::from(max)
            {
                return Ok(Some(field.validation_message_with(
                    "max",
                    "filament-forms::components.date_range_picker.validation.max_days",
                    vec![("max", max.to_string())],
                )));
            }
            return Ok(None);
        }
        let valid = if self.native.resolve(context).await? {
            decimal_step(&self.interval(context, &state).await?)?.is_none_or(|step| {
                selection.on_step(
                    state.parts,
                    min.as_ref().map(|limit| limit.local.as_str()),
                    &step,
                )
            })
        } else {
            !state.parts.has_time()
                || (u32::from(start.hour().unsigned_abs())
                    .is_multiple_of(self.hours_step.resolve(context).await?.max(1))
                    && u32::from(start.minute().unsigned_abs())
                        .is_multiple_of(self.minutes_step.resolve(context).await?.max(1))
                    && (!state.seconds
                        || u32::from(start.second().unsigned_abs())
                            .is_multiple_of(self.seconds_step.resolve(context).await?.max(1))))
        };
        Ok((!valid).then(|| field.validation_message("in", "The selected :attribute is invalid.")))
    }
}

impl<const KIND: u8> Field for Picker<KIND> {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        let mut problems = Vec::new();
        macro_rules! server_settings {
            ($($name:ident),*) => {$(
                if self.$name.is_expression() {
                    problems.push(concat!(stringify!($name), "() takes a fixed value or a closure, not an expression").to_owned());
                }
            )*};
        }
        server_settings!(
            native,
            date,
            time,
            seconds,
            format,
            display_format,
            timezone,
            locale,
            default_date_display_format,
            default_date_time_display_format,
            default_date_time_with_seconds_display_format,
            default_time_display_format,
            default_time_with_seconds_display_format,
            close_on_date_selection,
            hours_step,
            minutes_step,
            seconds_step,
            datalist
        );
        if KIND == RANGE {
            problems.extend(self.range.problems());
        }
        if self
            .extra_trigger_attributes
            .iter()
            .any(Prop::is_expression)
        {
            problems.push(
                "trigger attributes take fixed values or closures, not expressions".to_owned(),
            );
        }
        if KIND != RANGE
            && (KIND == TIME || self.date.value() == Some(&false))
            && (KIND == DATE || self.time.value() == Some(&false))
        {
            problems.push("a picker must include a date or time".to_owned());
        }
        if KIND != RANGE
            && self.native.value() == Some(&true)
            && let Some(step) = self.step.value()
            && step != ""
            && let Err(error) = decimal_step(step)
        {
            problems.push(error.to_string());
        }
        if problems.is_empty() {
            Ok(())
        } else {
            Err(problems)
        }
    }

    fn filled_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(self.state(context).await?.browser(&value, true)) })
    }

    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(self.state(context).await?.browser(&value, false)) })
    }

    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(if KIND != RANGE && value == "" {
                Value::Null
            } else {
                value
            })
        })
    }

    fn submit_value<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { self.state(context).await?.stored(&value) })
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(self.error(context, value, field))
    }

    fn json_schema(&self, _: bool) -> Value {
        if KIND != RANGE {
            return json!({"type":"string"});
        }
        let day = json!({"type":"string", "format":"date"});
        json!({"type":"object", "properties":{"start": day, "end": day}, "required":["start", "end"], "additionalProperties":false})
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        let picker = Arc::new(self.clone());
        let format = Method::new(move |context: Context, arguments: Value| {
            let picker = Arc::clone(&picker);
            async move {
                let state = picker.state(&context).await?;
                let locale = picker.calendar_locale(&context).await?;
                picker
                    .display(&context, &state, &arguments["value"], &locale)
                    .await
            }
        });
        BTreeMap::from([("format".to_owned(), format)])
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let state = self.state(context).await?;
            let native = KIND != RANGE && self.native.resolve(context).await?;
            let read_only = self.read_only.resolve(context).await?;
            let min = state.limit(&self.min_date.resolve(context).await?)?;
            let max = state.limit(&self.max_date.resolve(context).await?)?;
            // Only the server can compare instants during a repeated hour.
            let omit_min = native
                && min
                    .as_ref()
                    .is_some_and(|limit| limit.is_repeated(&state.zone));
            let omit_max = native
                && max
                    .as_ref()
                    .is_some_and(|limit| limit.is_repeated(&state.zone));
            let mut props = self
                .affixes
                .props(Props::new(), context)
                .await?
                .prop_map("placeholder", &self.placeholder, context, non_empty)
                .await?
                .resolved("readOnly", read_only, &self.read_only, context)
                .insert("native", native)
                .insert("date", state.parts.has_date())
                .insert("time", state.parts.has_time())
                .insert("seconds", state.seconds)
                .insert(
                    "minDate",
                    min.filter(|_| !omit_min).map(|limit| limit.local),
                )
                .insert(
                    "maxDate",
                    max.filter(|_| !omit_max).map(|limit| limit.local),
                );
            if native {
                let suggestions = if (field.is_disabled() && field.disabled_when.is_none())
                    || (read_only && !self.read_only.is_expression())
                {
                    Vec::new()
                } else {
                    self.datalist.resolve(context).await?
                };
                return Ok(props.insert("datalist", suggestions).insert(
                    "step",
                    if omit_min {
                        json!("any")
                    } else {
                        self.interval(context, &state).await?
                    },
                ));
            }
            let locale = self.calendar_locale(context).await?;
            let value = context.get(&self.field.name);
            let display = self.display(context, &state, &value, &locale).await?;
            let placeholder = self.loading_placeholder.resolve(context).await?;
            props = props
                .insert("locale", locale)
                .insert("displayText", display)
                .insert("displayValue", value)
                .insert("firstDayOfWeek", self.first_day_of_week)
                .insert("disabledDates", self.excluded(context).await?)
                .insert(
                    "defaultFocusedDate",
                    state.fill(&self.default_focused_date.resolve(context).await?),
                )
                .insert(
                    "closeOnDateSelection",
                    self.close_on_date_selection.resolve(context).await?,
                )
                .insert("hoursStep", self.hours_step.resolve(context).await?)
                .insert("minutesStep", self.minutes_step.resolve(context).await?)
                .insert("secondsStep", self.seconds_step.resolve(context).await?)
                .insert(
                    "loadingPlaceholder",
                    placeholder.as_ref().map(HtmlString::as_str),
                );
            let extra = attributes(
                &self.extra_trigger_attributes,
                None,
                context,
                context.state(),
            )
            .await?;
            if !extra.is_empty() {
                props = props.insert("extraTriggerAttributes", extra);
            }
            if KIND == RANGE {
                return self.range.props(props, context).await;
            }
            Ok(props)
        })
    }
}

fn decimal_step(step: &Value) -> laravel::Result<Option<BigDecimal>> {
    if step.is_null() || step == "any" {
        return Ok(None);
    }
    let text = step
        .as_str()
        .map_or_else(|| step.to_string(), str::to_owned);
    if text
        .parse::<f64>()
        .is_ok_and(|value| value > 0.0 && value.is_finite())
        && let Ok(decimal) = text.parse()
    {
        return Ok(Some(decimal));
    }
    Err(laravel::Error::msg(
        "a picker step must be positive or `any`",
    ))
}
