---
title: Layouts
---

## Introduction

Schemas arrange their components in a responsive grid. You may set the [columns](#grid-system) of a component, how many columns each child [spans](#grid-column-spans), and the [spacing](#controlling-spacing-between-components) between them.

## Centering a schema

Use `Center` to center a schema horizontally and vertically in the available space. By default, the schema uses the available width. You may limit it with `max_width()`:

```rust
use filament::Width;
use filament::schemas::{Center, Section};

Center::new()
    .max_width(Width::Large)
    .schema([
        Section::new("Project brief")
            .schema(["Describe the goals of your project."]),
    ])
```

<DynamicSetting language="rust" methods="max_width()" expressions="browser" />

Use `without_max_width()` to remove the limit. To align components in a row instead, use `Schema::center()`.

## Adding a simple header

Use `SimpleHeader` for a centered page heading, with the panel's [logo](../panels/overview#adding-a-logo) above it. You may add components below it with `schema()`:

```rust
use filament::schemas::{SimpleHeader, Text};

SimpleHeader::new("Welcome back")
    .schema([
        Text::new("Sign in to view your projects."),
    ])
```

<DynamicSetting language="rust" methods="heading()" expressions="browser" />

To hide the logo, pass `false` to `logo()`:

```rust
use filament::schemas::SimpleHeader;

SimpleHeader::new("Create your team")
    .logo(false)
```

<DynamicSetting language="rust" methods="logo()" expressions="browser" />

## Grouping fields in a fieldset

Use `Fieldset` to group related components under a legend. It has a border and two columns from 64rem wide by default. You may set a different grid with `columns()`:

```rust
use filament::forms::TextInput;
use filament::schemas::{Breakpoint, Fieldset};

Fieldset::new("Address")
    .columns([(Breakpoint::Default, 1), (Breakpoint::Md, 2)])
    .schema([
        TextInput::new("city"),
        TextInput::new("country"),
    ])
```

The legend names the group for screen readers. Each field keeps its own label and validation messages. A fieldset may contain fields, read-only entries and nested layouts, and does not submit or save data on its own.

You may replace the legend with `label()`, or remove it with `label("")`. Keep a meaningful legend when the group needs an accessible name. `columns()` updates only the breakpoints you set, retaining the default two columns at `lg` unless you override it.

<DynamicSetting language="rust" methods="label()" expressions="browser" />

### Using HTML in the legend

You may pass an `HtmlString` to `new()` or `label()` for an HTML legend. Filament sanitizes it to inline formatting before rendering:

```rust
use filament::HtmlString;
use filament::forms::TextInput;
use filament::schemas::Fieldset;

Fieldset::new(HtmlString::new("<strong>Billing</strong> address"))
    .schema([
        TextInput::new("city"),
        TextInput::new("country"),
    ])
```

### Hiding the legend

Use `hidden_label(true)` to visually hide the legend while keeping the group's accessible name:

```rust
use filament::forms::TextInput;
use filament::schemas::Fieldset;

Fieldset::new("Address")
    .hidden_label(true)
    .schema([
        TextInput::new("city"),
        TextInput::new("country"),
    ])
```

Use `hidden_label(false)` to show it again. Removing the legend with `label("")` also removes its accessible name.

Links in a hidden legend render as text so they cannot receive focus.

<DynamicSetting language="rust" methods="hidden_label()" expressions="browser" />

### Marking the legend as required

Use `mark_as_required(true)` to show a required mark beside the legend. The group announces the mark to screen readers; it does not make its child fields required or change their validation:

```rust
use filament::forms::TextInput;
use filament::schemas::Fieldset;

Fieldset::new("Address")
    .mark_as_required(true)
    .schema([
        TextInput::new("city")
            .required(true),
        TextInput::new("country")
            .required(true),
    ])
```

Use `mark_as_required(false)` to remove the mark. Child validation rules do not add a group-level mark automatically.

<DynamicSetting language="rust" methods="mark_as_required()" expressions="browser" />

### Removing the border from a fieldset

Use `contained(false)` to remove the border without removing the legend or its association with the fields:

```rust
use filament::forms::TextInput;
use filament::schemas::Fieldset;

Fieldset::new("Contact")
    .contained(false)
    .schema([TextInput::new("name")])
```

<DynamicSetting language="rust" methods="contained()" expressions="browser" />

Use `contained(true)` to restore the border.

Like other containers, fieldsets support [state paths](overview#nesting-state), visibility, disabling, [schema callbacks](overview#working-out-components-from-the-forms-state) and [relationships](../forms/persistence#saving-owned-relationships).

## Arranging content with flex

Use `Flex` to place ordinary schema components side by side with flexible widths. Set `from()` to stack them below a breakpoint:

```rust
use filament::forms::TextInput;
use filament::schemas::{Breakpoint, Flex, Section};

Flex::new([
    Section::new("Details")
        .schema([
            TextInput::new("name"),
            TextInput::new("email"),
        ]),
    Section::new("Publishing")
        .grow(false)
        .schema([
            TextInput::new("status"),
        ]),
])
    .from(Breakpoint::Md)
```

The breakpoints are `Breakpoint::Sm` (40rem), `Md` (48rem), `Lg` (64rem), `Xl` (80rem) and `TwoXl` (96rem). By default, or with `without_from()` or `from(Breakpoint::Default)`, the layout is horizontal at every width.

Children grow equally by default, except actions and action groups, which keep their natural width. Use `grow(false)` to keep a child's natural width; `grow(true)` enables growth, and `without_grow()` restores the default. Growth works on fields, forms, entries, actions and custom components too, and only affects immediate children of a flex layout.

<DynamicSetting language="rust" methods="from() grow()" expressions="browser" />

Flex accepts a `Schema` or a schema callback, and reuses `gap(false)` and `dense(true)` for spacing. Its immediate children do not use grid columns or spans; each child's own schema may still use a grid.

`Flex` never creates a form. Child state paths, visibility, validation and server methods work as they do in other layouts.

### Aligning flex children

Children follow schema order in both reading directions. If the row contains only actions, define the primary action first. Filament reverses the row when you align it to the end, so the primary action stays at the outer edge.

Use `alignment()` to position children along the row and `vertical_alignment()` to position them vertically. Alignments apply while the layout is horizontal; stacked children use the available width:

```rust
use filament::{Alignment, VerticalAlignment};
use filament::schemas::{Breakpoint, Flex, Text};

Flex::new([
    Text::new("Draft")
        .grow(false),
    Text::new("Last saved today")
        .grow(false),
])
    .from(Breakpoint::Sm)
    .alignment(Alignment::Between)
    .vertical_alignment(VerticalAlignment::Center)
```

Both default to `Start`. Horizontal alignment supports `Start`, `Center`, `End` and `Between`; `Left` aliases `Start`, `Right` aliases `End`, and `Justify` aliases `Between`. Vertical alignment supports `Start`, `Center` and `End`.

You may also use `align_start()`, `align_center()`, `align_end()`, `align_between()`, `align_left()`, `align_right()`, `align_justify()`, `vertically_align_start()`, `vertically_align_center()` and `vertically_align_end()`. These shortcuts take no arguments; `align_start()` and `vertically_align_start()` restore the defaults. The last setter or shortcut replaces the previous setting.

<DynamicSetting language="rust" methods="alignment() vertical_alignment()" expressions="browser" />

## Grouping components without a box

Use `Group` to apply settings to several components without adding a visible box. For example, use `state_path()` to nest the fields under `address`:

```rust
use filament::forms::TextInput;
use filament::schemas::Group;

Group::new([
    TextInput::new("city"),
    TextInput::new("country"),
])
    .state_path("address")
```

Without `state_path()`, the fields keep their original paths. Neither `Group` nor `Grid` creates a form or saves data on its own.

## Grid system

Sections, unordered lists, forms, repeaters and custom components arrange their children in columns with `columns()`. With `columns(2)`, these fields sit side by side from 64rem wide and stack on narrower screens:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Address")
    .columns(2)
    .dense(true)
    .schema([
        TextInput::new("city"),
        TextInput::new("country"),
    ])
```

Nested schemas and named slots have their own layouts. On a repeater, `columns()` arranges the fields inside each item, not the items.

To set a page's layout, or reuse one, set `columns()` and `gap()` on a `filament::Schema`, such as `Schema::new([...]).columns(2)`, and pass it to `content()` or `schema()`. A schema doesn't add a key or state path, and it inherits its [subject](../forms/subjects) unless you set `subject()` on it.

A setting on the component overrides the same setting on its `Schema`, so `columns(1)` on a section forces one column but keeps the schema's gap.

### Adding a grid without a box

Use `Grid` to arrange components in columns without a section heading or border. `Grid::new()` defaults to two columns from `Lg`. Setting columns on the grid or its schema replaces that default:

```rust
use filament::forms::TextInput;
use filament::schemas::{Breakpoint, Grid};

Grid::new()
    .columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 3)])
    .schema([
        TextInput::new("city"),
        TextInput::new("region"),
        TextInput::new("country"),
    ])
```

### Grid column spans

To set how many columns a component spans in its parent, use `column_span()`. `columns()` and `column_span()` also accept breakpoints, so this form has one column by default, two from 48rem and four from 80rem:

```rust
use filament::forms::{Form, TextInput};
use filament::schemas::{Breakpoint, Span};

Form::new("contact")
    .columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 4)])
    .dense(true)
    .schema([
        TextInput::new("first_name"),
        TextInput::new("last_name"),
        TextInput::new("email")
            .email()
            .column_span([
                (Breakpoint::Md, Span::Full),
                (Breakpoint::Xl, Span::Count(2)),
            ]),
        TextInput::new("street_address")
            .column_span_full(),
    ])
```

`column_span_full()` spans every column by default. You may also call these methods on the form itself to set its width in the schema around it.

The breakpoints are `Breakpoint::Default` for all widths, `Sm` for 40rem, `Md` for 48rem, `Lg` for 64rem, `Xl` for 80rem and `TwoXl` for 96rem, and each value applies until a larger breakpoint overrides it. A single number, such as `column_span(2)`, applies from `Lg`, with one column below it.

Repeated calls on the same component or schema update only the breakpoints you set. `columns(2)` sets `Lg`, while `column_span(2)` sets `Default` to one and `Lg` to two.

`column_span_full()` only changes `Default`. For example, `.column_span(2).column_span_full()` spans the whole row below `Lg` and two columns from `Lg`. To span one column below `Lg` and the whole row from `Lg`, use `column_span(Span::Full)`.

### Setting the starting column and visual order

Use `column_start()` to count columns from the start of the row, beginning at one. Use `column_order()` to place lower numbers first. The default order is zero:

```rust
use filament::forms::TextInput;
use filament::schemas::{Breakpoint, Grid};

Grid::new()
    .columns(3)
    .schema([
        TextInput::new("email")
            .column_start(2)
            .column_span(2),
        TextInput::new("name")
            .column_order([(Breakpoint::Lg, -1)]),
    ])
```

Keep the schema in a logical reading order. Visual order does not change screen reader or keyboard navigation order.

Starts and spans fit within the available columns. A single number applies from `Lg`. Use `filament::schemas::GridSetting::without()` to remove a breakpoint's value, for example `column_start(GridSetting::without(Breakpoint::Md))`.

### Changing the grid with form state

Use an [expression](expressions) to expand a field when its neighbour disappears. Custom fields support the same layout settings as built-in fields:

```rust
use filament::expression::{state, when};
use filament::forms::{Checkbox, TextInput};
use filament::schemas::{Breakpoint, Grid, Span};

let email_only = state("email_only").is_true();

Grid::new()
    .schema((
        Checkbox::new("email_only")
            .column_span_full(),
        TextInput::new("email")
            .column_span(when(
                email_only.clone(),
                [(Breakpoint::Default, Span::Full)],
                [(Breakpoint::Default, Span::Count(1))],
            )),
        TextInput::new("phone")
            .hidden(email_only),
    ))
```

Callbacks may return a number or breakpoint pairs. A number uses the same breakpoints as a fixed value. You may also use a callback at a single breakpoint:

```rust
use filament::Context;
use filament::forms::{Checkbox, Form, TextInput};
use filament::schemas::Breakpoint;

Form::new("contact")
    .columns((Breakpoint::Md, |context: Context| async move {
        Ok(if context.get("email_only") == true { 1 } else { 2 })
    }))
    .schema((
        Checkbox::new("email_only")
            .live(true)
            .column_span_full(),
        TextInput::new("email"),
        TextInput::new("phone")
            .hidden(|context: Context| async move { Ok(context.get("email_only") == true) }),
    ))
```

Make the fields a callback reads `live(true)` to update the layout immediately. Callbacks for the form's own columns, spacing and placement run on a full form render, not when only individual components refresh.

To clear a breakpoint from a callback or expression, return `None` for that breakpoint. This field starts in the second column from `Md` only when `wide` is checked:

```rust
use filament::expression::{state, when};
use filament::forms::TextInput;
use filament::schemas::Breakpoint;

TextInput::new("email")
    .column_start(when(
        state("wide").is_true(),
        [(Breakpoint::Md, Some(2))],
        [(Breakpoint::Md, None)],
    ))
```

Use `Responsive::from()` for expression branches with different numbers of breakpoints:

```rust
use filament::expression::{state, when};
use filament::schemas::{Breakpoint, Grid, Responsive};

Grid::new()
    .columns(when(
        state("wide").is_true(),
        Responsive::from([(Breakpoint::Md, 2), (Breakpoint::Xl, 3)]),
        Responsive::<usize>::from(1),
    ))
```

<DynamicSetting language="rust" methods="columns() column_span() column_start() column_order()" expressions="browser" />

### Using container queries

Use `grid_container(true)` to measure the available width of a component instead of the screen. Use `Container` breakpoints to measure the nearest container:

```rust
use filament::forms::TextInput;
use filament::schemas::{Breakpoint, Grid};

Grid::new()
    .columns([(Breakpoint::ContainerMd, 2)])
    .grid_container(true)
    .schema([
        TextInput::new("first_name"),
        TextInput::new("last_name"),
    ])
```

Container breakpoints are `ContainerThreeXs` (16rem), `ContainerTwoXs` (18rem), `ContainerXs` (20rem), `ContainerSm` (24rem), `ContainerMd` (28rem), `ContainerLg` (32rem), `ContainerXl` (36rem), `ContainerTwoXl` (42rem), `ContainerThreeXl` (48rem), `ContainerFourXl` (56rem), `ContainerFiveXl` (64rem), `ContainerSixXl` (72rem) and `ContainerSevenXl` (80rem). Matching container breakpoints take precedence over screen breakpoints.

Use `FallbackSm`, `FallbackMd`, `FallbackLg`, `FallbackXl` and `FallbackTwoXl` for screen breakpoints that apply only in browsers without container queries. Use `grid_container(false)` to stop measuring this component.

Container and fallback breakpoints apply to grids, not to `Flex::from()` or `Button::labeled_from()`.

<DynamicSetting language="rust" methods="grid_container()" expressions="none" />

## Controlling spacing between components

To halve the spacing between components, use `dense(true)`. To remove it, use `gap(false)`.

Use `dense(false)` to restore normal spacing and `gap(true)` to restore a removed gap.

Use `without_gap()` or `without_dense()` to remove an override and use the child schema's setting again. A callback may return `Ok(None)` to do the same.

<DynamicSetting language="rust" methods="dense() gap()" expressions="none" />

## Setting the starting heading level

Headings start at `h2`. Use `root_heading_level()` when embedding a schema under another heading:

```rust
use filament::Schema;
use filament::schemas::Section;

Schema::new([
    Section::new("Account")
        .schema([
            Section::new("Billing")
                .schema(["No invoices yet."]),
        ]),
])
    .root_heading_level(3)
```

Here, Account uses `h3` and Billing uses `h4`. Only sections with a heading advance the level. Groups, grids and untitled sections pass it through unchanged. Levels start at one, and headings beyond `h6` render as paragraphs.
