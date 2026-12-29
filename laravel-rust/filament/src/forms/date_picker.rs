use super::date_time_picker::{DATE, Picker};

/// A calendar date without a time, even when `time(true)` is set.
pub type DatePicker = Picker<DATE>;

field_builders!(DatePicker);
crate::affix_builders!(DatePicker, affixes);
