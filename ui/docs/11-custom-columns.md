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

`TextColumnProps.state` is a string, number, boolean or `null`. To reuse the built-in labels, colors, icons and badges, pass the props to `<TextColumn {...props} />` from `@filament-hq/ui/react`. For a list, `state` is `null` and each element of `items` has its own `state` and optional `color` and `icon`. The column's `badge` setting applies to every item.

Return the cell's content, not a `<td>`. Give it a readable text equivalent. The table uses the first data cell to name the button that opens a record URL or runs a record action. Put actions in the table's record actions rather than inside the cell.

For an editable boolean, use the built-in `checkbox-column`. It labels the checkbox with the column and record, saves changes independently of the surrounding form and displays validation errors in the cell.

## Sorting without a matching column

For an order that doesn't correspond to a column, include its `name` and `label` in `TableProps.sorts`. The table shows these choices alongside sortable columns in the **Sort by** dropdown. Omit `sorts` when all orders have matching columns.

The table sends the chosen name as `sort` and `asc` or `desc` as `direction` to `getRecords()`. Choosing **Default** sends `null` for `sort`.
