---
title: Date range picker
---

## Introduction

Use `DateRangePicker` to select two dates in one calendar:

```php
use Filament\Forms\Components\DateRangePicker;

DateRangePicker::make('period')
    ->default(['start' => '2026-10-26', 'end' => '2026-11-03']);
```

The first date starts a preview. Choose a second date to confirm the range, or press Escape to cancel. Clearing the field submits `null`. Otherwise, the form submits an array with `start` and `end`, including both days.

The range picker always uses the JavaScript calendar. It accepts the [date picker's](date-time-picker) storage and display formats, locale, first day of the week, default focused date and affixes. Use `closeOnDateSelection(false)` to keep the calendar open after choosing a range.

## Offering presets

Use `presets()` to offer today, yesterday, week to date, the past seven or thirty days, month to date, the previous month and year to date. These use today's date in the user's browser:

```php
use Filament\Forms\Components\DateRangePicker;

DateRangePicker::make('period')
    ->presets();
```

To choose which presets appear and in what order, pass a list. For a custom label, supply a pair of ISO dates or a closure returning the pair:

```php
use Filament\Forms\Components\DateRangePicker;
use Filament\Forms\Enums\DateRangePreset;

DateRangePicker::make('period')
    ->presets([
        DateRangePreset::PastSevenDays,
        DateRangePreset::MonthToDate,
        'Autumn sale' => ['2026-10-26', '2026-11-03'],
    ]);
```

<DynamicSetting language="php" methods="presets()" expressions="none" />

## Limiting the range

Use `minDays()` and `maxDays()` to limit the length, counting both ends. A range can't include a disabled date, even between the endpoints. These limits also apply to presets and are validated on the server:

```php
use Filament\Forms\Components\DateRangePicker;

DateRangePicker::make('stay')
    ->minDays(2)
    ->maxDays(14)
    ->minDate('2027-01-01')
    ->maxDate('2027-03-31')
    ->disabledDates(['2027-02-14']);
```

<DynamicSetting language="php" methods="minDays() maxDays() minDate() maxDate() disabledDates()" expressions="none" />
