---
title: Text input
---

## Introduction

A text input holds a string and submits `null` when empty:

```php
use Filament\Laravel\Forms\TextInput;

TextInput::make('site_name')
    ->required()
    ->default('Acme Studio');
```

See [forms](01-overview.md) for filling, submitting, visibility, labels and callbacks. Each setting below accepts a fixed value, a callback with injected arguments, or an [expression](../03-schemas/02-expressions.md), except the input-type shortcuts.

## Setting the input type

`inputType()` accepts `text`, `email`, `password`, `tel` or `url`. The `email()`, `password()`, `tel()` and `url()` shortcuts select the same types. Email and HTTP/HTTPS URLs use Laravel's native validation rules. Phone numbers use the same format check as the Laravel Rust and Laravel Go implementations: leading `+` characters, an optional bracket around the first group of one to four digits, then digits, whitespace, `-`, `.` or `/`. For example, use `+44 20 1234-5678` or `(020) 1234-5678`; brackets after the first digit group, as in `+44 (20) 1234-5678`, do not pass this format check. This checks syntax, not whether the number exists.

```php
use Filament\Laravel\Forms\TextInput;

TextInput::make('support_email')
    ->email();
```

### Hiding what the user types

`password()` masks text on screen. `revealable()` adds a button to show or hide it. Neither protects a value sent to the browser: leave existing passwords out of the fill and hash new ones in your submit handler or with the field's `submitUsing()`.

## Setting a placeholder

`placeholder('Acme Studio')` shows text while the input is empty. Empty text or `null` removes it.

## Adding affix text aside the field

`prefix()` and `suffix()` display text before and after the input, without adding it to the value:

```php
use Filament\Laravel\Forms\TextInput;

TextInput::make('domain')
    ->prefix('https://')
    ->suffix('.example.com');
```

## Limiting the length of the text

`maxLength(255)` limits typing and validates the number of characters using Laravel's native rule. Passing `0` removes the limit. Required values cannot be empty or whitespace-only, and all submitted text input values must be strings or `null`; browser numbers are not silently converted before validation.
