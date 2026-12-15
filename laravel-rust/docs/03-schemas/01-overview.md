---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component:

```rust
use filament::Page;
use filament::schemas::{Section, Text};

Page::new("dashboard")
    .schema([Section::new("Welcome")
        .schema([Text::new("Choose a page from the navigation to get started.")])])
```

Filament provides these components:

- [Sections](sections) group components under a heading.
- [Actions](../actions/overview) navigate, run server methods or open modal editors.
- [Infolist entries](../infolists/overview) display labelled, read-only values.
- [Text](primes) shows a paragraph, with `Text::new("...")`. Change it with `content()`. It has the `key()`, `hidden()` and `visible()` methods a section has.
- [Unordered lists](primes#showing-an-unordered-list) show components as bulleted items.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components).

## Mixing component types

Every component converts into `Component`, which `schema()` methods accept. A list holding components of different types needs `.into()`, or `Component::from()`, on each:

```rust
use filament::forms::{Select, TextInput};
use filament::schemas::{Component, Section};

Section::new("General")
    .schema([
        Component::from(TextInput::new("site_name")),
        Component::from(
            Select::new("country")
                .options([("gb", "United Kingdom")]),
        ),
    ])
```

## Setting columns

Call `columns()` and `gap()` on a section, unordered list, form, repeater or custom component to arrange its immediate children. For example, `columns(2)` puts these fields side by side at viewport widths of 64rem and above. On narrower screens they stack in one column:

```rust
use filament::forms::TextInput;
use filament::schemas::{Gap, Section};

Section::new("Address")
    .columns(2)
    .gap(Gap::Compact)
    .schema([
        TextInput::new("city"),
        TextInput::new("country"),
    ])
```

Each schema starts with one column and the usual spacing. Nested schemas and named slots have independent layouts. On a repeater, these methods arrange the fields inside each item, not the list of items. `Text` doesn't accept a child layout.

You can also set `columns()` and `gap()` on a `Schema` and pass it to `schema()`. Use this approach for a page's layout or to reuse a layout by cloning the `Schema`. A schema doesn't add a key or state path. It inherits its [subject](../forms/subjects) unless you set `subject()` on it. Each form still owns its state and persistence independently.

Each setting on the component overrides only the matching setting on the `Schema`, even if you call `schema()` later or return the `Schema` from a callback. For example, calling `columns(1)` on a section forces one column but keeps the schema's gap. The last call to each method wins, including `gap(Gap::Default)` to restore the usual spacing.

### Spanning columns at different widths

Use `column_span()` on a component to set how many columns it occupies in its parent schema. You can set both counts and spans at specific breakpoints. This contact form has one column by default, two from 48rem and four from 80rem:

```rust
use filament::forms::{Form, TextInput};
use filament::schemas::{Breakpoint, Gap, Span};

Form::new("contact")
    .columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 4)])
    .gap(Gap::Compact)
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

At `Md` the email field fills its own row. At `Xl` it shares a row with both names. `column_span_full()` gives the street address a full row at every width. You can also call these methods on the form itself to set its width in the surrounding schema.

Each setting starts at one and applies from the specified viewport width until you override it at a larger breakpoint. Use `Breakpoint::Default` for all widths, `Sm` for 40rem, `Md` for 48rem, `Lg` for 64rem, `Xl` for 80rem or `TwoXl` for 96rem. A single number, such as `column_span(2)`, applies from `Lg`. A component never spans more columns than its parent has.

Each call replaces the previous setting, including all its breakpoints. Use `columns(1)` or `column_span(1)` to reset it, or specify one at a breakpoint to switch back to a single column from that width. Both methods panic for zero counts or empty breakpoint arrays.

### Adjusting the gap

Use `gap(Gap::Compact)` to halve the usual spacing between rows and columns, `gap(Gap::None)` to remove it, or `gap(Gap::Default)` to restore it. The gap applies even in a single column.

Columns, spans and gaps take fixed values. To change the layout with form state, return a `Schema` from a [schema callback](#working-out-components-from-the-forms-state).

## Setting component keys

A component's key addresses it on its page: the browser uses it to call the component's [methods](custom-components#adding-methods) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Keys nest. A component's absolute key is the keys of the keyed components around it, each followed by a `.`, and then its own:

```rust
use filament::forms::{Form, TextInput};
use filament::schemas::Section;

// The text input's absolute key is `settings.billing.city`.
Form::new("settings")
    .schema([Section::new("Billing")
        .key("billing")
        .schema([TextInput::new("city")])])
```

- A form's key is the one you pass to `Form::new()`. A form needs one, so the panel reports an empty key when the app starts.
- A field's key is its name, unless you set another with `key()`.
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Two components with the same absolute key couldn't be told apart, so the panel reports them when the app starts.

## Nesting state

A field's state path says where its value lives in its form's state. It's the field's name, after the state paths of the components around it, and starts again at each form:

```rust
use filament::forms::{Form, TextInput};
use filament::schemas::Section;

// The text input's state path is `address.city`.
Form::new("settings")
    .schema([Section::new("Address")
        .state_path("address")
        .schema([TextInput::new("city")])])
```

The form's values, the values your submit handler receives, the values your callbacks read, and the validation errors all use state paths. With `state_path("address")`, the submit handler receives `{ "address": { "city": "York" } }`.

The same section also nests [read-only entries](../infolists/overview#sharing-a-subject-and-nesting-entries). A `city` entry reads `address.city` from an inherited JSON subject, even outside a form. Binding a new subject on the section or its schema makes the entry read `city` from that subject instead, without changing the field's path.

Keys and state paths are separate on purpose: a section can nest the state of its fields without changing their keys, or have a key without nesting their state.

Keys and state paths are fixed configuration, not closures or expressions.

### Sharing a state path between fields

Two fields may share a state path when their keys differ, such as variants of a field shown one at a time:

```rust
use filament::expression::state;
use filament::forms::{Select, TextInput};
use filament::schemas::Component;

[
    Component::from(
        TextInput::new("contact")
            .key("contact_email")
            .email()
            .visible(state("method").is("email")),
    ),
    Component::from(
        Select::new("contact")
            .key("contact_team")
            .options([("sales", "Sales"), ("support", "Support")])
            .visible(state("method").is("team")),
    ),
]
```

Each field runs its own hook. A field whose state path holds another's, such as `address` and `address.city`, is reported when the app starts.

## Hiding components

You may hide a section, text or a custom component using the `hidden()` method:

```rust
use filament::schemas::Section;

Section::new("Advanced")
    .hidden(true)
```

A hidden component keeps its place in the schema. Filament skips its content and child-schema callbacks when rendering, and you can't call its methods while it's hidden.

By default, hidden fields don't submit. A [repeater](../forms/repeater) that opts in with `submitted_when_hidden(true)` is an exception: Filament resolves its item schemas even while hidden, including nested items. This lets server callbacks read the same protected values when filling, editing and submitting the form. A conditional opt-in also needs these values to evaluate the condition. Filament still withholds the hidden items from the browser.

<DynamicSetting language="rust" methods="hidden() visible()" expressions="browser" />

For example, choose visibility from the current account type:

```rust
use filament::Context;
use filament::schemas::Section;

Section::new("Company")
    .visible(|context: Context| async move {
        Ok(context.get_string("billing_type").as_deref() == Some("company"))
    })
```

A custom component has the same methods, as the [custom components documentation](custom-components#hiding-and-disabling-a-custom-component) explains.

> [!WARNING]
> The form's state comes from the browser, so decide what a user may see or change from the request, as [authorizing users](../security/authorizing-users) explains.

## Disabling components

You may disable every field inside a section, or a custom component, using the `disabled()` method:

```rust
use filament::schemas::Section;

Section::new("Billing")
    .disabled(true)
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`.

<DynamicSetting language="rust" methods="disabled()" expressions="browser" />

A form nested inside an expression-disabled section does not follow that outer expression in the browser. The server still refuses its submission. Put the expression on fields inside the form, or use a closure on the outer section.

## Working out components from the form's state

The same `schema()` method on a section, unordered list or custom component accepts an array, a vector, a `Schema`, or an async closure that returns `Vec<Component>` or `Schema`. It doesn't accept expressions. Use a closure to work out the components from the form's state, such as different fields for each type of account:

```rust
use filament::Context;
use filament::forms::{Select, TextInput};
use filament::schemas::{Component, Section};

Section::new("Billing")
    .key("billing")
    .schema(|context: Context| async move {
        let mut fields = vec![Component::from(
            Select::new("billing_type")
                .options([("person", "Person"), ("company", "Company")])
                .live(true),
        )];

        if context.get_string("billing_type").as_deref() == Some("company") {
            fields.push(
                TextInput::new("company_name")
                    .required(true)
                    .into(),
            );
        }

        Ok(fields)
    })
```

Make the fields it reads [`live()`](../forms/live-updates) to show the change at once.

To vary the [layout](#setting-columns) with the form's state, return a `Schema` instead of the vector. Leave the setting you want to vary off the section itself.

The last `schema()` call replaces the previous configuration. Page and form schemas accept fixed arrays, vectors or `Schema` values only; use a section inside them for request-dependent children.

<DynamicSetting language="rust" methods="schema()" expressions="none" />

[Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept closures, resolved inside each item.

A field that appears uses its default only if it has no value to fill. When editing a [persisted record](../forms/persistence#mapping-allowed-attributes), Filament checks the stored attribute before using the default. A field that disappears leaves the form's state, validation and submission.

Filament can't check the components returned by a closure when the app starts, so two with the same key fail the request instead.
