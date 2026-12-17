---
title: Custom columns
---

## Introduction

A table column renders one cell per record. Each cell receives the `state` and any extra props your backend sends for that column, not the full record. The table renders the column heading and handles sorting, filtering, pagination and opening records.

## Creating a custom column

After [setting up Filament](overview#introduction), register a renderer for the column's `type` in the `components` option of [`createPageResolver()`](custom-components#introduction). For example, a `status-column` with the same props as `text-column` can display a badge:

```tsx
import { Badge, type TextColumnProps } from '@filament-hq/ui/react'

export const components = {
    'status-column': ({ state }: TextColumnProps) => {
        if (state === null) return null

        return (
            <Badge color={state === 'open' ? 'success' : 'gray'}>
                {state === 'open' ? 'Open' : 'Closed'}
            </Badge>
        )
    },
}
```

`TextColumnProps.state` is a string, number, boolean or `null`. If the column sends extra props, extend `TextColumnProps` with their types. To render a value as plain text, use `<TextColumn state={state} />` from `@filament-hq/ui/react`.

Return the cell's content, not a `<td>`. Give it a readable text equivalent and keep it non-interactive, since the table may use it as the button to open the record.
