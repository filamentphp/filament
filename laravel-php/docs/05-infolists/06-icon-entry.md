---
title: Icon entry
---

## Introduction

An icon entry displays a read-only value as an [icon](../../../ui/docs/10-icons.md). Use `icon()` to choose an icon for each status:

```php
use Filament\Heroicon;
use Filament\Infolists\Components\IconEntry;

IconEntry::make('status')
    ->icon(static fn (string $state): Heroicon => match ($state) {
        'shipped' => Heroicon::Truck,
        'delivered' => Heroicon::CheckBadge,
        default => Heroicon::Clock,
    });
```

Screen readers use the icon's `tooltip()` if you set one. Otherwise, they read the localized “Yes” or “No” for a boolean, the enum label or the value itself.

<DynamicSetting language="php" methods="icon()" expressions="browser" />

Use `IconEntry::fromAttribute(OrderAttribute::Status)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes). An [enum](../resources/enums#displaying-enum-values) can supply the icon and color. Override either with `icon()` or `color()`, or pass `false` to ignore that enum setting.

## Customizing the color

Icons are gray by default. You may change the [color](../schemas/primes#coloring-text) using `color()`:

```php
use Filament\Heroicon;
use Filament\Infolists\Components\IconEntry;

IconEntry::make('priority')
    ->icon(Heroicon::Flag)
    ->color(static fn (string $state): string => $state === 'urgent' ? 'danger' : 'info');
```

<DynamicSetting language="php" methods="color()" expressions="browser" />

## Customizing the size

The default size is `IconSize::Large`. You may also use `ExtraSmall`, `Small`, `Medium`, `ExtraLarge` or `TwoExtraLarge`:

```php
use Filament\Heroicon;
use Filament\IconSize;
use Filament\Infolists\Components\IconEntry;

IconEntry::make('priority')
    ->icon(Heroicon::Flag)
    ->size(IconSize::Small);
```

<DynamicSetting language="php" methods="size()" expressions="browser" />

## Handling booleans

Use `boolean()` to display a green check for true and a red cross for false:

```php
use Filament\Infolists\Components\IconEntry;

IconEntry::make('is_paid')
    ->boolean();
```

Filament detects a boolean cast on the current Eloquent model and a boolean property on a record when using `fromAttribute()`. Use `boolean(false)` to turn this off. For an array subject, call `boolean()` explicitly.

An empty value uses the [default or placeholder](overview#setting-defaults-and-placeholders). `false`, `0` and `'0'` display the false icon.

<DynamicSetting language="php" methods="boolean()" expressions="browser" />

### Customizing the boolean icons

Use `trueIcon()` and `falseIcon()` to change the icons for each state. These methods enable boolean mode and apply when neither `icon()` nor the enum supplies an icon:

```php
use Filament\Heroicon;
use Filament\Infolists\Components\IconEntry;

IconEntry::make('is_paid')
    ->trueIcon(Heroicon::CheckBadge)
    ->falseIcon(Heroicon::Clock);
```

Pass `false` to `trueIcon()` or `falseIcon()` to hide that icon.

<DynamicSetting language="php" methods="trueIcon() falseIcon()" expressions="browser" />

### Customizing the boolean colors

Use `trueColor()` and `falseColor()` to change the default `success` and `danger` colors. These methods enable boolean mode and apply when neither `color()` nor the enum supplies a color:

```php
use Filament\Infolists\Components\IconEntry;

IconEntry::make('is_paid')
    ->trueColor('info')
    ->falseColor('warning');
```

<DynamicSetting language="php" methods="trueColor() falseColor()" expressions="browser" />

You may set the icon and color together with `true()` and `false()`. Each call resets any omitted setting to its default:

```php
use Filament\Heroicon;
use Filament\Infolists\Components\IconEntry;

IconEntry::make('is_paid')
    ->true(Heroicon::CheckBadge, 'info')
    ->false(Heroicon::Clock, 'warning');
```

## Listing multiple values

An array or collection of values displays one icon per nonblank item. Icons wrap by default. Use `wrap(false)` to keep them on one line or `listWithLineBreaks()` to put each on its own line:

```php
use Filament\Infolists\Components\IconEntry;

IconEntry::make('checks')
    ->state([true, false, true])
    ->boolean()
    ->tooltip(static fn (bool $state): string => $state ? 'Passed' : 'Failed')
    ->listWithLineBreaks();
```

For a list, Filament resolves each icon's settings, tooltip and URL on the server with the item as `$state`. To access a related record as `$subject` and its owner as `$parentSubject`, put the icon entry inside a [repeatable entry](repeatable-entry).

<DynamicSetting language="php" methods="wrap() listWithLineBreaks()" expressions="browser" />
