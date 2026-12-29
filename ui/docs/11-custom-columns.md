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

## Managing columns

`TableProps.columnManager.columns` lists the columns users may arrange, including hidden ones. Send each column's `name`, `label`, `toggleable` and `visible` state. Send only visible columns in `TableProps.columns` and each record's `cells`, in the same order.

Set `reorderable` to allow users to move columns and `reordered` to indicate that a custom order is already applied. With `deferred` enabled, the manager waits for **Apply columns** before sending edits.

The manager sends `getRecords()` a `columnManager` argument with the ordered list of `columns` (`name` and `visible`) and the `reordered` flag. For fixed columns, `visible` is `null` so their position doesn't override a future visibility default. **Reset** sends `null` instead of an arrangement.

Check each name against the current user's permissions before loading data. When `persists` is `false`, the table sends the applied arrangement as `columnState` on subsequent reads instead of relying on the session.

## Sorting without a matching column

For an order that doesn't correspond to a column, include its `name` and `label` in `TableProps.sorts`. Include a hidden column's sort only while it's active. The table shows these choices alongside visible sortable columns in the **Sort by** dropdown.

The table sends the chosen name as `sort` and `asc` or `desc` as `direction` to `getRecords()`. Choosing **Default** sends `null` for `sort`.

## Grouping rows

List each grouping's `id` and `label` in `TableProps.groups`. Set `grouping` to the active ID and `groupingDirection` to `asc` or `desc`. Choosing **No grouping** sends `grouping: ''` without a direction, overriding the default on subsequent reads.

Order records by group before applying the sort and pagination. Include a `group` on each grouped record, with its grouping `id`, a string or `null` `key`, a `title` and an optional `description`. The table starts a heading when the ID or key changes, even if two groups have the same title. The grouping doesn't need a visible column.

Set `titlePrefixedWithLabel: false` to show the title without the grouping label. Set `collapsible: true` to let users collapse groups and `collapsedGroupsByDefault: true` to start them collapsed.

### Customizing the grouping controls

The controls appear in a dropdown on narrow tables. Set `groupingSettingsInDropdownOnDesktop: true` to use the dropdown on wider tables too. To customize the trigger, pass action trigger props such as `groupRecordsTriggerAction: { trigger: 'button', label: 'Group projects' }`.

Set `groupingDirectionSettingHidden: true` to hide only the direction. For a fixed grouping, include its label in `groups` and set `groupingSettingsHidden: true` to hide both controls.

## Reordering records

Provide a `button` schema component in `TableProps.reorderRecordsTriggerAction` to let users switch modes. Include the label, trigger style and any icon in its `props`. Omit the component to hide the trigger.

In a custom header or footer, place `table-reorder-trigger` for the button and `table-reordering-indicator` for instructions and save progress.

When `getRecords()` receives `reordering: true`, return ungrouped records in position order, `reordering: true` and an opaque `reorderToken` for that window. Keep the requested `sort` and `direction` for when the user finishes. Return empty `paginationPageOptions` to show all matching records.

Dropping a record calls `reorderTable()` with the displayed query, `reorderToken`, the record's string key as `movedKey` and its zero-based final index in the displayed window as `toIndex`. Recheck access and the exact window before saving.

Return `null` on success so the table reloads. Return HTTP 409 if the order changed, or HTTP 422 if the positions are ambiguous. The table also reloads after an inline edit to get a fresh token before another move.
