---
title: Custom entries
---

## Introduction

You may build your own infolist entries with a PHP class and a React renderer.

## Creating a custom entry

Extend `Entry` and add your props to `parent::getProps($context)`, which keeps the resolved value, label and other presentation settings. If a new setting needs the value, read `$props['state']` instead of resolving it again:

```php
use Filament\Context;
use Filament\Infolists\Components\Entry;

class Score extends Entry
{
    protected int $maximum = 10;

    public function maximum(int $maximum): static
    {
        $this->maximum = $maximum;

        return $this;
    }

    public function getType(): string
    {
        return 'score';
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        return [...$props, 'maximum' => $this->maximum];
    }
}

Score::make('rating')
    ->state(4)
    ->maximum(5);
```

Register the matching [React renderer for `score`](../../../ui/docs/05-custom-entries.md#creating-a-custom-entry). It extends `EntryProps` with `maximum` and uses `Entry` to render the common settings, slots and children. Custom entries support the same keys, visibility and [server methods](../schemas/custom-components#adding-server-methods) as other schema components. `Score::fromAttribute()` builds one from an [attribute](../resources/attributes#building-components-from-attributes).

If you override `getState()`, Filament renders your result and passes it to presentation callbacks, but it only updates on a server render.

## Reusing text formatting

Extend `TextEntry` instead of `Entry` to inherit [formatting and relationship summaries](text-entry). Override `getType()` and pass the props to the [React `TextEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-text-formatting):

```php
use Filament\Infolists\Components\TextEntry;

class Subtotal extends TextEntry
{
    public function getType(): string
    {
        return 'subtotal';
    }
}

Subtotal::make('subtotal')
    ->sum('orders', 'total')
    ->money('EUR');
```

## Reusing icon settings

Extend [`IconEntry`](icon-entry) and override `getType()` to reuse its boolean icons, colors and sizes. Pass the props to the [React `IconEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-icon-settings).

## Reusing color swatches

Extend [`ColorEntry`](color-entry) and override `getType()` to reuse its palette and copy settings. Pass the props to the [React `ColorEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-color-swatches).

## Reusing image settings

Extend [`ImageEntry`](image-entry) to reuse its storage, stacking and limits. Override `getImageUrl()` to supply each image's URL from another source, such as a CDN or media library, and return `null` to show the default image instead:

```php
namespace App\Filament\Infolists;

use Filament\Context;
use Filament\Infolists\Components\ImageEntry;

class CdnImageEntry extends ImageEntry
{
    protected function getImageUrl(Context $context, string $state, array $parameters): ?string
    {
        return 'https://cdn.example.com/' . $state . '?width=400';
    }
}
```

The URL is sent to the browser, so only return URLs the current user may open. To render it yourself, override `getType()` and pass the props to the [React `ImageEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-image-settings).
