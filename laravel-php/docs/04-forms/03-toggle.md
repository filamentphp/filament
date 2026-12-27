---
title: Toggle
---

## Introduction

A toggle is an on/off switch for a boolean value. It starts off, and submits `true` when on and `false` when off:

```php
use Filament\Forms\Components\Toggle;

Toggle::make('is_admin');
```

When filling the form, blank values, `false`, `0` and `'0'` leave the toggle off. Other values, including the string `'false'`, turn it on.

If you save the value with Eloquent, add a [`boolean` cast](https://laravel.com/docs/eloquent-mutators#attribute-casting) to the model attribute.

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

## Setting a default value

You may turn the toggle on with `default(true)` when the form has no value for the field:

```php
use Filament\Forms\Components\Toggle;

Toggle::make('is_subscribed')
    ->default(true);
```

<DynamicSetting language="php" methods="default()" expressions="server" />

## Adding icons to the toggle button

You may show an icon in the switch while it's on with `onIcon()`, and while it's off with `offIcon()`:

```php
use Filament\Forms\Components\Toggle;
use Filament\Heroicon;

Toggle::make('is_admin')
    ->onIcon(Heroicon::Bolt)
    ->offIcon(Heroicon::User);
```

<DynamicSetting language="php" methods="onIcon() offIcon()" expressions="browser" />

The icons are decorative. The switch's position shows whether it's on, and screen readers announce it.

## Customizing the color of the toggle button

The switch is `primary` while on and a light neutral while off. You may change the colors with `onColor()` and `offColor()`. Setting `offColor('gray')` gives the off switch a darker gray than the default:

```php
use Filament\Forms\Components\Toggle;

Toggle::make('is_admin')
    ->onColor('success')
    ->offColor('danger');
```

<DynamicSetting language="php" methods="onColor() offColor()" expressions="browser" />

## Positioning the label above

By default, the label sits beside the switch. You may place it above the switch with `inline(false)`:

```php
use Filament\Forms\Components\Toggle;

Toggle::make('is_admin')
    ->inline(false);
```

[`inlineLabel()`](overview#displaying-a-fields-label-inline) takes precedence over `inline()`.

<DynamicSetting language="php" methods="inline()" expressions="browser" />

## Toggle validation

A toggle that's off has a value, `false`, so [`required()`](validation) accepts it. Use `accepted()` to require `true` or `declined()` to require `false`.

### Accepted validation

You may require the toggle to be on with the `accepted()` method:

```php
use Filament\Forms\Components\Toggle;

Toggle::make('terms_of_service')
    ->accepted();
```

You may pass a condition to apply the rule only to business accounts:

```php
use Filament\Expression;
use Filament\Forms\Components\Toggle;

Toggle::make('terms_of_service')
    ->accepted(Expression::state('is_business')->isTrue());
```

<DynamicSetting language="php" methods="accepted()" expressions="server" />

### Declined validation

You may require the toggle to be off with `declined()`. Like `accepted()`, it takes an optional condition:

```php
use Filament\Forms\Components\Toggle;

Toggle::make('is_under_18')
    ->declined();
```

<DynamicSetting language="php" methods="declined()" expressions="server" />

## Allowing one toggle on in a repeater

Inside a [repeater](repeater), `fixIndistinctState()` turns the toggle off in the other items when the user turns it on in one. It also makes the toggle [`distinct()`](repeater#distinct-state-validation) and `live()`:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Toggle;

Repeater::make('members')
    ->schema([
        Toggle::make('is_owner')
            ->fixIndistinctState(),
    ]);
```

<DynamicSetting language="php" methods="fixIndistinctState()" expressions="none" />
