---
title: Custom entries
---

## Introduction

You may build your own infolist entries with a PHP class and a React renderer.

## Creating a custom entry

Extend `Entry` and add your props to `parent::getProps($context)`. This keeps the resolved value, label and other presentation settings. Use `$props['state']` from the parent result if a new setting needs the value, rather than resolving it again:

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

Register the matching [React renderer for `score`](../../../ui/docs/05-custom-entries.md#creating-a-custom-entry). It extends `EntryProps` with `maximum` and uses `Entry` to render the common settings, slots and children. Custom entries support the same keys, visibility and [server methods](../03-schemas/04-custom-components.md#adding-server-methods) as other schema components.

If you override `getState()`, Filament uses your result for rendering and presentation callbacks. The browser can't run your PHP code, so the value only updates on a server render.
