---
title: Color column
---

## Introduction

The color column shows a swatch for a CSS color, typically entered using a color picker, such as a HEX, RGB, HSL or OKLCH value:

```php
use Filament\Tables\Columns\ColorColumn;

ColorColumn::make('color');
```

The browser paints only literal CSS colors. Any other value leaves its swatch empty. Screen readers announce each swatch's color.

Use `ColorColumn::fromAttribute(LabelAttribute::Color)` to build the column from a [record attribute](../resources/attributes#building-components-from-attributes).

## Displaying several colors

A color column displays a list as a row of swatches. A blank item keeps its place as an empty swatch:

```php
use Filament\Tables\Columns\ColorColumn;

ColorColumn::make('palette');
```

Callbacks such as `tooltip()` and `copyable()` run once for each color and receive it as `$state`.

You may split a text value into several colors using `separator()`:

```php
use Filament\Tables\Columns\ColorColumn;

ColorColumn::make('palette')
    ->separator(',');
```

<DynamicSetting language="php" methods="separator()" expressions="none" />

### Wrapping multiple color blocks

Swatches stay on one line by default. Use `wrap()` to let them wrap when they don't fit:

```php
use Filament\Tables\Columns\ColorColumn;

ColorColumn::make('palette')
    ->wrap();
```

The column's label affects how wide it is, so you may need a shorter or hidden label to wrap more tightly.

<DynamicSetting language="php" methods="wrap()" expressions="server" />

## Setting a default value

Use `default()` to display a color when the record's value is `null`, blank text or an empty list:

```php
use Filament\Tables\Columns\ColorColumn;

ColorColumn::make('color')
    ->default('#6b7280');
```

<DynamicSetting language="php" methods="default()" expressions="none" />

## Displaying a placeholder

Use `placeholder()` to display muted text in an empty cell, and `emptyTooltip()` to explain the placeholder on hover and keyboard focus:

```php
use Filament\Tables\Columns\ColorColumn;

ColorColumn::make('accent')
    ->placeholder('No accent')
    ->emptyTooltip('Choose an accent on the edit page');
```

<DynamicSetting language="php" methods="placeholder() emptyTooltip()" expressions="server" />

## Adding a tooltip

Use `tooltip()` to describe each swatch on hover and keyboard focus:

```php
use Filament\Tables\Columns\ColorColumn;

ColorColumn::make('color')
    ->tooltip(static fn (string $state): string => "Brand color {$state}");
```

<DynamicSetting language="php" methods="tooltip()" expressions="server" />

## Allowing the color to be copied to the clipboard

Use `copyable()` to let the user click a swatch to copy its value to the clipboard. You may customize the confirmation message using `copyMessage()`:

```php
use Filament\Tables\Columns\ColorColumn;

ColorColumn::make('color')
    ->copyable()
    ->copyMessage('Color copied');
```

Copying doesn't open the record. A [clickable cell](overview#making-cells-clickable) opens its URL or runs its action instead of copying. `copyableState()` changes the copied text. Copying needs a secure (HTTPS) connection.

<DynamicSetting language="php" methods="copyable() copyMessage()" expressions="server" />

<DynamicSetting language="php" methods="copyableState()" expressions="none" />
