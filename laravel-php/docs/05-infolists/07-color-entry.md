---
title: Color entry
---

## Introduction

A color entry displays a read-only swatch. Use a HEX, HSL, RGB or RGBA value, such as `#6366f1`, `hsl(210 50% 40%)`, `rgb(16, 185, 129)` or `rgba(245, 158, 11, 0.8)`:

```php
use Filament\Infolists\Components\ColorEntry;

ColorEntry::make('brand_color')
    ->label('Brand color')
    ->default('#6366f1');
```

Filament checks the color before painting the swatch. Screen readers announce the color, with the swatch's `tooltip()` as its description. An unsafe value leaves the swatch unpainted, and the tooltip names it instead. Use `placeholder()` for a missing value when you don't want a default color.

Use `ColorEntry::fromAttribute(BrandAttribute::Color)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes).

## Allowing the color to be copied to the clipboard

Use `copyable()` to let users copy the original value by clicking the swatch or pressing Enter or Space. Customize the confirmation with `copyMessage()`:

```php
use Filament\Infolists\Components\ColorEntry;

ColorEntry::make('brand_color')
    ->copyable()
    ->copyMessage('Brand color copied');
```

Copying requires a secure connection (HTTPS). If copying fails, Filament shows and announces an error.

Screen readers announce each copyable swatch as a button unless you set a URL or action on the entry. In that case, clicking a swatch also copies its value, while activating the link or action with the keyboard does not.

<DynamicSetting language="php" methods="copyable() copyMessage()" expressions="browser" />

To copy different text without changing the swatch, use `copyableState()`. Use `copyableState(null)` to restore the original value:

```php
use Filament\Infolists\Components\ColorEntry;

ColorEntry::make('brand_color')
    ->copyable()
    ->copyableState(static fn (string $state): string => "Brand: {$state}");
```

When you set a custom copy value or use a callback for the tooltip or copy settings, the swatch updates on the server. Use a [live field](overview#updating-an-entry-from-a-live-field) to refresh it as the user types.

<DynamicSetting language="php" methods="copyableState()" expressions="none" />

## Listing multiple values

Pass a list of colors to display a palette. Swatches wrap by default. Use `wrap(false)` to keep them on one line:

```php
use Filament\Infolists\Components\ColorEntry;

ColorEntry::make('palette')
    ->state(['#6366f1', '#10b981', '#f59e0b'])
    ->tooltip(static fn (?string $state): ?string => $state)
    ->copyable()
    ->wrap(false);
```

<DynamicSetting language="php" methods="wrap()" expressions="browser" />

If the colors are stored in one string, use `separator('|')` to split a value like `#6366f1|rgb(16, 185, 129)`. The separator only splits the original value, not the default. Empty items keep their places in the palette but can't be copied.

<DynamicSetting language="php" methods="separator()" expressions="none" />

Filament evaluates the tooltip and copy settings for each swatch on the server. A URL or action applies to the whole palette.
