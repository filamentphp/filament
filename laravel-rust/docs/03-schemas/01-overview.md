---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component:

```rust
use filament::Page;
use filament::schemas::Section;

Page::new("dashboard")
    .content([Section::new("Welcome")
        .schema(["Choose a page from the navigation to get started."])])
```

You may mix strings, [`HtmlString`](primes#rendering-html) values and components in a schema. Each string becomes a [`Text`](primes) component and stays plain text unless you use `HtmlString`.

Filament provides these components:

- [Sections](sections) group components under a heading.
- [Tabs](tabs) show one panel of components at a time.
- [Callouts](callouts) highlight instructions or feedback.
- [Empty states](empty-states) explain why there's no content and what to do next.
- [Charts](charts) show values and trends across one or more datasets.
- [Stats](stats) show labelled values with descriptions and small trend charts.
- [Inbox](inbox) shows outstanding work by person or group.
- The [collaboration center](collaboration-center) brings page and record discussions together.
- [Actions](../actions/overview) navigate, run server methods or open modal editors.
- [Infolist entries](../infolists/overview) display labelled, read-only values.
- [Text](primes) shows a paragraph.
- [Icons](primes#showing-an-icon) display a single icon with an optional tooltip.
- [Images](primes#showing-an-image) display pictures with alternative text.
- [Unordered lists](primes#showing-an-unordered-list) show components as bulleted items.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components), and arrange components in columns with [layouts](layouts).

Schema components live in `filament::schemas`; forms and fields live in `filament::forms`.

Use an array or a `Vec` for items of the same type, or a tuple for up to 16 items of different types. For a mixed vector, start with `Component::from()` so Rust can infer the type for subsequent `.into()` calls.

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

- A form's key is the one you pass to `Form::new()`, unless you replace it with `key()`.
- A field's key is its name, unless you set another with `key()`.
- An entry uses its name when it needs a key, such as for slots, polling or [lazy loading](../infolists/overview#loading-entry-state-lazily).
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Filament rejects two components with the same absolute key.

## Lazy loading a child schema

By default, Filament renders the whole schema when the page loads. To render a child schema when it comes into view, give its parent a [key](#setting-component-keys) and use `lazy_loaded(true)` on the child schema:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;
use filament::Schema;

Section::new("Customer details")
    .key("customerDetails")
    .schema(
        Schema::new([
            TextInput::new("name")
                .required(true),
            TextInput::new("email")
                .email(),
        ])
        .lazy_loaded(true),
    )
```

The heading appears immediately. The body waits until the section is open and the loading indicator enters the viewport. Nested lazy schemas load independently. If loading fails temporarily, the user can retry.

Filament still builds the form's field definitions, fills defaults, validates and submits the fields even if the user never opens the section. A validation error loads the affected schema so the user can correct it. Forms using `submit_directly()` do not support lazy loading.

If a modal uses `fill()` to populate a field when it opens, Filament renders the schemas containing that field and its form at opening time. Other lazy schemas still wait until they come into view.

### Customizing the loading placeholder

Use `loading_placeholder()` to replace the spinner with decorative HTML. Use `without_loading_placeholder()` to restore the default, or return `None` from a callback instead of `Some(html)`:

```rust
use filament::forms::TextInput;
use filament::{HtmlString, Schema};

Schema::new([TextInput::new("name")])
    .lazy_loaded(true)
    .loading_placeholder(HtmlString::new("<div class=\"customer-skeleton\"></div>"))
```

Use `div`, `span`, `p`, `strong`, `em` or `br` elements and style them with CSS classes. Filament removes other elements and inline styles, and announces loading separately to screen readers.

## Lazy loading a read-only component

To delay a read-only component's display data, give it a key and use `lazy_loaded(true)` on the component itself. Filament still resolves the schema structure to find fields and route component methods. Put expensive queries in the callback that supplies the displayed value, outside the callback that builds the schema:

```rust
use std::time::Duration;

use filament::schemas::Text;

Text::new(|_| async { Ok(laravel::now().strftime("%H:%M:%S").to_string()) })
    .key("updatedTime")
    .lazy_loaded(true)
    .poll(Duration::from_secs(10))
```

Each load runs the page's middleware. Authorize the data you read in the callback. The component and its descendants must be read-only, as for [polling](polling).

For repeated display items, use `lazy_loaded()` on the collection itself or [load an entry's state lazily](../infolists/overview#loading-entry-state-lazily) inside each item.

Use `lazy_loading_placeholder()` on the component to customize its loading indicator. It accepts the same decorative HTML as a child schema's `loading_placeholder()`. Use `without_lazy_loading_placeholder()` to restore the default indicator.

On a component or child schema, use `lazy_loaded(false)` to restore eager loading.

<DynamicSetting language="rust" methods="lazy_loaded() loading_placeholder() lazy_loading_placeholder()" expressions="none" />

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

Explicit keys and state paths are independent and take fixed values. A section's state path contributes to its [inferred key](sections#setting-a-sections-key).

### Sharing a state path between fields

Two fields may share a state path when their keys differ and they use the same browser state format, such as variants of a field shown one at a time. Components of different types share a schema as a tuple:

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

To work out the components of a section, unordered list or custom component from the form's state, pass a closure to `schema()`. It may return an array, a vector, a tuple or a `Schema`:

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

To change only the layout, use [dynamic grid settings](layouts#changing-the-grid-with-form-state). If your closure also changes the components, you may return a `Schema` instead of the vector. Settings on the section override those on the returned schema.

Page and form schemas take fixed components only, so put a section inside them for components that change.

<DynamicSetting language="rust" methods="schema()" expressions="none" />

A field that appears starts with its [default](../forms/overview#setting-the-default-value-of-a-field), or its stored attribute when editing a [persisted record](../forms/persistence#mapping-allowed-attributes), and a field that disappears leaves the form's state, validation and submission. [Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept closures, resolved inside each item.
