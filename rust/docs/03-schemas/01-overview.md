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
- Text shows a paragraph, with `Text::new("...")`. Its `content()` method also takes a closure or a [condition](#working-out-settings-from-the-forms-state).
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
use filament::expr::state;
use filament::forms::{Select, TextInput};
use filament::schema::Component;

[
    Component::from(
        TextInput::new("contact")
            .key("contact_email")
            .email()
            .visible(state("method").eq("email")),
    ),
    Component::from(
        Select::new("contact")
            .key("contact_team")
            .options([("sales", "Sales"), ("support", "Support")])
            .visible(state("method").eq("team")),
    ),
]
```

Each field runs its own hook. A field whose state path holds another's, such as `address` and `address.city`, is reported when the app starts.

## Hiding components

You may hide a section, or a custom component, using the `hidden()` method:

```rust
use filament::schema::Section;

Section::new("Advanced")
    .hidden(true)
```

A hidden component and everything inside it don't render: their fields aren't validated or submitted, and their methods can't be called. It keeps its place, so it shows there again when it stops being hidden.

The `hidden()` method, and its opposite `visible()`, also take a closure, which works out the value each time the form renders, submits or runs a method, or a [condition](#working-out-settings-from-the-forms-state), which the browser follows as the user types:

```rust
use filament::Context;
use filament::schema::Section;

Section::new("Company")
    .visible(|context: Context| async move {
        Ok(context.get_string("billing_type").as_deref() == Some("company"))
    })
```

A custom component has the same methods, as the [custom components documentation](custom-components#hiding-and-disabling-a-custom-component) explains.

## Disabling components

You may disable every field inside a section, or a custom component, using the `disabled()` method, which also takes a closure or a [condition](#working-out-settings-from-the-forms-state):

```rust
use filament::schema::Section;

Section::new("Billing")
    .disabled(true)
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`.

> [!WARNING]
> The form's state comes from the browser, so when disabling protects values, decide from `context.request()` in a closure, such as the user's permissions, not from the form's state or a condition.

## Working out settings from the form's state

Each setting's method takes one of three forms:

- A fixed value, such as `label("Full name")` or `required(true)`.
- A closure, `|context: Context| async move { Ok(value) }`, which the server runs each time the form renders, validates and submits. It reads the request and the form's state through the [`Context`](../forms/overview#field-callbacks). The setter accepts several forms, so the closure's argument needs its type, `Context`.
- A condition, a `filament::expr::Expr`, built from the form's state, which both the server and the browser evaluate.

The browser follows a condition as the user types, without a request, and the server applies the same rule each time it renders, validates and submits, so the two agree. Here the contact field's label, input type and requirement follow the "Contact by" select, and the "Agency" section shows once the agency is filled in:

```rust
use filament::expr::{case, state, switch, when};
use filament::forms::{InputType, Select, TextInput};
use filament::schema::{Component, Section};

Section::new("Contact").schema([
    Component::from(
        Select::new("contact_by")
            .label("Contact by")
            .options([("email", "Email"), ("phone", "Phone")])
            .default("email"),
    ),
    Component::from(
        TextInput::new("contact")
            .label(when(state("contact_by").eq("phone"), "Phone number", "Email address"))
            .input_type(switch(state("contact_by"), InputType::Email, [case("phone", InputType::Tel)]))
            .required(state("contact_by").filled()),
    ),
    Component::from(TextInput::new("agency").helper_text("Fill in to add its contact.")),
    Component::from(
        Section::new("Agency")
            .visible(state("agency").filled())
            .schema([TextInput::new("agency_contact").required(true)]),
    ),
])
```

None of these fields needs to be [live](../forms/live-updates): the browser updates the label, the input type, the required marker and the section on its own, and the server validates `agency_contact` only while the section is visible.

Use a condition when the setting depends only on the form's values. Use a closure when it needs anything else, such as the request, the user's permissions, the database or the time, and make the fields it reads [`live()`](../forms/live-updates) so the form renders again when they change.

A condition reads only the form's state and the values written into it. You may write in a value the server worked out, such as one a [`schema_using()`](#working-out-components-from-the-forms-state) callback read from the request, with `filament::expr::value()`.

> [!WARNING]
> A component that a condition hides is still sent to the browser, with its props and the components inside it, since the browser needs them to show it again. Hide what the user mustn't see with a closure, which leaves it out of the page. The form's state comes from the browser, so never protect a value with a condition: decide from `context.request()` in a closure.

### Building conditions

You may read a value from the form's state with `state()`, passing a state path relative to the component's container, as `context.get()` reads it: each leading `../` leaves one level, such as a [repeater](../forms/repeater) item, and a leading `/` starts from the form. `value()` is a fixed value, which must serialize to JSON. A repeater's value reads as the list of its item keys.

Read fields' values with `state()`. A path that holds no field, such as the state path of a section around some fields, reads as an object on the server but as `null` in the browser, which keeps each field's value on its own.

Each of these compares a value and returns an `Expr<bool>`:

- `eq(value)` holds when the value is the same JSON, without converting between types, so `"1"` doesn't equal `1`. Numbers compare by value, so `1` equals `1.0`.
- `eq_state(path)` holds when the value equals the one at another state path.
- `one_of(values)` holds when the value equals one of them, or, for a list, such as a multiple select's, when it holds one of them.
- `gt(number)` and `lt(number)` hold when the value is a number greater or less than `number`, an `f64` such as `17.0`, or text written as one, such as a text input's `"12.5"`. Anything else is never greater or less.
- `filled()` holds when the value isn't blank, and `blank()` when it is. `null`, text of only whitespace, and an empty list or object are blank, as for a required field.
- `is_true()` holds when the value is `true`.

You may combine conditions with `!`, `all()`, which holds when every condition does, and `any()`, which holds when at least one does:

```rust
use filament::expr::{all, state};
use filament::forms::TextInput;

TextInput::new("vat_number")
    .visible(all([
        state("billing_type").eq("company"),
        !state("country").one_of(["fr", "gb"]),
    ]))
```

You may work out a value other than a `bool` with `when()`, which returns its second argument while the condition holds and its third otherwise, or `switch()`, which returns the value of the first `case()` whose value the subject equals, as `eq()` compares them, or the default it takes after the subject. The values must have the same type:

```rust
use filament::expr::{case, state, switch};
use filament::forms::TextInput;

TextInput::new("contact")
    .placeholder(switch(state("contact_by"), "", [
        case("email", "you@example.com"),
        case("phone", "+44 20 7946 0000"),
    ]))
```

### Where conditions are followed

The browser follows conditions on the settings a component sends it, as the user types: a field's label, helper text, and whether it's required, disabled or hidden, a section's heading and description and whether it's hidden or disabled, a text's content, a [text input](../forms/text-input)'s type, placeholder, prefix, suffix and maximum length, a [select](../forms/select)'s options, placeholder and whether it's searchable or multiple, a [repeater](../forms/repeater)'s add button label, and the props a [custom field](../forms/custom-fields#adding-settings) sends with `Props::prop()`.

Settings that only the server reads evaluate a condition on the server only, each time it needs them, from the state it has: a field's default value, a repeater's and a form's maximum number of items, a form's submit button label, and the keys a field [renders again](../forms/live-updates#rendering-only-some-components-again).

> [!WARNING]
> A [form](../forms/overview) inside a section that a condition disables doesn't follow that condition in the browser, since its fields only read its own values. The server still disables it, and refuses its submit, so the user sees the change once the page renders again. Disable it with a callback, or put the condition on the inner form's fields.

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
                .live(true),
        )];

        if context.get_string("billing_type").as_deref() == Some("company") {
            fields.push(TextInput::new("company_name").required(true).into());
        }

        Ok(fields)
    })
```

Make the fields it reads [`live()`](../forms/live-updates) to show the change at once. A field that appears starts with its default, and one that disappears leaves the form's state, validation and submission. The components it returns can't be checked when the app starts, so two with the same key fail the request instead.

> [!WARNING]
> The values the callback reads come from the browser, so a user can make any of its branches appear, submit its fields and call their methods. Decide what the user may change from `context.request()`, never from the form's state alone.
