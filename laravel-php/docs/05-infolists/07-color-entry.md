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

Screen readers use the swatch's `tooltip()` if you set one, or the color value itself. Filament checks the color before painting the swatch. An unsafe value leaves the swatch unpainted. Use `placeholder()` for a missing value when you don't want a default color.

Use `ColorEntry::fromAttribute(BrandAttribute::Color)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes).

## Allowing the color to be copied to the clipboard

Use `copyable()` to let users copy the original value by clicking the swatch or pressing Enter or Space. Customize the confirmation with `copyMessage()`:

```php
use Filament\Infolists\Components\ColorEntry;

ColorEntry::make('brand_color')
    ->copyable()
    ->copyMessage('Brand color copied');
```

Copying requires a secure (HTTPS) connection. If the browser can't copy the value, Filament shows and announces an error. If you also set a URL or action, clicking the swatch copies the value and follows the link or runs the action.

<DynamicSetting language="php" methods="copyable() copyMessage()" expressions="browser" />

To copy different text without changing the swatch, use `copyableState()`. Use `copyableState(null)` to restore the original value:

```php
use Filament\Infolists\Components\ColorEntry;

ColorEntry::make('brand_color')
    ->copyable()
    ->copyableState(static fn (string $state): string => "Brand: {$state}");
```

With a custom copy value, the swatch and the copied text update together on the server. Use a [live field](overview#updating-an-entry-from-a-live-field) to refresh them as the user types.

<DynamicSetting language="php" methods="copyableState()" expressions="none" />

## Listing multiple values

Pass a list of colors to display a palette. Swatches wrap by default. Use `wrap(false)` to keep them on one line:

```php
use Filament\Infolists\Components\ColorEntry;

ColorEntry::make('palette')
    ->state(['#6366f1', '#10b981', '#f59e0b'])
    ->tooltip(static fn (string $state): string => $state)
    ->copyable()
    ->wrap(false);
```

<DynamicSetting language="php" methods="wrap()" expressions="browser" />

If the colors are stored in one string, use `separator('|')` to split a value like `#6366f1|rgb(16, 185, 129)`. Empty items keep their places in the palette. The separator only splits the original value, not the default.

Filament evaluates the tooltip and copy settings for each swatch on the server. A URL or action applies to the whole palette.

For a relationship such as `variants.color`, use `distinctList()` to show each color once. If the subject is an Eloquent model, the callbacks can also receive the corresponding `$relatedRecord`, keeping the first match for a repeated color. A [resource record](overview#reading-a-resource-record) supplies only the authorized values.

<DynamicSetting language="php" methods="separator() distinctList()" expressions="none" />
