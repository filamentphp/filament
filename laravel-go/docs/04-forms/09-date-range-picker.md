---
title: Date range picker
---

## Introduction

Use `forms.NewDateRangePicker()` to select two dates in one calendar:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDateRangePicker("period").
	Default(map[string]string{"start": "2026-10-26", "end": "2026-11-03"})
```

The first date starts a preview. Choose a second date to confirm the range, or press Escape to cancel. Clearing the field submits `null`. Otherwise, the form submits an object with `start` and `end`, including both days.

The range picker always uses the JavaScript calendar. It accepts the [date picker's](date-time-picker) storage and display formats, locale, first day of the week, default focused date and affixes. Use `CloseOnDateSelection(false)` to keep the calendar open after choosing a range.

## Offering presets

Use `Presets(true)` to offer today, yesterday, week to date, the past seven or thirty days, month to date, the previous month and year to date. These use today's date in the user's browser:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDateRangePicker("period").
	Presets(true)
```

To choose which presets appear and in what order, pass a list. For a custom label, supply two ISO dates. Either date may be a callback:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDateRangePicker("period").
	Presets([]forms.DateRangePreset{
		forms.DateRangePresetPastSevenDays,
		forms.DateRangePresetMonthToDate,
		forms.NewDateRangePreset("Autumn sale", "2026-10-26", "2026-11-03"),
	})
```

<DynamicSetting language="go" methods="Presets()" expressions="none" />

## Limiting the range

Use `MinDays()` and `MaxDays()` to limit the length, counting both ends. A range can't include a disabled date, even between the endpoints. These limits also apply to presets and are validated on the server:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewDateRangePicker("stay").
	MinDays(2).
	MaxDays(14).
	MinDate("2027-01-01").
	MaxDate("2027-03-31").
	DisabledDates([]string{"2027-02-14"})
```

<DynamicSetting language="go" methods="MinDays() MaxDays() MinDate() MaxDate() DisabledDates()" expressions="none" />
