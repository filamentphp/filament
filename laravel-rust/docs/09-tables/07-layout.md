---
title: Layout
---

## Stacking columns on mobile

Use `stacked_on_mobile(true)` to display each value below its label on screens smaller than `sm`. Larger screens keep the usual table headings:

```rust
use filament::tables::{Table, TextColumn};

Table::new()
    .columns([
        TextColumn::new("name"),
        TextColumn::new("email"),
    ])
    .stacked_on_mobile(true)
```

<DynamicSetting language="rust" methods="stacked_on_mobile()" expressions="none" />

## Hiding columns responsively

Use `visible_from()` to show a column at a breakpoint and above, or `hidden_from()` to hide it from that breakpoint. You may also apply either method to a layout component:

```rust
use filament::schemas::Breakpoint;
use filament::tables::{Table, TextColumn};

Table::new()
    .columns([
        TextColumn::new("name"),
        TextColumn::new("phone")
            .visible_from(Breakpoint::Md)
            .hidden_from(Breakpoint::Xl),
    ])
```

<DynamicSetting language="rust" methods="visible_from() hidden_from()" expressions="none" />

Responsive visibility and collapsed panels leave the values in the browser. Authorize access to sensitive attributes on the server.

## Splitting a row into columns

Use `Split` to place columns side by side. Call `from(Breakpoint::Md)` to stack them below `md`:

```rust
use filament::schemas::Breakpoint;
use filament::tables::{Split, Table, TextColumn};

Table::new()
    .columns([
        Split::new([
            TextColumn::new("name"),
            TextColumn::new("status"),
        ])
            .from(Breakpoint::Md),
    ])
```

<DynamicSetting language="rust" methods="from()" expressions="none" />

Custom layouts take precedence over mobile stacking and disable the column manager.

### Controlling column width

By default, columns share the available width. Use `grow(false)` to keep a column at its natural width.

<DynamicSetting language="rust" methods="grow()" expressions="none" />

### Stacking columns within a split

Use `Stack` to display the name and email vertically beside the status:

```rust
use filament::schemas::Breakpoint;
use filament::tables::{Split, Stack, Table, TextColumn};

Table::new()
    .columns([
        Split::new((
            Stack::new([
                TextColumn::new("name")
                    .sortable(true)
                    .grow(false),
                TextColumn::new("email")
                    .grow(false),
            ])
                .space(1)
                .align_end(),
            TextColumn::new("status")
                .grow(false),
        ))
            .from(Breakpoint::Md),
    ])
```

### Aligning stacked content

Stacks align to the start by default. Use `align_end()` on the stack and `grow(false)` on its children to align them to the end.

<DynamicSetting language="rust" methods="alignment()" expressions="none" />

### Spacing stacked content

Stacks have no gap by default. Pass `1`, `2`, `3` or a CSS class to `space()` to add a gap.

<DynamicSetting language="rust" methods="space()" expressions="none" />

## Arranging columns in a grid

Use a `Grid` to line up values across records. A single number sets the count from `lg` upwards. Use `column_span_full()` to span the entire grid:

```rust
use filament::schemas::{Breakpoint, Span};
use filament::tables::{Grid, Table, TextColumn};

Table::new()
    .columns([
        Grid::new([(Breakpoint::Md, 3)])
            .schema([
                TextColumn::new("name")
                    .column_span([(Breakpoint::Md, Span::Count(2))]),
                TextColumn::new("status"),
            ]),
    ])
```

## Collapsing extra details

Add one top-level `Panel` alongside the main columns and call `collapsible(true)` to hide its contents until the user expands the record:

```rust
use filament::tables::{Panel, Table, TextColumn};

Table::new()
    .columns((
        TextColumn::new("name"),
        Panel::new([TextColumn::new("notes")])
            .collapsible(true),
    ))
```

Only the last collapsible top-level group appears in the details area. Nested groups display inline.

Use `collapsed(false)` to start expanded, or pass a callback to expand urgent records and hide details for closed records:

```rust
use filament::Context;
use filament::resources::Record;
use filament::tables::{Panel, Table, TextColumn};

Table::new()
    .columns((
        TextColumn::new("status"),
        Panel::new([TextColumn::new("notes")])
            .collapsed(|context: Context, record: Record<String>| async move {
                Ok(record.attributes["status"] != "urgent")
            })
            .hidden(|context: Context, record: Option<Record<String>>| async move {
                Ok(record.is_some_and(|record| record.attributes["status"] == "closed"))
            }),
    ))
```

## Hiding columns and groups by record

Use `hidden()` or `visible()` to show a column or group for specific records. These callbacks also receive `None` for the record when Filament determines which columns can be searched or sorted.

Returning `false` from `hidden()` without a record keeps any configured searches and sorts available. Hiding a value on one row does not filter the query.

Layout callbacks can read `context.table_key()`, `context.has_columns_layout()` and `context.row_loop()`. In a custom layout, the loop describes the top-level item and its `parent` describes the record's position on the page. The loop is `None` for table-wide settings and direct edits.

<DynamicSetting language="rust" methods="collapsed() hidden() visible() extra_attributes()" expressions="none" />
