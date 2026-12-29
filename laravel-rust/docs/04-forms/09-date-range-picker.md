---
title: Date range picker
---

## Introduction

Use `DateRangePicker` to select two dates in one calendar:

```rust
use filament::forms::DateRangePicker;
use serde_json::json;

DateRangePicker::new("period")
    .default(json!({"start": "2026-10-26", "end": "2026-11-03"}))
```

The first date starts a preview. Choose a second date to confirm the range, or press Escape to cancel. Clearing the field submits `null`. Otherwise, the form submits an object with `start` and `end`, including both days.

The range picker always uses the JavaScript calendar. It accepts the [date picker's](date-time-picker) storage and display formats, locale, first day of the week, default focused date and affixes. Use `close_on_date_selection(false)` to keep the calendar open after choosing a range.

## Offering presets

Use `presets(true)` to offer today, yesterday, week to date, the past seven or thirty days, month to date, the previous month and year to date. These use today's date in the user's browser:

```rust
use filament::forms::DateRangePicker;

DateRangePicker::new("period")
    .presets(true)
```

To choose which presets appear and in what order, pass a list. For a custom label, supply a pair of ISO dates or a callback returning the pair:

```rust
use filament::forms::{DateRangePicker, DateRangePreset};

DateRangePicker::new("period")
    .presets([
        DateRangePreset::PastSevenDays,
        DateRangePreset::MonthToDate,
        DateRangePreset::custom("Autumn sale", ("2026-10-26", "2026-11-03")),
    ])
```

<DynamicSetting language="rust" methods="presets()" expressions="none" />

## Limiting the range

Use `min_days()` and `max_days()` to limit the length, counting both ends. A range can't include a disabled date, even between the endpoints. These limits also apply to presets and are validated on the server:

```rust
use filament::forms::DateRangePicker;

DateRangePicker::new("stay")
    .min_days(2)
    .max_days(14)
    .min_date("2027-01-01")
    .max_date("2027-03-31")
    .disabled_dates(["2027-02-14"])
```

<DynamicSetting language="rust" methods="min_days() max_days() min_date() max_date() disabled_dates()" expressions="none" />

Callbacks for `min_days()` and `max_days()` may return `None` to remove the limit. To remove a fixed limit, use `without_min_days()` or `without_max_days()`.
