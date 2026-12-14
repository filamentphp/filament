---
title: Infolists
---

## Introduction

An infolist is a group of read-only entries in an ordinary schema. You can mix entries with fields and layout components without adding a wrapper. Use `TextEntry` to show a labelled value as plain text. Configure it in [Laravel PHP](../../laravel-php/docs/05-infolists/01-overview.md), [Laravel Rust](../../laravel-rust/docs/05-infolists/01-overview.md) or [Laravel Go](../../laravel-go/docs/05-infolists/01-overview.md). The same renderer works outside a panel with the [component styles](overview#importing-components-and-styles):

```tsx
import { Schema } from '@filament-hq/ui/react'

export function Details() {
    return (
        <Schema schema={[{
            type: 'text-entry',
            props: {
                label: 'Account owner',
                state: 'Ada Lovelace',
                placeholder: 'Unassigned',
                hiddenLabel: false,
                inlineLabel: true,
                alignment: 'start',
                tooltip: 'View profile',
                url: '/people/42',
                openUrlInNewTab: false,
            },
        }]} />
    )
}
```

The server applies the default to missing, `null`, empty or whitespace-only values. If the result is still blank, it sends `null` so the renderer shows the placeholder. Zero, `'0'` and `false` keep their values. When you build the schema in React, pass `null` to show the placeholder.

A text entry's `state` prop holds just the value to display. An entry has no field `name`, never calls `useField()` and adds nothing to the surrounding form's submission. Fields you place in a text entry's child schemas still belong to the form. The subject stays on the server.

In a form, `expressions.state` can carry a pair of expressions, for example `{ entryState: [{ state: 'address.city' }, { value: 'Unknown' }] }`. The browser follows both the value and its default as the user edits fields. It picks the first nonblank scalar or `null` if neither supplies one. Custom renderers receive the updated `state` automatically.

Every branch and fixed fallback in a browser expression is visible to the user. Keep private calculations in server callbacks. A callback default keeps the whole value on the server until the next render.

Integers outside JavaScript's safe range (±9,007,199,254,740,991) arrive as decimal strings. Keep them as strings in custom renderers to preserve every digit.

Authorize data before sending it. A browser visibility expression can hide content that is already in the page, including links, tooltips and child schemas.

## Presenting a value

`hiddenLabel` keeps the label as the group's accessible name. `inlineLabel` places a visible label beside the content. `alignment` positions the value at `start`, `center` or `end` in the current reading direction.

Only the value or placeholder becomes a link. Use relative or HTTP(S) URLs. Other protocols render without a link. Validate the destination in your application, including the host if you restrict external navigation. `openUrlInNewTab` opens a new tab without giving it access to the opener. A tooltip describes the value on hover and keyboard focus. Put essential details in visible content instead.

Pass [named schemas](custom-components#rendering-named-slots) as `slots`. Use `aboveLabel`, `beforeLabel`, `afterLabel` and `belowLabel` around the label, and `aboveContent`, `beforeContent`, `afterContent` and `belowContent` around the value. The body follows `belowContent`. Place controls here so they keep their own names and stay outside the link.

## Repeating a schema

Use `RepeatableEntry` to display a collection as a list or table. The server sends a keyed `repeatable-item` with a child schema for each row, so you can show selected attributes without sending entire records. Keep fields in the editable repeater. When you preview it, each text entry can follow unsaved edits through its own expression. The preview follows [local changes to the rows](forms#changing-a-repeaters-items) without waiting for a request. For server-dependent schemas, the server supplies the updated rows.

Set `table` to `null` for a list. The entry's `schemaLayout.columns` arranges the items, while each item's `schemaLayout.columns` arranges its contents. Set `contained` to `false` to remove the individual cards. Named slots surround the collection once. With no items, the `placeholder` replaces the list or table.

For a table, provide one `TableColumn` per immediate child in each row. Use `hiddenHeaderLabel` to visually hide a heading, `wrapHeader` to let it span lines, `alignment` to position the heading and `width` to suggest a CSS column width.

Leave each child's label in place. At a container width of 36rem or more, headings replace the visible labels and hidden children leave empty cells so later values stay under their headings. In narrower containers the same rows stack, showing individual labels and skipping hidden cells. Cells without a visible field or entry label use the column heading unless you hide it. Each nested table responds to its own width.

## Creating a custom entry

Register a renderer under the type your backend sends. `TextEntry` uses the shared `Entry` wrapper with `renderState={String}`. To present the value differently, pass your own `renderState` to `Entry`. For example, a `score` entry adds a `maximum` prop:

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

For panel pages, pass the same renderer in the [page resolver's `components` option](custom-components). Keep `renderState` non-interactive and give its output a readable text equivalent. React escapes text. Your renderer is responsible for any markup it introduces.
