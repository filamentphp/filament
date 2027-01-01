---
title: Custom entries
---

## Introduction

An entry shows a read-only value with a label. A custom entry's backend sends a node with its own `type`, its `state` and any extra props, as configured in [Laravel PHP](../../laravel-php/docs/05-infolists/04-custom-entries.md), [Laravel Rust](../../laravel-rust/docs/05-infolists/04-custom-entries.md) or [Laravel Go](../../laravel-go/docs/05-infolists/04-custom-entries.md).

An entry has no field `name` and never calls `useField()`, so it adds nothing to the surrounding form's submission.

## Creating a custom entry

Register a renderer for the entry's `type` that renders the shared `Entry` wrapper. Pass `renderState` to present the value. `Entry` renders the label, placeholder, link, tooltip and slots. For example, a `score` entry adds a `maximum` prop:

```tsx
import {
    Entry,
    type EntryProps,
    registerComponents,
} from '@filament-hq/ui/react'

interface ScoreProps extends EntryProps {
    maximum: number
}

registerComponents({
    score: ({ maximum, ...props }: ScoreProps, { children, slots }) => (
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

`Entry` shows the placeholder when `state` is `null`, so `renderState` never receives `null`. Keep its output inline and non-interactive, since the entry may wrap it in a link or button, and give it a readable text equivalent.

## Loading entry state lazily

Filament shows the entry's label, slots and a loading state while it waits for the entry's props. Users can retry a temporary failure. Your renderer only receives the loaded props, so it needs no changes.

Once the props load, Filament keeps the entry's label, slots and child components mounted, and the `Entry` or `EntryLayout` your renderer returns shows only its value in their place. A renderer that doesn't return the shared layout shows its whole output there.

## Reusing text formatting

If your backend builds a custom text entry, pass its `TextEntryProps` to `TextEntry`. It displays formatted items even when `state` is `null`, sanitizes HTML and Markdown, and uses the displayed plain text for copying unless you override it:

```tsx
import {
    registerComponents,
    TextEntry,
    type TextEntryProps,
} from '@filament-hq/ui/react'

registerComponents({
    subtotal: (props: TextEntryProps, { children, slots }) => (
        <TextEntry {...props} slots={slots}>
            {children}
        </TextEntry>
    ),
})
```

## Reusing icon settings

For a custom icon entry, pass `IconEntryProps` to `IconEntry` from `@filament-hq/ui/react` with the same `slots` and `children` as above. It renders each item separately and uses the tooltip, boolean meaning or displayed value as the icon's accessible name.

## Reusing color swatches

Pass `ColorEntryProps` to `ColorEntry` from `@filament-hq/ui/react` with the same `slots` and `children` as above. It checks each color before applying it, names the swatch for screen readers and handles clipboard feedback. Pass a single value as `state`, or set `state` to `null` and supply `items` for a palette. Each item has its own `state`, `tooltip` and optional `copyable`, `copyableState` and `copyMessage` settings.

## Reusing image settings

For a custom image entry, pass `ImageEntryProps` to `ImageEntry` from `@filament-hq/ui/react` with the same `slots` and `children` as above. It renders each image's `src` separately, names linked images without alt text after the entry's label and names the `+N` count for screen readers.
