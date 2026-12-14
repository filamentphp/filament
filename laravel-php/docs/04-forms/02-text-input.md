---
title: Text input
---

## Introduction

A text input holds a string and submits `null` when empty:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('site_name')
    ->required()
    ->default('Acme Studio');
```

See [forms](01-overview.md) for filling, submitting, visibility, labels and callbacks.

## Setting the input type

`inputType()` accepts `text`, `email`, `password`, `tel`, `url`, `numeric` or `integer`. Use `email()`, `password()`, `tel()` or `url()` for a fixed type, or the [number methods](#accepting-numbers) for numeric values. Email and HTTP/HTTPS URLs use Laravel's native validation rules:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('support_email')
    ->email();
```

<DynamicSetting language="php" methods="inputType()" expressions="browser" />

Switching between text and numbers converts the existing value. Invalid decimal text stays editable, and dynamic types must settle after conversion.

The `email()`, `password()`, `tel()` and `url()` shortcuts take no arguments. Configure a dynamic type with `inputType()` instead.

Phone validation accepts leading `+` characters, an optional pair of brackets around the first group of one to four digits, then digits, whitespace, `-`, `.` or `/`. For example, `+44 20 1234-5678` and `(020) 1234-5678` pass, but `+44 (20) 1234-5678` does not. This checks syntax, not whether the number exists.

### Hiding what the user types

`password()` masks text on screen. `revealable()` adds a button to show or hide it. Neither protects a value sent to the browser: leave existing passwords out of the fill and hash new ones in your submit handler or with the field's `submitUsing()`.

<DynamicSetting language="php" methods="revealable()" expressions="browser" />

## Copying the input value

Use `copyable()` to show a copy button. Copying requires a secure context, such as HTTPS, a user gesture and browser Clipboard API support. Enable it only for values the user may copy. The button copies the displayed text, including unsaved edits, without the prefix or suffix. Disabled inputs cannot be copied. Users must first reveal a password using the toggle enabled by `revealable()`.

```php
use Filament\Forms\Components\TextInput;

TextInput::make('reference')
    ->copyable(copyMessage: 'Reference copied', copyMessageDuration: 3000);
```

Copying is off by default. The success message defaults to `Copied!` and remains visible for `2000` milliseconds. It is announced politely to assistive technology. If copying is unavailable or fails, the field shows guidance to copy manually; it does not report success. Copying does not call a server action, retrieve another value or send a notification.

<DynamicSetting language="php" methods="copyable()" expressions="browser" />

Each argument (`condition`, `copyMessage` and `copyMessageDuration`) accepts a fixed value, contextual callback or expression. Each `copyable()` call replaces all three settings, including omitted defaults: `copyable(false)` disables copying and resets the message and duration; a later `copyable()` enables it with the defaults. Replaced callbacks do not run.

## Setting the default value

Use `default('Acme Studio')` when the form's fill has no value for the field, such as in a new repeater item. On an [Eloquent edit form](08-persistence.md#mapping-allowed-attributes), the stored attribute takes precedence over the default, even if it's `null` or the input appears later.

<DynamicSetting language="php" methods="default()" expressions="server" />

Defaults read earlier fields as already filled; they do not keep replacing the user's edits.

## Accepting numbers

`numeric()` accepts only numbers and `integer()` only whole numbers. The input then holds a number instead of text, with buttons and arrow keys that step it up and down:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('quantity')
    ->integer()
    ->minValue(1)
    ->maxValue(100);
```

A numeric input submits its number as decimal text, such as `'19.99'`. Store it in a `decimal` column or pass it to a decimal library. An integer input submits an `int`. Either submits `null` when empty. A filled number or decimal text, such as `'19.90'`, becomes the number the input holds; other values stay as they are and fail validation.

The browser holds the value as a JavaScript number. Filament rejects a numeric value whose shortest decimal representation has more than 15 significant digits and an integer beyond ±9007199254740991. Conversion to a number happens before validation, so filled or typed decimal text can already have rounded. Do not use a numeric input when you need to preserve arbitrary-precision decimal text. A numeric value submits as the shortest text that reads back as its number, so `19.90` submits `'19.9'`.

These checks use Laravel's translated `numeric`, `integer`, `between`, `min`, `max` and `multiple_of` messages, and [`validationMessages()`](01-overview.md#adding-validation-rules) replaces them by those rule names. Two messages are in English only: `significant_digits` for too many digits, with `:max`, and the step message when `minValue()` isn't 0, "The :attribute field must be :min plus a multiple of :value.", which `multiple_of` replaces too.

### Setting the minimum and maximum value

`minValue()` and `maxValue()` set the lowest and highest number the input accepts. The step buttons stop at them, a typed number outside them moves to the nearest one when the user leaves the input, and Filament validates them on submit. `null` removes a limit.

<DynamicSetting language="php" methods="minValue() maxValue()" expressions="browser" />

### Setting the step

The input steps by `1` until you set another step with `step()`. The value must land on a step, counted from `minValue()`, or from 0 without one, so a numeric input accepts only whole numbers until you set a smaller step:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('price')
    ->numeric()
    ->minValue(0)
    ->step(0.01);
```

A typed number snaps to the nearest step when the user leaves the input. A step that isn't positive counts as `1`.

<DynamicSetting language="php" methods="step()" expressions="browser" />

## Setting a placeholder

`placeholder('Acme Studio')` shows text while the input is empty. Empty text or `null` removes it.

<DynamicSetting language="php" methods="placeholder()" expressions="browser" />

## Adding affix text aside the field

`prefix()` and `suffix()` display text before and after the input, without adding it to the value:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('domain')
    ->prefix('https://')
    ->suffix('.example.com');
```

<DynamicSetting language="php" methods="prefix() suffix()" expressions="browser" />

## Limiting the length of the text

`maxLength(255)` limits typing and validates the number of characters using Laravel's native rule. Passing `0` removes the limit. Required values cannot be empty or whitespace-only, and submitted text input values must be strings or `null`, or numbers for a [numeric or integer input](#accepting-numbers); values are not silently converted before validation.

<DynamicSetting language="php" methods="maxLength()" expressions="browser" />

### Requiring a minimum length

You may require a filled value to have at least a number of characters using the `minLength()` method. Filament validates it when the form submits:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('password')
    ->password()
    ->minLength(8);
```

Filament counts characters, not bytes. An empty value passes unless the field is required. Passing `0` removes the minimum, and numeric and integer inputs ignore it.

<DynamicSetting language="php" methods="minLength()" expressions="browser" />

### Requiring an exact length

You may require an exact number of characters using the `length()` method, which sets both the minimum and the maximum:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('pin')
    ->length(4);
```

<DynamicSetting language="php" methods="length()" expressions="browser" />

## Suggesting values with a datalist

`datalist()` suggests values as the user types, such as manufacturers or recently used tags. An empty array or `null` suggests nothing:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('manufacturer')
    ->datalist(['BMW', 'Ford', 'Mercedes-Benz', 'Toyota']);
```

<DynamicSetting language="php" methods="datalist()" expressions="browser" />

Suggestions don't limit the value: the user can still type anything, and Filament doesn't validate the value against them. Use a [select](03-select.md) if the value must be one of a list.

The whole list is sent to the browser, so only include values the user may see, and keep it short.

Browsers decide how suggestions look and which of them match what the user has typed, so they differ between browsers and devices. Password inputs show no suggestions. The list doesn't zoom with the page or follow high-contrast mode, and some screen reader and browser pairs, such as NVDA with Firefox, don't announce it, so don't rely on suggestions to tell users what to type: use a placeholder or helper text for that.
