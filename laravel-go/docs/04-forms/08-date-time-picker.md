---
title: Date-time picker
---

## Introduction

Use `forms.NewDateTimePicker()` to collect a date and time, `forms.NewDatePicker()` for a date, or `forms.NewTimePicker()` for a time:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDateTimePicker("starts_at")

forms.NewDatePicker("birthday")

forms.NewTimePicker("opens_at")
```

By default, users can type a value or open their browser's picker. To choose two dates together, use a [date range picker](date-range-picker).

## Customizing the storage format

The form submits a string or `null`. The default Go layouts are `2006-01-02 15:04:05`, `2006-01-02` and `15:04:05` respectively. Use `Format()` to change how the field reads and submits the value:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDatePicker("birthday").
	Format("02/01/2006")
```

Use `WithoutFormat()` to restore the default. To decode a date-time into a `time.Time`, use `Format(time.RFC3339)`.

<DynamicSetting language="go" methods="Format()" expressions="none" />

## Disabling the seconds input

Use `Seconds(false)` to collect hours and minutes. The default storage format also drops the seconds:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTimePicker("opens_at").
	Seconds(false)
```

On a `DateTimePicker`, use `Date(false)` or `Time(false)` to hide one part. If a live update adds the date back to a time, Filament uses today in the field's time zone. Adding the time back to a date uses midnight.

<DynamicSetting language="go" methods="Date() Time() Seconds()" expressions="none" />

## Setting the time zone

Use `Timezone()` to display a time in another time zone. Filament converts it back to UTC on submission:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDateTimePicker("starts_at").
	Timezone("America/New_York")
```

<DynamicSetting language="go" methods="Timezone()" expressions="none" />

Filament rejects times skipped when the clocks move forward. When the clocks move back, a new time uses the earlier occurrence. Leaving an existing date-time unchanged keeps its occurrence. Use a date-time instead of a time alone when the offset depends on the date.

Plain dates keep their calendar day regardless of the field's time zone. Use `WithoutTimezone()` to restore UTC for times.

## Enabling the JavaScript date picker

Use `Native(false)` to show a calendar and time inputs instead of the browser's picker. The calendar uses the application's current locale unless you set `Locale()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDateTimePicker("starts_at").
	Native(false).
	Locale("ar")
```

Filament includes date translations for the same [languages as the panel](../panels/localization#choosing-a-language).

<DynamicSetting language="go" methods="Native() Locale()" expressions="none" />

### Customizing the display format

Use `DisplayFormat()` to change how the JavaScript picker shows the value without changing what the form submits. Filament requests the formatted text from the server after an edit. The browser controls the display format of native inputs.

On [direct forms](../panels/pages#submitting-a-form-directly), edits stay in the browser. The JavaScript picker shows the ISO value until the server renders the form again.

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDateTimePicker("starts_at").
	Native(false).
	DisplayFormat("2 January 2006 15:04")
```

You may set defaults for each combination using `DefaultDateDisplayFormat()`, `DefaultDateTimeDisplayFormat()`, `DefaultDateTimeWithSecondsDisplayFormat()`, `DefaultTimeDisplayFormat()` and `DefaultTimeWithSecondsDisplayFormat()`. Use `WithoutDisplayFormat()` to use the corresponding default again.

<DynamicSetting language="go" methods="DisplayFormat() DefaultDateDisplayFormat() DefaultDateTimeDisplayFormat() DefaultDateTimeWithSecondsDisplayFormat() DefaultTimeDisplayFormat() DefaultTimeWithSecondsDisplayFormat()" expressions="none" />

### Configuring the first day of the week

The week starts on Monday. Pass `0` or `7` for Sunday, `1` for Monday, through `6` for Saturday:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDatePicker("delivery_date").
	Native(false).
	FirstDayOfWeek(6)
```

You may also use `WeekStartsOnSunday()`, `WeekStartsOnMonday()` or `ResetFirstDayOfWeek()`.

### Focusing a default calendar date

Use `DefaultFocusedDate()` to open an empty calendar on a particular day without selecting it. Use `CloseOnDateSelection(true)` to close the picker as soon as the user chooses a day:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDatePicker("delivery_date").
	Native(false).
	DefaultFocusedDate("2027-01-04").
	CloseOnDateSelection(true)
```

<DynamicSetting language="go" methods="DefaultFocusedDate() CloseOnDateSelection()" expressions="none" />

### Customizing the loading placeholder

Pass trusted HTML to `LoadingPlaceholder()` to show it while the JavaScript picker loads. Use `ExtraTriggerAttributes()` to add attributes to the button that opens it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewDatePicker("delivery_date").
	Native(false).
	LoadingPlaceholder(filament.HTMLString("<span>Loading calendar…</span>")).
	ExtraTriggerAttributes(map[string]string{"data-testid": "delivery-date"})
```

<DynamicSetting language="go" methods="LoadingPlaceholder() ExtraTriggerAttributes()" expressions="none" />

## Suggesting values with a datalist

Only editable native inputs support typing dates and suggesting values. Use `Datalist()` to offer suggestions without restricting what users may type:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTimePicker("opens_at").
	Seconds(false).
	Datalist([]string{"08:00", "09:00", "10:00"})
```

<DynamicSetting language="go" methods="Datalist()" expressions="none" />

## Adding affixes and making the field read-only

A read-only field still submits its value, which users can change with browser tools. You may add text or icons on either side:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewDateTimePicker("confirmed_at").
	PrefixIcon(filament.HeroiconCalendar).
	Suffix("UTC").
	ReadOnly(true)
```

<DynamicSetting language="go" methods="Prefix() Suffix() PrefixIcon() SuffixIcon() PrefixIconColor() SuffixIconColor() ReadOnly()" expressions="browser" />

## Limiting dates and times

`MinDate()` and `MaxDate()` include both limits. Use `DisabledDates()` to exclude individual days. Filament validates all three on the server, even when the native input can't grey out disabled dates:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDatePicker("delivery_date").
	Native(false).
	MinDate("2027-01-01").
	MaxDate("2027-01-31").
	DisabledDates([]string{"2027-01-04", "2027-01-05"})
```

You may also pass a `date.Date` or `time.Time` to `MinDate()` and `MaxDate()`, and a `[]date.Date` or `[]time.Time` to `DisabledDates()`.

<DynamicSetting language="go" methods="MinDate() MaxDate() DisabledDates()" expressions="none" />

For a date and time, Filament converts a `time.Time` or a string with an offset to the field's time zone. A string without an offset, such as `MaxDate("2027-01-31 17:00")`, sets the latest allowed time to 5 PM in the field's time zone.

Date-only limits keep the supplied calendar day. Time-only limits ignore the date and can't cross midnight. With `Seconds(false)`, both limits include the entire minute.

If a zoned limit falls in a repeated hour, only the server enforces that limit. Native inputs can't distinguish the two occurrences.

### Configuring the time input intervals

Use `HoursStep()`, `MinutesStep()` and `SecondsStep()` to set the intervals for the JavaScript picker's individual inputs:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTimePicker("opens_at").
	Native(false).
	Seconds(false).
	MinutesStep(15)
```

A native input uses one interval, starting at the minimum when set. The first interval greater than one wins, checking seconds, minutes, then hours. Use `Step()` to override it in seconds for times and date-times, or days for dates.

<DynamicSetting language="go" methods="HoursStep() MinutesStep() SecondsStep() Step()" expressions="none" />
