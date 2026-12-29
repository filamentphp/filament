use serde_json::{Value, json};

use super::date_time_picker::{Picker, PickerSetting, RANGE};
use super::date_time_state::calendar_day;
use crate::Context;
use crate::props::{Prop, Props};

/// An inclusive pair of calendar dates, submitted together as `start` and `end`, or `null`.
pub type DateRangePicker = Picker<RANGE>;

field_builders!(DateRangePicker);
crate::affix_builders!(DateRangePicker, affixes);

impl DateRangePicker {
    /// Shows all presets with `true`, none with `false`, or an ordered list of built-in and
    /// custom presets. A closure may return any of these.
    #[must_use]
    pub fn presets(mut self, presets: impl Into<PickerSetting<Vec<DateRangePreset>>>) -> Self {
        self.range.presets = presets.into().0;
        self
    }

    /// Sets the shortest range, counting both endpoints.
    #[must_use]
    pub fn min_days(mut self, days: impl Into<PickerSetting<Option<u32>>>) -> Self {
        self.range.min_days = days.into().0;
        self
    }

    /// Removes the minimum range length.
    #[must_use]
    pub fn without_min_days(mut self) -> Self {
        self.range.min_days = Prop::fixed(None);
        self
    }

    /// Sets the longest range, counting both endpoints.
    #[must_use]
    pub fn max_days(mut self, days: impl Into<PickerSetting<Option<u32>>>) -> Self {
        self.range.max_days = days.into().0;
        self
    }

    /// Removes the maximum range length.
    #[must_use]
    pub fn without_max_days(mut self) -> Self {
        self.range.max_days = Prop::fixed(None);
        self
    }
}

impl From<u32> for PickerSetting<Option<u32>> {
    fn from(days: u32) -> Self {
        Some(days).into()
    }
}

impl From<Option<u32>> for PickerSetting<Option<u32>> {
    fn from(days: Option<u32>) -> Self {
        Self(Prop::fixed(days))
    }
}

/// A shortcut in a [`DateRangePicker`]. Relative dates follow the browser's calendar.
#[derive(Clone, Debug)]
pub enum DateRangePreset {
    /// Today only.
    Today,
    /// Yesterday only.
    Yesterday,
    /// The first day of this week through today.
    WeekToDate,
    /// The seven days ending today.
    PastSevenDays,
    /// The thirty days ending today.
    PastThirtyDays,
    /// The first day of this month through today.
    MonthToDate,
    /// All of last month.
    PreviousMonth,
    /// January 1 through today.
    YearToDate,
    /// An application-defined range, made with [`Self::custom`].
    Custom(String, Prop<(String, String)>),
}

impl DateRangePreset {
    /// A label and a pair of dates, or a closure returning the pair.
    #[must_use]
    pub fn custom(
        label: impl Into<String>,
        dates: impl Into<PickerSetting<(String, String)>>,
    ) -> Self {
        Self::Custom(label.into(), dates.into().0)
    }

    async fn resolve(&self, context: &Context) -> laravel::Result<Value> {
        let key = match self {
            Self::Today => "today",
            Self::Yesterday => "yesterday",
            Self::WeekToDate => "weekToDate",
            Self::PastSevenDays => "pastSevenDays",
            Self::PastThirtyDays => "pastThirtyDays",
            Self::MonthToDate => "monthToDate",
            Self::PreviousMonth => "previousMonth",
            Self::YearToDate => "yearToDate",
            Self::Custom(label, dates) => {
                let dates = dates.resolve(context).await?;
                validate_preset(label, Some(&dates)).map_err(laravel::Error::msg)?;
                let (start, end) = dates;
                return Ok(json!({"label": label, "start": start, "end": end}));
            }
        };
        Ok(Value::from(key))
    }
}

fn validate_preset(label: &str, dates: Option<&(String, String)>) -> Result<(), String> {
    if label.trim().is_empty()
        || dates.is_some_and(|(start, end)| {
            calendar_day(start).is_none() || calendar_day(end).is_none() || start > end
        })
    {
        return Err(format!(
            "the preset `{label}` needs a label and two dates in chronological order"
        ));
    }
    Ok(())
}

impl From<bool> for PickerSetting<Vec<DateRangePreset>> {
    fn from(enabled: bool) -> Self {
        if enabled {
            vec![
                DateRangePreset::Today,
                DateRangePreset::Yesterday,
                DateRangePreset::WeekToDate,
                DateRangePreset::PastSevenDays,
                DateRangePreset::PastThirtyDays,
                DateRangePreset::MonthToDate,
                DateRangePreset::PreviousMonth,
                DateRangePreset::YearToDate,
            ]
            .into()
        } else {
            Vec::new().into()
        }
    }
}

impl From<Vec<DateRangePreset>> for PickerSetting<Vec<DateRangePreset>> {
    fn from(presets: Vec<DateRangePreset>) -> Self {
        Self(Prop::fixed(presets))
    }
}

impl<const N: usize> From<[DateRangePreset; N]> for PickerSetting<Vec<DateRangePreset>> {
    fn from(presets: [DateRangePreset; N]) -> Self {
        Vec::from(presets).into()
    }
}

impl<A: ToString, B: ToString> From<(A, B)> for PickerSetting<(String, String)> {
    fn from((start, end): (A, B)) -> Self {
        Self(Prop::fixed((start.to_string(), end.to_string())))
    }
}

#[derive(Clone, Debug)]
pub(super) struct RangeSettings {
    presets: Prop<Vec<DateRangePreset>>,
    pub(super) min_days: Prop<Option<u32>>,
    pub(super) max_days: Prop<Option<u32>>,
}

impl Default for RangeSettings {
    fn default() -> Self {
        Self {
            presets: Prop::fixed(Vec::new()),
            min_days: Prop::fixed(None),
            max_days: Prop::fixed(None),
        }
    }
}

impl RangeSettings {
    pub(super) fn problems(&self) -> Vec<String> {
        let mut problems = Vec::new();
        if let Some(presets) = self.presets.value() {
            for preset in presets {
                if let DateRangePreset::Custom(label, dates) = preset
                    && let Err(problem) = validate_preset(label, dates.value())
                {
                    problems.push(problem);
                }
            }
        }
        problems
    }

    pub(super) async fn props(&self, props: Props, context: &Context) -> laravel::Result<Props> {
        let mut presets = Vec::new();
        for preset in self.presets.resolve(context).await? {
            presets.push(preset.resolve(context).await?);
        }
        Ok(props
            .insert("presets", presets)
            .insert("minDays", self.min_days.resolve(context).await?)
            .insert("maxDays", self.max_days.resolve(context).await?))
    }
}
