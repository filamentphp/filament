---
title: Sections
---

## Introduction

A section groups components under a heading:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("General")
    .schema([TextInput::new("site_name")])
```

## Adding a description

You may set the text shown under the heading using the `description()` method. An empty description is left out:

```rust
use filament::schemas::Section;

Section::new("Billing")
    .description("Invoices are sent to this address.")
```

You may change the heading using the `heading()` method.

<DynamicSetting language="rust" methods="heading() description()" expressions="browser" />

## Setting the heading level

Sections use an `h2` heading by default. Use `heading_level()` with `HeadingLevel::H1` through `HeadingLevel::H6` to match the surrounding document hierarchy. This changes semantics, not typography:

```rust
use filament::schemas::{HeadingLevel, Section};

Section::new("Billing")
    .heading_level(HeadingLevel::H3)
```

<DynamicSetting language="rust" methods="heading_level()" expressions="browser" />

Choose heading levels appropriate to your page; sections do not infer levels from nesting.

## Rendering a headerless card

Pass an empty heading to keep the card without a heading:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("")
    .schema([TextInput::new("reference")])
```

A description can appear without a heading. When heading, description and header schema content are all empty, the entire header is omitted unless the section is collapsible and needs a disclosure button. The card and its fields participate in the form normally.

## Placing the heading beside the content

Use `aside(true)` to place the heading and description beside the content card when the section is at least `64rem` wide. In narrower sections they appear above the card, even on a wide screen:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Billing")
    .description("Choose where invoices are sent.")
    .aside(true)
    .schema([TextInput::new("billing_email")
        .email()])
```

<DynamicSetting language="rust" methods="aside()" expressions="browser" />

Use `aside(false)` to restore the standard card. Without header content or a disclosure button, it renders as a headerless card. Changing presentation does not clear child field values. This setting does not configure columns inside the section.

## Collapsing sections

Use `collapsible(true)` to let the user expand and collapse a section, and `collapsed(true)` to start it collapsed:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Billing")
    .key("billing")
    .collapsible(true)
    .collapsed(true)
    .collapse_persistence_key("billing-preferences")
    .schema([TextInput::new("billing_email").email()])
```

Both flags default to `false`. Each setter replaces only its own setting: `collapsed(true)` does not enable `collapsible()`, and `collapsible(false)` does not reset the initial collapsed state. `collapsed()` is an initial presentation default, not a command that overrides the user's browser choice on every server response.

<DynamicSetting language="rust" methods="collapsible() collapsed() collapse_persistence_key()" expressions="browser" />

The persistence setting accepts a string literal, a `String`, or an `Option<String>`. Callbacks return `Option<String>`, and expressions may return a string or `None`. Use `None` to clear it.

Persistence is opt-in. Give the section an explicit, stable `key()` and a nonempty `collapse_persistence_key()`. The browser scopes that identity by panel ID, page URL pathname and the section's absolute component key; headings never provide identity. Changing the heading does not reset the preference. Use distinct keys for distinct sections, and change the persistence identity when you intentionally want a fresh preference. A `None` (the default) or empty persistence key means no browser storage.

Inside a repeater, the absolute component key includes the item key. If item keys come from list positions, a different record may inherit the preference after you reorder and reload the list. Only persist a per-record preference when the item key stays with the record.

The browser remembers the user's expansion choice in `localStorage` on a best-effort basis. Storage can be unavailable or cleared; it is not server-side or cross-device state. A remembered choice takes precedence over the initial collapsed default. Do not put secrets in persistence identities.

Collapsing is presentation only, not authorization or lazy loading. The server still builds the children, including header and footer schemas, and their fields still fill, validate and submit. Protect sensitive data with server authorization rather than collapsing it.

## Composing headers and footers

Use `header()` to add components below the heading and description, and `footer()` to add components below the body:

```rust
use filament::schemas::{Section, Text};

Section::new("Billing")
    .key("billing")
    .header([Text::new("Monthly plan")
        .key("summary")])
    .schema([Text::new("Your current subscription.")])
    .footer([Text::new("Prices exclude tax.")
        .key("summary")])
```

Both methods accept arrays, vectors, a `Schema` with its own columns, or a server callback returning `Vec<Component>` or `Schema`. The last call replaces that position without changing the others. An empty schema clears it. Put browser expressions on the components, not on the schema itself.

Give sections distinct keys when they share slot names under the same keyed ancestor. Use separate state paths too when their fields have the same name; a key alone does not change state paths.

Header and footer components participate in the enclosing form, including defaults, validation, hooks and methods. Their position adds a level to keys and state paths: the summaries above have keys `billing.header.summary` and `billing.footer.summary`. Inside a section with `state_path("billing")`, a header field named `note` has state path `billing.header.note`; its callback reads `../mode` to reach a body field named `mode`. The `header()` or `footer()` schema callback itself reads the section's child scope, before the position's name is added.

Custom layout components use `slot("name", schema)` through `CustomComponent` or `component_builders!`, and render named content through the [shared registry](../../../ui/docs/03-custom-components.md#rendering-named-slots). Names start with an ASCII letter and contain only ASCII letters, digits, underscores or hyphens. Give body components different keys from slot containers to avoid duplicate absolute keys. Built-in fields, forms and `Text` do not accept named slots.

## Giving a section a key

Sections have no key by default, so they add nothing to the keys of the components inside them. You may give one a key using the `key()` method, which it needs to be [rendered again on its own](../forms/live-updates#rendering-only-some-components-again):

```rust
use filament::schemas::Section;

Section::new("Billing")
    .key("billing")
```

## Nesting the state of fields

Use `state_path()` to nest fields and [entry lookups](../infolists/overview#sharing-a-subject-and-nesting-entries) inside a section. Here a `city` field has the state path `address.city`:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Address")
    .state_path("address")
    .schema([TextInput::new("city")])
```

## Hiding, disabling and working out the components

Sections have `hidden()`, `visible()`, `disabled()` and `schema()`, which the [schemas documentation](overview#hiding-components) explains, including their callback and expression support.

## Running a hook when a field inside changes

You may run a hook after any field inside the section changes using the `after_state_updated()` method. The [live updates documentation](../forms/live-updates#running-a-hook-on-a-component) explains when it runs.
