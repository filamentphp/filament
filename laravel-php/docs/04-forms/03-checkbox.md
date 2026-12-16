---
title: Checkbox
---

## Introduction

The checkbox allows you to interact with a boolean value. It holds `true` or `false`, starts unchecked, and submits `false` when unchecked:

```php
use Filament\Forms\Components\Checkbox;

Checkbox::make('is_admin');
```

A loaded value checks the box unless it's blank, `false`, `0` or `'0'`, so `1`, `'1'` and `'true'` check it, and `null`, an empty string or an empty array leaves it unchecked. If you save the value with Eloquent, add a `boolean` cast to the model attribute.

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

## Setting a default value

You may check the box by default with the `default()` method:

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

As well as the rules on the [validation](validation) page, a checkbox has rules for whether it must be checked. Because `false` is a value, `required()` accepts an unchecked box.

### Accepted validation

You may require the box to be checked with the `accepted()` method:

```php
use Filament\Forms\Components\Checkbox;

Checkbox::make('terms_of_service')
    ->accepted();
```

You may pass a condition to apply the rule only sometimes:

```php
use Filament\Expression;
use Filament\Forms\Components\Checkbox;

Checkbox::make('terms_of_service')
    ->accepted(Expression::state('is_business')->isTrue());
```

<DynamicSetting language="php" methods="accepted()" expressions="server" />

### Declined validation

You may require the box to be unchecked with the `declined()` method:

```php
use Filament\Forms\Components\Checkbox;

Checkbox::make('is_under_18')
    ->declined();
```

<DynamicSetting language="php" methods="declined()" expressions="server" />

## Allowing one checked item in a repeater

Inside a [repeater](repeater), `fixIndistinctState()` unchecks the box in the other items when the user checks it in one. It also makes the checkbox `distinct()` and `live()`:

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
