---
title: Sections
---

## Introduction

A section groups components under a heading:

```rust
use filament::forms::TextInput;
use filament::schema::Section;

Section::new("General").schema([TextInput::new("site_name")])
```

## Adding a description

You may set the text shown under the heading using the `description()` method. An empty description is left out:

```rust
use filament::schema::Section;

Section::new("Billing")
    .description("Invoices are sent to this address.")
```

You may change the heading using the `heading()` method.

<DynamicSetting language="rust" methods="heading() description()" expressions="browser" />

## Setting the heading level

Sections use an `h2` heading by default. Use `heading_level()` with `HeadingLevel::H1` through `HeadingLevel::H6` to match the surrounding document hierarchy. This changes semantics, not typography:

```rust
use filament::schema::{HeadingLevel, Section};

Section::new("Billing")
    .heading_level(HeadingLevel::H3)
```

<DynamicSetting language="rust" methods="heading_level()" expressions="browser" />

Choose heading levels appropriate to your page; sections do not infer levels from nesting.

## Rendering a headerless card

Pass an empty heading to keep the card without a heading:

```rust
use filament::forms::TextInput;
use filament::schema::Section;

Section::new("")
    .schema([TextInput::new("reference")])
```

A description can appear without a heading. When both are empty or whitespace, the entire header is omitted. The card and its fields remain visible and participate in the form normally.

## Placing the heading beside the content

Use `aside(true)` for a settings section with its heading and description beside the content card when the section's available width is at least `64rem` (1024px at the default root font size). Below that width they appear above the card, in the same reading order. This uses a container query, so a section inside a narrow column stays stacked even on a wide screen:

```rust
use filament::forms::TextInput;
use filament::schema::Section;

Section::new("Billing")
    .description("Choose where invoices are sent.")
    .aside(true)
    .schema([TextInput::new("billing_email").email()])
```

<DynamicSetting language="rust" methods="aside()" expressions="browser" />

Use `aside(false)` to restore the standard card. Without header content, it renders as a headerless card. Changing presentation does not clear child field values. This setting does not configure columns inside the section.

## Giving a section a key

Sections have no key by default, so they add nothing to the keys of the components inside them. You may give one a key using the `key()` method, which it needs to be [rendered again on its own](../forms/live-updates#rendering-only-some-components-again):

```rust
use filament::schema::Section;

Section::new("Billing")
    .key("billing")
```

## Nesting the state of fields

You may nest the state of the fields inside a section under a path using the `state_path()` method, so a `city` field has the state path `address.city`:

```rust
use filament::forms::TextInput;
use filament::schema::Section;

Section::new("Address")
    .state_path("address")
    .schema([TextInput::new("city")])
```

## Hiding, disabling and working out the components

Sections have `hidden()`, `visible()`, `disabled()` and `schema()`, which the [schemas documentation](overview#hiding-components) explains, including their callback and expression support.

## Running a hook when a field inside changes

You may run a hook after any field inside the section changes using the `after_state_updated()` method. The [live updates documentation](../forms/live-updates#running-a-hook-on-a-component) explains when it runs.
