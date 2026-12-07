---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component. Each component is sent to the browser as a node with a `type`, which selects the React component that renders it, that component's props, and the nodes of any components inside it:

```rust
use filament::Page;
use filament::schema::{Section, Text};

Page::new("dashboard").schema([Section::new("Welcome")
    .schema([Text::new("Choose a page from the navigation to get started.")])])
```

Filament provides these components:

- [Sections](sections) group components under a heading.
- Text shows a paragraph, with `Text::new("...")`, or works it out each time the page renders with `content_using()`.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components).

## Mixing component types

Every component converts into `Component`, which `schema()` methods accept. A list holding components of different types needs `.into()`, or `Component::from()`, on each:

```rust
use filament::forms::{Select, TextInput};
use filament::schema::{Component, Section};

Section::new("General").schema([
    Component::from(TextInput::new("site_name")),
    Component::from(Select::new("country").options([("gb", "United Kingdom")])),
])
```

## Keys

A component's key addresses it on its page: the browser uses it to call the component's [methods](custom-components#adding-methods) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Keys nest. A component's absolute key is the keys of the keyed components around it, each followed by a `.`, and then its own:

```rust
use filament::forms::{Form, TextInput};
use filament::schema::Section;

// The text input's absolute key is `settings.billing.city`.
Form::new("settings").schema([Section::new("Billing")
    .key("billing")
    .schema([TextInput::new("city")])])
```

- A form's key is the one you pass to `Form::new()`.
- A field's key is its name, unless you set another with `key()`.
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Two components with the same absolute key couldn't be told apart, so the panel reports them when the app starts.

## State paths

A field's state path says where its value lives in its form's state. It's the field's name, after the state paths of the components around it, and starts again at each form:

```rust
use filament::forms::{Form, TextInput};
use filament::schema::Section;

// The text input's state path is `address.city`.
Form::new("settings").schema([Section::new("Address")
    .state_path("address")
    .schema([TextInput::new("city")])])
```

The form's values, the values your submit handler receives, the values your callbacks read, and the validation errors all use state paths. With `state_path("address")`, the submit handler receives `{ "address": { "city": "York" } }`.

Keys and state paths are separate on purpose: a section can nest the state of its fields without changing their keys, or have a key without nesting their state.

### Sharing a state path between fields

Two fields may share a state path when their keys differ, such as variants of a field shown one at a time:

```rust
use filament::forms::{Select, TextInput};
use filament::schema::Component;

[
    Component::from(
        TextInput::new("contact")
            .key("contact_email")
            .email()
            .visible_using(|context| async move {
                Ok(context.get_string("method").as_deref() == Some("email"))
            }),
    ),
    Component::from(
        Select::new("contact")
            .key("contact_team")
            .options([("sales", "Sales"), ("support", "Support")])
            .visible_using(|context| async move {
                Ok(context.get_string("method").as_deref() == Some("team"))
            }),
    ),
]
```

Each field runs its own hook. A field whose state path holds another's, such as `address` and `address.city`, is reported when the app starts.

## Hiding components

You may hide a section, or a custom component, using the `hidden()` method:

```rust
use filament::schema::Section;

Section::new("Advanced")
    .hidden()
```

A hidden component and everything inside it don't render: their fields aren't validated or submitted, and their methods can't be called. It keeps its place, so it shows there again when it stops being hidden.

As well as a fixed value, `hidden()` has a `hidden_using()` twin, and its opposite `visible_using()`, which take a callback to work it out each time the form renders, submits or runs a method:

```rust
use filament::schema::Section;

Section::new("Company")
    .visible_using(|context| async move {
        Ok(context.get_string("billing_type").as_deref() == Some("company"))
    })
```

## Disabling components

You may disable every field inside a section, or a custom component, using the `disabled()` method, with its `disabled_using()` twin:

```rust
use filament::schema::Section;

Section::new("Billing")
    .disabled()
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`.

> [!WARNING]
> The form's state comes from the browser, so when disabling protects values, decide from `context.request()`, such as the user's permissions, not from the form's state.

## Working out components from the form's state

You may work out the components inside a section, or a custom component, from the form's state using the `schema_using()` method, such as different fields for each type of account:

```rust
use filament::forms::{Select, TextInput};
use filament::schema::{Component, Section};

Section::new("Billing")
    .key("billing")
    .schema_using(|context| async move {
        let mut fields = vec![Component::from(
            Select::new("billing_type")
                .options([("person", "Person"), ("company", "Company")])
                .live(),
        )];

        if context.get_string("billing_type").as_deref() == Some("company") {
            fields.push(TextInput::new("company_name").required().into());
        }

        Ok(fields)
    })
```

Make the fields it reads [`live()`](../forms/live-updates) to show the change at once. A field that appears starts with its default, and one that disappears leaves the form's state, validation and submission. The components it returns can't be checked when the app starts, so two with the same key fail the request instead.

> [!WARNING]
> The values the callback reads come from the browser, so a user can make any of its branches appear, submit its fields and call their methods. Decide what the user may change from `context.request()`, never from the form's state alone.
