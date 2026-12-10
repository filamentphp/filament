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

`inputType()` accepts `text`, `email`, `password`, `tel` or `url`. The `email()`, `password()`, `tel()` and `url()` shortcuts select the same types. Email and HTTP/HTTPS URLs use Laravel's native validation rules. Phone numbers use the same format check as the Laravel Rust and Laravel Go implementations: leading `+` characters, an optional bracket around the first group of one to four digits, then digits, whitespace, `-`, `.` or `/`. For example, use `+44 20 1234-5678` or `(020) 1234-5678`; brackets after the first digit group, as in `+44 (20) 1234-5678`, do not pass this format check. This checks syntax, not whether the number exists.

```php
use Filament\Forms\Components\TextInput;

TextInput::make('support_email')
    ->email();
```

<DynamicSetting language="php" methods="inputType()" expressions="browser" />

The `email()`, `password()`, `tel()` and `url()` shortcuts take no arguments. Configure a dynamic type with `inputType()` instead.

### Hiding what the user types

`password()` masks text on screen. `revealable()` adds a button to show or hide it. Neither protects a value sent to the browser: leave existing passwords out of the fill and hash new ones in your submit handler or with the field's `submitUsing()`.

<DynamicSetting language="php" methods="revealable()" expressions="browser" />

## Setting the default value

Use `default('Acme Studio')` when the form's fill has no value for the field. An explicit `null` in the fill replaces the default. A newly introduced field, such as one in a new repeater item, also uses its default.

<DynamicSetting language="php" methods="default()" expressions="server" />

Defaults read earlier fields as already filled; they do not keep replacing the user's edits.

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

`maxLength(255)` limits typing and validates the number of characters using Laravel's native rule. Passing `0` removes the limit. Required values cannot be empty or whitespace-only, and all submitted text input values must be strings or `null`; browser numbers are not silently converted before validation.

<DynamicSetting language="php" methods="maxLength()" expressions="browser" />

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
