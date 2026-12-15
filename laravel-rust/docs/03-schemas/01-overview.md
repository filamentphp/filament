---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component:

```rust
use filament::Page;
use filament::schemas::{Section, Text};

Page::new("dashboard")
    .content([Section::new("Welcome")
        .schema([Text::new("Choose a page from the navigation to get started.")])])
```

Filament provides these components:

- [Sections](sections) group components under a heading.
- [Actions](../actions/overview) navigate, run server methods or open modal editors.
- [Infolist entries](../infolists/overview) display labelled, read-only values.
- [Text](primes) shows a paragraph.
- [Unordered lists](primes#showing-an-unordered-list) show components as bulleted items.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components).

Schema components live in `filament::schemas`; forms and fields live in `filament::forms`.

## Setting columns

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

### Spanning columns at different widths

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

`column_span_full()` spans every column at every width. You may also call these methods on the form itself to set its width in the schema around it.

The breakpoints are `Breakpoint::Default` for all widths, `Sm` for 40rem, `Md` for 48rem, `Lg` for 64rem, `Xl` for 80rem and `TwoXl` for 96rem, and each value applies until a larger breakpoint overrides it. A single number, such as `column_span(2)`, applies from `Lg`, with one column below it.

Each call replaces the previous setting, including all its breakpoints.

### Adjusting the gap

To halve the spacing between components, use `dense(true)`. To remove it, use `gap(false)`.

Columns, spans and gaps take fixed values. To change them with the form's state, return a `Schema` from a [schema callback](#working-out-components-from-the-forms-state).

## Setting component keys

The browser uses a component's key to call its [methods](custom-components) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Its absolute key joins the keys of the keyed components around it and its own key with `.`:

```rust
use filament::forms::{Form, TextInput};
use filament::schemas::Section;

// The text input's absolute key is `settings.billing.city`.
Form::new("settings")
    .schema([Section::new("Billing")
        .key("billing")
        .schema([TextInput::new("city")])])
```

- A form's key is the one you pass to `Form::new()`.
- A field's key is its name, unless you set another with `key()`.
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Filament rejects two components with the same absolute key.

## Nesting state

A field's state path is where its value lives in its form's state. It's the field's name, after the state paths of the components around it:

```rust
use filament::forms::{Form, TextInput};
use filament::schemas::Section;

// The text input's state path is `address.city`.
Form::new("settings")
    .schema([Section::new("Address")
        .state_path("address")
        .schema([TextInput::new("city")])])
```

The form's values, callbacks and validation errors all use state paths, so with `state_path("address")` the submit handler receives `{ "address": { "city": "York" } }`. Fields and forms have no `state_path()`.

The section also nests [read-only entries](../infolists/overview#sharing-a-subject-and-nesting-entries), so a `city` entry reads `address.city` from an inherited JSON subject, even outside a form. If you bind a new subject on the section or its schema, the entry reads `city` from that subject instead.

Keys and state paths are independent of each other, and take fixed values, not callbacks or expressions.

### Sharing a state path between fields

Two fields may share a state path when their keys differ, such as variants of a field shown one at a time. Components of different types share a schema as a tuple:

```rust
use filament::Schema;
use filament::expression::state;
use filament::forms::{Select, TextInput};

Schema::new((
    TextInput::new("contact")
        .key("contact_email")
        .email()
        .visible(state("method").is("email")),
    Select::new("contact")
        .key("contact_team")
        .options([("sales", "Sales"), ("support", "Support")])
        .visible(state("method").is("team")),
))
```

Each field runs its own hook.

Anything that takes a schema accepts a tuple of up to 16 components. For a longer list, or one you build up in a `Vec`, convert each component with `Component::from()` or `.into()`.

## Hiding components

You may hide a section, text or a custom component using the `hidden()` method:

```rust
use filament::schemas::Section;

Section::new("Advanced")
    .hidden(true)
```

Filament doesn't render a hidden component's content, and you can't call its methods while it's hidden.

<DynamicSetting language="rust" methods="hidden() visible()" expressions="browser" />

For example, to show a section only for companies:

```rust
use filament::Context;
use filament::schemas::Section;

Section::new("Company")
    .visible(|context: Context| async move {
        Ok(context.get("billing_type") == "company")
    })
```

A custom component has the same methods, as the [custom components documentation](custom-components) explains.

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

## Working out components from the form's state

To work out the components of a section, unordered list or custom component from the form's state, pass a closure to `schema()`. It returns a `Vec<Component>` or a `Schema`:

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

        if context.get("billing_type") == "company" {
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

Page and form schemas take fixed components only, so put a section inside them for components that change.

<DynamicSetting language="rust" methods="schema()" expressions="none" />

A field that appears starts with its [default](../forms/overview#setting-the-default-value-of-a-field), or its stored attribute when editing a [persisted record](../forms/persistence#mapping-allowed-attributes), and a field that disappears leaves the form's state, validation and submission. [Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept closures, resolved inside each item.
