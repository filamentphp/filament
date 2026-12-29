use super::date_time_picker::{Picker, TIME};

/// A clock time without a date, even when `date(true)` is set.
pub type TimePicker = Picker<TIME>;

field_builders!(TimePicker);
crate::affix_builders!(TimePicker, affixes);
