---
title: Date-time picker
---

## Introduction

Use `DateTimePicker` to collect a date and time, `DatePicker` for a date, or `TimePicker` for a time:

```rust
use filament::forms::{DatePicker, DateTimePicker, TimePicker};

DateTimePicker::new("starts_at");

DatePicker::new("birthday");

TimePicker::new("opens_at")
```

By default, users can type a value or open their browser's picker. To choose two dates together, use a [date range picker](date-range-picker).

## Customizing the storage format

The form submits a string or `null`. The default Jiff `strftime` formats are `%F %T`, `%F` and `%T` respectively. Use `format()` to change how the field reads and submits the value:

```rust
use filament::forms::DatePicker;

DatePicker::new("birthday")
    .format("%d/%m/%Y")
```

<DynamicSetting language="rust" methods="format()" expressions="none" />

## Disabling the seconds input

Use `seconds(false)` to collect hours and minutes. The default storage format also drops the seconds:

```rust
use filament::forms::TimePicker;

TimePicker::new("opens_at")
    .seconds(false)
```

On a `DateTimePicker`, use `date(false)` or `time(false)` to hide one part. If a live update adds the date back to a time, Filament uses today in the field's time zone. Adding the time back to a date uses midnight.

<DynamicSetting language="rust" methods="date() time() seconds()" expressions="none" />

## Setting the time zone

Use `timezone()` to display a time in another time zone. Filament converts it back to UTC on submission:

```rust
use filament::forms::DateTimePicker;

DateTimePicker::new("starts_at")
    .timezone("America/New_York")
```

<DynamicSetting language="rust" methods="timezone()" expressions="none" />

Filament rejects times skipped when the clocks move forward. When the clocks move back, a new time uses the earlier occurrence. Leaving an existing date-time unchanged keeps its occurrence. Use a date-time instead of a time alone when the offset depends on the date.

Plain dates keep their calendar day regardless of the field's time zone. If you use `format("%s")` to store a Unix timestamp, the date represents midnight in the field's time zone.

## Enabling the JavaScript date picker

Use `native(false)` to show a calendar and time inputs instead of the browser's picker. The calendar uses the application's current locale unless you set `locale()`:

```rust
use filament::forms::DateTimePicker;

DateTimePicker::new("starts_at")
    .native(false)
    .locale("fr")
```

<DynamicSetting language="rust" methods="native() locale()" expressions="none" />

### Customizing the display format

Use `display_format()` to change how the JavaScript picker shows the value without changing what the form submits. Filament requests the formatted text from the server after an edit. The browser controls the display format of native inputs.

On [direct forms](../panels/pages#submitting-a-form-directly), edits stay in the browser. The JavaScript picker shows the ISO value until the server renders the form again.

```rust
use filament::forms::DateTimePicker;

DateTimePicker::new("starts_at")
    .native(false)
    .display_format("%-d %B %Y %H:%M")
```

You may set defaults for each combination using `default_date_display_format()`, `default_date_time_display_format()`, `default_date_time_with_seconds_display_format()`, `default_time_display_format()` and `default_time_with_seconds_display_format()`. Use `without_display_format()` to restore the corresponding default.

<DynamicSetting language="rust" methods="display_format() default_date_display_format() default_date_time_display_format() default_date_time_with_seconds_display_format() default_time_display_format() default_time_with_seconds_display_format()" expressions="none" />

### Configuring the first day of the week

The week starts on Monday. Pass `0` or `7` for Sunday, `1` for Monday, through `6` for Saturday:

```rust
use filament::forms::DatePicker;

DatePicker::new("delivery_date")
    .native(false)
    .first_day_of_week(6)
```

You may also use `week_starts_on_sunday()`, `week_starts_on_monday()` or `reset_first_day_of_week()`.

### Focusing a default calendar date

Use `default_focused_date()` to open an empty calendar on a particular day without selecting it. Use `close_on_date_selection(true)` to close the picker as soon as the user chooses a day:

```rust
use filament::forms::DatePicker;

DatePicker::new("delivery_date")
    .native(false)
    .default_focused_date("2027-01-04")
    .close_on_date_selection(true)
```

<DynamicSetting language="rust" methods="default_focused_date() close_on_date_selection()" expressions="none" />

### Customizing the loading placeholder

Pass trusted HTML to `loading_placeholder()` to show it while the JavaScript picker loads. Use `extra_trigger_attributes()` to add attributes to the button that opens it:

```rust
use filament::forms::DatePicker;
use filament::HtmlString;

DatePicker::new("delivery_date")
    .native(false)
    .loading_placeholder(HtmlString::new("<span>Loading calendar…</span>"))
    .extra_trigger_attributes([("data-testid", "delivery-date")])
```

<DynamicSetting language="rust" methods="loading_placeholder() extra_trigger_attributes()" expressions="none" />

## Suggesting values with a datalist

Only editable native inputs support typing dates and suggesting values. Use `datalist()` to offer suggestions without restricting what users may type:

```rust
use filament::forms::TimePicker;

TimePicker::new("opens_at")
    .seconds(false)
    .datalist(["08:00", "09:00", "10:00"])
```

<DynamicSetting language="rust" methods="datalist()" expressions="none" />

## Adding affixes and making the field read-only

A read-only field still submits its value, which users can change with browser tools. You may add text or icons on either side:

```rust
use filament::forms::DateTimePicker;
use filament::Heroicon;

DateTimePicker::new("confirmed_at")
    .timezone("UTC")
    .prefix_icon(Heroicon::Calendar)
    .suffix("UTC")
    .read_only(true)
```

<DynamicSetting language="rust" methods="prefix() suffix() prefix_icon() suffix_icon() prefix_icon_color() suffix_icon_color() read_only()" expressions="browser" />

## Limiting dates and times

`min_date()` and `max_date()` include both limits. Use `disabled_dates()` to exclude individual days. Filament validates all three on the server, even when the native input can't grey out disabled dates:

```rust
use filament::forms::DatePicker;
use laravel::time::civil::date;

DatePicker::new("delivery_date")
    .native(false)
    .min_date(date(2027, 1, 1))
    .max_date(date(2027, 1, 31))
    .disabled_dates(["2027-01-04", "2027-01-05"])
```

<DynamicSetting language="rust" methods="min_date() max_date() disabled_dates()" expressions="none" />

For a date and time, Filament converts a `ZonedDateTime`, a `Timestamp` or a string with an offset to the field's time zone. A string without an offset, such as `max_date("2027-01-31 17:00")`, sets the latest allowed time to 5 PM in the field's time zone.

Date-only limits keep the supplied calendar day. Time-only limits ignore the date and can't cross midnight. With `seconds(false)`, both limits include the entire minute.

If a zoned limit falls in a repeated hour, only the server enforces that limit. Native inputs can't distinguish the two occurrences.

### Configuring the time input intervals

Use `hours_step()`, `minutes_step()` and `seconds_step()` to set the intervals for the JavaScript picker's individual inputs:

```rust
use filament::forms::TimePicker;

TimePicker::new("opens_at")
    .native(false)
    .seconds(false)
    .minutes_step(15)
```

A native input uses one interval, starting at the minimum when set. The first interval greater than one wins, checking seconds, minutes, then hours. Use `step()` to override it in seconds for times and date-times, or days for dates.

<DynamicSetting language="rust" methods="hours_step() minutes_step() seconds_step() step()" expressions="none" />
