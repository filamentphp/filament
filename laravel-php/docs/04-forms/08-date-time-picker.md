---
title: Date-time picker
---

## Introduction

Use `DateTimePicker` to collect a date and time, `DatePicker` for a date, or `TimePicker` for a time:

```php
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TimePicker;

DateTimePicker::make('starts_at');

DatePicker::make('birthday');

TimePicker::make('opens_at');
```

By default, users can type a value or open their browser's picker. To choose two dates together, use a [date range picker](date-range-picker).

## Customizing the storage format

The form submits a string or `null`. The default PHP formats are `Y-m-d H:i:s`, `Y-m-d` and `H:i:s` respectively. Use `format()` to change how the field reads and submits the value:

```php
use Filament\Forms\Components\DatePicker;

DatePicker::make('birthday')
    ->format('d/m/Y');
```

<DynamicSetting language="php" methods="format()" expressions="none" />

## Disabling the seconds input

Use `seconds(false)` to collect hours and minutes. The default storage format also drops the seconds:

```php
use Filament\Forms\Components\TimePicker;

TimePicker::make('opens_at')
    ->seconds(false);
```

On a `DateTimePicker`, use `date(false)` or `time(false)` to hide one part. If a live update adds the date back to a time, Filament uses today in the field's time zone. Adding the time back to a date uses midnight.

<DynamicSetting language="php" methods="date() time() seconds()" expressions="none" />

## Setting the time zone

Use `timezone()` to display a time in another time zone. Filament converts it back to the application's time zone on submission:

```php
use Filament\Forms\Components\DateTimePicker;

DateTimePicker::make('starts_at')
    ->timezone('America/New_York');
```

<DynamicSetting language="php" methods="timezone()" expressions="none" />

Filament rejects times skipped when the clocks move forward. When the clocks move back, a new time uses the earlier occurrence. Leaving an existing date-time unchanged keeps its occurrence. Use a date-time instead of a time alone when the offset depends on the date.

Plain dates keep their calendar day regardless of the field's time zone. If you use `format('U')` to store a Unix timestamp, the date represents midnight in the field's time zone.

## Enabling the JavaScript date picker

Use `native(false)` to show a calendar and time inputs instead of the browser's picker. The calendar uses the application's current locale unless you set `locale()`:

```php
use Filament\Forms\Components\DateTimePicker;

DateTimePicker::make('starts_at')
    ->native(false)
    ->locale('fr');
```

<DynamicSetting language="php" methods="native() locale()" expressions="none" />

### Customizing the display format

Use `displayFormat()` to change how the JavaScript picker shows the value without changing what the form submits. Filament requests the formatted text from the server after an edit. The browser controls the display format of native inputs.

On [direct forms](../panels/pages#submitting-a-form-directly), edits stay in the browser. The JavaScript picker shows the ISO value until the server renders the form again.

```php
use Filament\Forms\Components\DateTimePicker;

DateTimePicker::make('starts_at')
    ->native(false)
    ->displayFormat('j F Y H:i');
```

You may set defaults for each combination using `defaultDateDisplayFormat()`, `defaultDateTimeDisplayFormat()`, `defaultDateTimeWithSecondsDisplayFormat()`, `defaultTimeDisplayFormat()` and `defaultTimeWithSecondsDisplayFormat()`. Pass `null` to `displayFormat()` to use the corresponding default again.

<DynamicSetting language="php" methods="displayFormat() defaultDateDisplayFormat() defaultDateTimeDisplayFormat() defaultDateTimeWithSecondsDisplayFormat() defaultTimeDisplayFormat() defaultTimeWithSecondsDisplayFormat()" expressions="none" />

### Configuring the first day of the week

The week starts on Monday. Pass `0` or `7` for Sunday, `1` for Monday, through `6` for Saturday:

```php
use Filament\Forms\Components\DatePicker;

DatePicker::make('delivery_date')
    ->native(false)
    ->firstDayOfWeek(6);
```

You may also use `weekStartsOnSunday()`, `weekStartsOnMonday()` or `resetFirstDayOfWeek()`.

### Focusing a default calendar date

Use `defaultFocusedDate()` to open an empty calendar on a particular day without selecting it. Use `closeOnDateSelection()` to close the picker as soon as the user chooses a day:

```php
use Filament\Forms\Components\DatePicker;

DatePicker::make('delivery_date')
    ->native(false)
    ->defaultFocusedDate('2027-01-04')
    ->closeOnDateSelection();
```

<DynamicSetting language="php" methods="defaultFocusedDate() closeOnDateSelection()" expressions="none" />

### Customizing the loading placeholder

Pass a view or trusted HTML to `loadingPlaceholder()` to show it while the JavaScript picker loads. Use `extraTriggerAttributes()` to add attributes to the button that opens it:

```php
use Filament\Forms\Components\DatePicker;
use Illuminate\Support\HtmlString;

DatePicker::make('delivery_date')
    ->native(false)
    ->loadingPlaceholder(new HtmlString('<span>Loading calendar…</span>'))
    ->extraTriggerAttributes(['data-testid' => 'delivery-date']);
```

<DynamicSetting language="php" methods="loadingPlaceholder() extraTriggerAttributes()" expressions="none" />

## Suggesting values with a datalist

Only editable native inputs support typing dates and suggesting values. Use `datalist()` to offer suggestions without restricting what users may type:

```php
use Filament\Forms\Components\TimePicker;

TimePicker::make('opens_at')
    ->seconds(false)
    ->datalist(['08:00', '09:00', '10:00']);
```

<DynamicSetting language="php" methods="datalist()" expressions="none" />

## Adding affixes and making the field read-only

A read-only field still submits its value, which users can change with browser tools. You may add text or icons on either side:

```php
use Filament\Forms\Components\DateTimePicker;

DateTimePicker::make('confirmed_at')
    ->timezone('UTC')
    ->prefixIcon('heroicon-m-calendar')
    ->suffix('UTC')
    ->readOnly();
```

<DynamicSetting language="php" methods="prefix() suffix() prefixIcon() suffixIcon() prefixIconColor() suffixIconColor() readOnly()" expressions="browser" />

## Limiting dates and times

`minDate()` and `maxDate()` include both limits. Use `disabledDates()` to exclude individual days. Filament validates all three on the server, even when the native input can't grey out disabled dates:

```php
use Filament\Forms\Components\DatePicker;

DatePicker::make('delivery_date')
    ->native(false)
    ->minDate('2027-01-01')
    ->maxDate('2027-01-31')
    ->disabledDates(['2027-01-04', '2027-01-05']);
```

<DynamicSetting language="php" methods="minDate() maxDate() disabledDates()" expressions="none" />

For a date and time, Filament converts a `DateTimeInterface` or a string with an offset to the field's time zone. For example, `maxDate(static fn () => now())` sets the latest allowed time to the current instant, while `maxDate('2027-01-31 17:00')` sets it to 5 PM in the field's time zone.

Date-only limits keep the supplied calendar day. Time-only limits ignore the date and can't cross midnight. With `seconds(false)`, both limits include the entire minute.

If a zoned limit falls in a repeated hour, only the server enforces that limit. Native inputs can't distinguish the two occurrences.

### Configuring the time input intervals

Use `hoursStep()`, `minutesStep()` and `secondsStep()` to set the intervals for the JavaScript picker's individual inputs:

```php
use Filament\Forms\Components\TimePicker;

TimePicker::make('opens_at')
    ->native(false)
    ->seconds(false)
    ->minutesStep(15);
```

A native input uses one interval, starting at the minimum when set. The first interval greater than one wins, checking seconds, minutes, then hours. Use `step()` to override it in seconds for times and date-times, or days for dates.

<DynamicSetting language="php" methods="hoursStep() minutesStep() secondsStep() step()" expressions="none" />
