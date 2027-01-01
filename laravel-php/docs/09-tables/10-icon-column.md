---
title: Icon column
---

## Introduction

Icon columns render an [icon](../../../ui/docs/10-icons.md) representing the state of the column:

```php
use Filament\Heroicon;
use Filament\Tables\Columns\IconColumn;

IconColumn::make('status')
    ->icon(static fn (string $state): Heroicon => match ($state) {
        'reviewing' => Heroicon::OutlinedClock,
        'published' => Heroicon::OutlinedCheckCircle,
        default => Heroicon::OutlinedPencil,
    });
```

A value without an icon displays nothing. Screen readers read the icon's [tooltip](#adding-a-tooltip) if you set one. Otherwise, they read the localized “Yes” or “No” for a boolean, the enum label or the value itself.

<DynamicSetting language="php" methods="icon()" expressions="server" />

Use `IconColumn::fromAttribute(TaskAttribute::Status)` to build a column from a [record attribute](../resources/attributes#building-components-from-attributes). An [enum](../resources/enums#displaying-enum-values) can supply the icon and color. Override either with `icon()` or `color()`, or pass `false` to ignore that enum setting.

## Customizing the color

Icons are gray by default. You may change the [color](../schemas/primes#coloring-text) using `color()`:

```php
use Filament\Tables\Columns\IconColumn;

IconColumn::make('status')
    ->color(static fn (string $state): string => match ($state) {
        'draft' => 'info',
        'reviewing' => 'warning',
        'published' => 'success',
        default => 'gray',
    });
```

<DynamicSetting language="php" methods="color()" expressions="server" />

## Customizing the size

The default size is `IconSize::Large`. You may also use `ExtraSmall`, `Small`, `Medium`, `ExtraLarge` or `TwoExtraLarge`:

```php
use Filament\IconSize;
use Filament\Tables\Columns\IconColumn;

IconColumn::make('status')
    ->size(IconSize::Medium);
```

<DynamicSetting language="php" methods="size()" expressions="server" />

## Handling booleans

Use `boolean()` to display a green check for true and a red cross for false:

```php
use Filament\Tables\Columns\IconColumn;

IconColumn::make('is_featured')
    ->boolean();
```

A `true` or `false` value, such as an attribute cast to `bool`, displays the check or cross without `boolean()`. Other values, such as the integers `1` and `0`, need `boolean()`. Use `boolean(false)` to turn this off.

An empty value uses the [default or placeholder](text-column#setting-a-default-value). `false`, `0` and `'0'` display the cross.

<DynamicSetting language="php" methods="boolean()" expressions="server" />

### Customizing the boolean icons

Use `trueIcon()` and `falseIcon()` to change the icon for each state. These methods enable boolean mode and apply when neither `icon()` nor the enum supplies an icon:

```php
use Filament\Heroicon;
use Filament\Tables\Columns\IconColumn;

IconColumn::make('is_featured')
    ->trueIcon(Heroicon::OutlinedCheckBadge)
    ->falseIcon(Heroicon::OutlinedXMark);
```

Pass `false` to `trueIcon()` or `falseIcon()` to hide that icon.

<DynamicSetting language="php" methods="trueIcon() falseIcon()" expressions="server" />

### Customizing the boolean colors

Use `trueColor()` and `falseColor()` to change the default `success` and `danger` colors. These methods enable boolean mode and apply when neither `color()` nor the enum supplies a color:

```php
use Filament\Tables\Columns\IconColumn;

IconColumn::make('is_featured')
    ->trueColor('info')
    ->falseColor('gray');
```

You may set both with `true()` and `false()`, such as `->false(Heroicon::OutlinedClock, 'warning')`.

<DynamicSetting language="php" methods="trueColor() falseColor()" expressions="server" />

## Adding a tooltip

Use `tooltip()` to show text on hover and keyboard focus. Screen readers read it in place of the icon's value:

```php
use Filament\Tables\Columns\IconColumn;

IconColumn::make('is_verified')
    ->tooltip(static fn (bool $state): string => $state ? 'Verified' : 'Awaiting verification');
```

A cell with its own [URL or action](overview#making-cells-clickable) doesn't show the tooltip, but screen readers still read it as the cell's name.

<DynamicSetting language="php" methods="tooltip()" expressions="server" />

## Wrapping multiple icons

A list of values, such as a relationship's values or an attribute cast to an array, displays one icon for each nonblank value. `icon()`, `color()`, `size()`, `tooltip()` and `boolean()` callbacks run once for each value and receive it as `$state`. Use `wrap()` to let the icons wrap when they don't fit on one line, or `listWithLineBreaks()` to put each on its own line:

```php
use Filament\Tables\Columns\IconColumn;

IconColumn::make('checks')
    ->wrap();
```

The column label affects the width available for wrapping, so a shorter label wraps more tightly.

<DynamicSetting language="php" methods="wrap() listWithLineBreaks()" expressions="server" />
