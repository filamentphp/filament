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

## Grouping fields in a fieldset

Use `Fieldset` to group components under a legend. Each fieldset has a border and a two-column grid from 64rem wide by default, with one column on narrower screens:

```rust
use filament::forms::TextInput;
use filament::schemas::Fieldset;

Fieldset::new("Contact")
    .schema([
        TextInput::new("name"),
        TextInput::new("email")
            .email(),
    ])
```

The legend names the group for screen readers. Each field keeps its own label and validation messages. Keep a meaningful legend when the group needs an accessible name.

Use `label()` to replace the legend, or `label("")` to clear it. `new()` accepts the same values as `label()`.

<DynamicSetting language="rust" methods="label()" expressions="browser" />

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

### Setting the fieldset columns

Use `columns()` to override the default grid. Repeated calls merge only the breakpoints you set, so the default two columns at `Lg` remain unless you override them:

```rust
use filament::forms::TextInput;
use filament::schemas::{Breakpoint, Fieldset};

Fieldset::new("Address")
    .columns([(Breakpoint::Default, 1), (Breakpoint::Md, 3), (Breakpoint::Lg, 3)])
    .schema([
        TextInput::new("city"),
        TextInput::new("region"),
        TextInput::new("country"),
    ])
```

### Nesting components and state

A fieldset's `schema()` may contain fields, entries and other layouts, including nested fieldsets. Use `state_path("contact")` to [nest its children's state](overview#nesting-state), and `key("contact")` to address the component independently of that state.

Fieldsets inherit the usual visibility, disabled state, schema callbacks and [relationship](../forms/persistence#saving-owned-relationships) configuration. They do not submit or save data themselves: fields inside them follow the form's submission rules, and relationship persistence requires its usual explicit configuration.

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
