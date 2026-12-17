---
title: Checkbox
---

## Introduction

A checkbox starts unchecked. It submits `true` when checked and `false` when unchecked:

```php
use Filament\Forms\Components\Checkbox;

Checkbox::make('is_admin');
```

When filling the form, blank values, `false`, `0` and `'0'` leave the box unchecked. Other values, including the string `'false'`, check it.

If you save the value with Eloquent, add a [`boolean` cast](https://laravel.com/docs/eloquent-mutators#attribute-casting) to the model attribute.

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

## Setting a default value

You may check the box with `default(true)` when the form has no value for the field:

```php
use Filament\Forms\Components\Checkbox;

Checkbox::make('is_subscribed')
    ->default(true);
```

<DynamicSetting language="php" methods="default()" expressions="server" />

## Positioning the label above

By default, the label sits beside the box. You may place it above the box with `inline(false)`:

```php
use Filament\Forms\Components\Checkbox;

Checkbox::make('is_admin')
    ->inline(false);
```

[`inlineLabel()`](overview#displaying-a-fields-label-inline) takes precedence over `inline()`.

<DynamicSetting language="php" methods="inline()" expressions="browser" />

## Checkbox validation

An unchecked box has a value, `false`, so [`required()`](validation) accepts it. Use `accepted()` to require `true` or `declined()` to require `false`.

### Accepted validation

You may require the box to be checked with the `accepted()` method:

```php
use Filament\Forms\Components\Checkbox;

Checkbox::make('terms_of_service')
    ->accepted();
```

You may pass a condition to apply the rule only to business accounts:

```php
use Filament\Expression;
use Filament\Forms\Components\Checkbox;

Checkbox::make('terms_of_service')
    ->accepted(Expression::state('is_business')->isTrue());
```

<DynamicSetting language="php" methods="accepted()" expressions="server" />

### Declined validation

You may require the box to be unchecked with `declined()`. Like `accepted()`, it takes an optional condition:

```php
use Filament\Forms\Components\Checkbox;

Checkbox::make('is_under_18')
    ->declined();
```

<DynamicSetting language="php" methods="declined()" expressions="server" />

## Allowing one checked item in a repeater

Inside a [repeater](repeater), `fixIndistinctState()` unchecks the box in the other items when the user checks it in one. It also makes the checkbox [`distinct()`](repeater#distinct-state-validation) and `live()`:

```php
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        Checkbox::make('is_owner')
            ->fixIndistinctState(),
    ]);
```

<DynamicSetting language="php" methods="fixIndistinctState()" expressions="none" />
