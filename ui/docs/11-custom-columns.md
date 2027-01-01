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

A custom column's `state` is a string, number, boolean or `null`. To reuse the built-in labels, colors, icons and badges, pass the props to `<TextColumn {...props} />` from `@filament-hq/ui/react`. For a list, `state` is `null` and each element of `items` has its own `state` and optional `color` and `icon`. The column's `badge` setting applies to every item. When the value is blank and the column sets a placeholder, the cell also receives its text as `placeholder`.

Return the cell's content, not a `<td>`. Give it a readable text equivalent. The button that opens a record URL or runs a record action uses the first visible cell outside the collapsible group and the record key. If that cell is a checkbox or a select, the button uses the key alone. Put actions in the table's record actions rather than inside the cell. A cell with its own URL or action puts your content inside a button, so return text, icons and other inline content without links or buttons.

To reuse the built-in color swatches, pass `ColorColumnProps` to `<ColorColumn {...props} />`. It checks each color before painting it, names the swatch for screen readers and handles clipboard feedback without opening the row. For a palette, `state` is `null` and each element of `items` has its own `state`, `tooltip` and optional `copyable`, `copyableState` and `copyMessage` settings.

For an editable boolean, use the built-in `checkbox-column`, and to choose one of several options, use `select-column`. Each labels its control with the column and record, saves changes independently of the surrounding form and displays validation errors in the cell.

## Arranging columns within a record

Set `TableProps.stackedOnMobile` to stack values with their labels below `sm`. For a custom layout, set `hasColumnsLayout` and give each record a `layout` of `TableLayout` items instead of sending a column manager.

A `split`, `stack`, `grid` or `panel` groups `children`. Each leaf refers to a column by `name`. Keep `cells` in column order even when a column is hidden for one record. Omit that leaf from the layout and send a hidden cell with empty props in its place.

Use `visibleFrom` or `hiddenFrom` on a group, leaf or ordinary column to change visibility by viewport width. Set `collapsed` on one top-level group to give it a disclosure button. These settings leave the data in the browser, so check permissions before sending values.

For an ordinary table, `record.columnVisibility` maps column names to replacement bounds for that record. An empty object for a column clears both bounds. When `updateTableColumnState` refreshes a record, return its current layout or visibility overrides with its cells.

## Aligning, sizing and grouping columns

Each entry in `TableProps.columns` may set `alignment` for its heading and cells, `verticalAlignment` for its cells, a CSS `width` or `grow: true` for its heading, `wrapHeader: true` and a plain-text `headerTooltip`. Leave each one out for the default: start alignment, vertically centered cells, a heading sized to its content on one line and no tooltip. Custom cells follow the cell's `text-align`, so keep their content inline or justify a flex row from the cell's `fi-align-*` class.

To show adjacent columns under one heading, list each group's `label`, and optionally its `alignment` and `wrapHeader`, in `TableProps.columnGroups`. Give each of its columns the group's index as `group`. Keep a group's columns adjacent. The heading spans the group's visible columns and disappears when none are shown.

## Styling rows

Set `TableProps.striped` to stripe every other table row. Stripes restart in each group and don't apply to a custom layout.

A record's `color` tints its row with a named [color](09-colors.md), and its `description` gives the row visually hidden text for assistive technology. `record.extraAttributes` adds classes and HTML attributes to the row element. The row's own attributes win, except `class`, which joins them, and event handler attributes are ignored.

## Managing columns

`TableProps.columnManager.columns` lists the columns users may arrange, including hidden ones. Send each column's `name`, `label`, `toggleable` and `visible` state. Send only visible columns in `TableProps.columns` and each record's `cells`, in the same order.

Give a grouped column the same `group` as in `TableProps.columns`. The manager lists it under the group's heading, moves the group as one and moves its columns only within it. Set `reorderable` to allow users to move columns and `reordered` to indicate that a custom order is already applied. With `deferred` enabled, the manager waits for **Apply columns** before sending edits.

The manager sends `getRecords()` a `columnManager` argument with the ordered list of `columns` (`name` and `visible`) and the `reordered` flag. For fixed columns, `visible` is `null` so their position doesn't override a future visibility default. **Reset** sends `null` instead of an arrangement.

Check each name against the current user's permissions before loading data. When `persists` is `false`, the table sends the applied arrangement as `columnState` on subsequent reads instead of relying on the session.

## Sorting without a matching column

For an order that doesn't correspond to a column, include its `name` and `label` in `TableProps.sorts`. Include a column hidden by the manager only while its sort is active. Responsive columns stay in `columns`, so the **Sort by** dropdown already includes them.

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
