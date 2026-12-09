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
- Text shows a paragraph, with `Text::new("...")`. Change it with `content()`. It has the `key()`, `hidden()` and `visible()` methods a section has.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components).

<DynamicSetting language="rust" methods="content()" expressions="browser" />

## Coloring text

You may set a text's semantic color using `color()`:

```rust
use filament::Color;
use filament::schema::Text;

Text::new("Published")
    .color(Color::Success)
```

Choose `Color::Gray` (the default), `Color::Primary`, `Color::Success`, `Color::Info`, `Color::Warning`, or `Color::Danger`. Gray keeps the ordinary text color. The other colors use the theme's palettes, with shades for light and dark mode. Color changes presentation only; include meaningful text rather than conveying a status through color alone.

<DynamicSetting language="rust" methods="color()" expressions="browser" />

For example, you may change the color when a field's value changes:

```rust
use filament::Color;
use filament::expression::{state, when};
use filament::schema::Text;

Text::new("Publication status")
    .color(when(state("status").is("published"), Color::Success, Color::Warning))
```

You may also register custom singles, light/dark pairs and palettes on a page. Select the registration's `color()` through the same setter; see [registering colors](../../../ui/docs/06-colors.md) for the typed API, stylesheet variables and contrast boundaries.

An application that overrides the theme's palettes must preserve readable contrast against its backgrounds. See the [shared UI text props](../../../ui/docs/02-pages-and-schemas.md#receiving-text-props) for the frontend contract.

## Sizing and weighting text

You may set the font size and weight independently:

```rust
use filament::schema::{Text, TextSize, TextWeight};

Text::new("Publication summary")
    .size(TextSize::Lg)
    .weight(TextWeight::Semibold)
```

Sizes are `TextSize::Xs`, `Sm`, `Md`, `Lg`, and `Xl`. Weights are `TextWeight::Normal`, `Medium`, `Semibold`, and `Bold`. Without an explicit size or weight, ordinary text uses the theme's body size and normal weight, while badges use its caption size and medium weight.

<DynamicSetting language="rust" methods="size() weight()" expressions="browser" />

## Showing text as a badge

You may present text as a noninteractive badge:

```rust
use filament::Color;
use filament::schema::Text;

Text::new("Published")
    .color(Color::Success)
    .badge(true)
```

The badge uses the shared badge typography unless you set `size()` or `weight()` explicitly. Gray badges use the theme's neutral badge colors. A badge is not a button or link, adds no keyboard stop, and does not announce updates as a live region. Content remains escaped text. Use an action when the user needs to do something.

The `badge()` setting defaults to `false`. Pass `false` to return to ordinary text.

<DynamicSetting language="rust" methods="badge()" expressions="browser" />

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

## Setting columns

Pass a `Schema` to any `schema()` method to configure its presentation. `Schema::new()` takes a collection of components, and `columns()` takes a positive integer, defaulting to one:

```rust
use filament::Schema;
use filament::forms::TextInput;
use filament::schema::Section;

Section::new("Address")
    .schema(Schema::new([
        TextInput::new("city"),
        TextInput::new("country"),
    ]).columns(2))
```

Columns apply at viewport widths of 64rem and above; narrower screens use one column. Arrays and vectors remain shorthand for a one-column schema. Columns arrange immediate children; nested schemas configure their layout independently. On a repeater, columns arrange the fields inside each item, not the list of items.

A `Schema` is reusable configuration: clone it when using the same collection in several places. It doesn't introduce a key, state path, subject, execution boundary or persistence scope. Each form still owns its state and persistence independently.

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

- A form's key is the one you pass to `Form::new()`. A form needs one, so the panel reports an empty key when the app starts.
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

Keys and state paths are fixed configuration, not closures or expressions.

### Sharing a state path between fields

Two fields may share a state path when their keys differ, such as variants of a field shown one at a time:

```rust
use filament::expression::state;
use filament::forms::{Select, TextInput};
use filament::schema::Component;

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
use filament::schema::Section;

Section::new("Advanced")
    .hidden(true)
```

A hidden component and everything inside it don't render: their fields aren't validated or submitted, and their methods can't be called. It keeps its place, so it shows there again when it stops being hidden.

<DynamicSetting language="rust" methods="hidden() visible()" expressions="browser" />

For example, choose visibility from the current account type:

```rust
use filament::Context;
use filament::schema::Section;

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
use filament::schema::Section;

Section::new("Billing")
    .disabled(true)
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`.

<DynamicSetting language="rust" methods="disabled()" expressions="browser" />

A form nested inside an expression-disabled section does not follow that outer expression in the browser. The server still refuses its submission. Put the expression on fields inside the form, or use a closure on the outer section.

## Working out components from the form's state

The same `schema()` method on a section or custom component accepts an array, a vector, a `Schema`, or an async closure that returns `Vec<Component>` or `Schema`. It doesn't accept expressions. Use a closure to work out the components inside a section or custom component from the form's state, such as different fields for each type of account:

```rust
use filament::Context;
use filament::forms::{Select, TextInput};
use filament::schema::{Component, Section};

Section::new("Billing")
    .key("billing")
    .schema(|context: Context| async move {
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

Make the fields it reads [`live()`](../forms/live-updates) to show the change at once.

Return a `Schema` instead of the vector to set columns along with its components, such as `Ok(Schema::new(fields).columns(2))` after importing `filament::Schema`.

The last `schema()` call replaces the previous configuration, including when you switch between fixed components and closures. Replaced callbacks never run. Page and form schemas accept fixed arrays, vectors or `Schema` values only; use a section inside them for request-dependent children. Callbacks aren't run during startup checks.

<DynamicSetting language="rust" methods="schema()" expressions="none" />

This support applies to sections and custom components. [Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept closures, resolved inside each item. Page and form schemas stay fixed.

A field that appears starts with its default, and one that disappears leaves the form's state, validation and submission. The components it returns can't be checked when the app starts, so two with the same key fail the request instead.
