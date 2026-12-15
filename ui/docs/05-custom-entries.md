---
title: Custom entries
---

## Introduction

An entry shows a read-only value with a label. A custom entry's backend sends a node with its own `type`, its `state` and any extra props, as configured in [Laravel PHP](../../laravel-php/docs/05-infolists/04-custom-entries.md), [Laravel Rust](../../laravel-rust/docs/05-infolists/04-custom-entries.md) or [Laravel Go](../../laravel-go/docs/05-infolists/04-custom-entries.md).

An entry has no field `name` and never calls `useField()`, so it adds nothing to the surrounding form's submission.

## Creating a custom entry

Register a renderer for the entry's `type` that renders the shared `Entry` wrapper. Pass `renderState` to present the value. `Entry` renders the label, placeholder, link, tooltip and slots. For example, a `score` entry adds a `maximum` prop:

```tsx
import { Entry, type EntryProps, registerComponents } from '@filament-hq/ui/react'

interface ScoreProps extends EntryProps {
    maximum: number
}

registerComponents({
    score: ({ maximum, ...props }: ScoreProps, children, _schema, _key, _layout, slots) => (
        <Entry
            {...props}
            slots={slots}
            renderState={(state) => (
                <strong dir="ltr">{`${state} / ${maximum}`}</strong>
            )}
        >
            {children}
        </Entry>
    ),
})
```

For panel pages, pass the same renderer in the `components` option of [`createPageResolver()`](custom-components#introduction).

`Entry` shows the placeholder when `state` is `null`, so `renderState` never receives `null`. Keep its output non-interactive, since the entry may wrap it in a link, and give it a readable text equivalent.
