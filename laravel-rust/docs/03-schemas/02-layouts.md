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

Use `SimpleHeader` for a centered page heading. You may add a text logo above it with `logo()` and components below it with `schema()`:

```rust
use filament::schemas::{SimpleHeader, Text};

SimpleHeader::new("Welcome back")
    .logo("Workspace")
    .schema([
        Text::new("Sign in to view your projects."),
    ])
```

<DynamicSetting language="rust" methods="heading() logo()" expressions="browser" />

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

`column_span_full()` only changes `Default`. For example, `.column_span(2).column_span_full()` spans the whole row below `Lg` and two columns from `Lg`.

## Controlling spacing between components

To halve the spacing between components, use `dense(true)`. To remove it, use `gap(false)`.

Columns, spans and gaps take fixed values. To change them with the form's state, return a `Schema` from a [schema callback](overview#working-out-components-from-the-forms-state).
