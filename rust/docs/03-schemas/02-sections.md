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

As well as fixed values, the heading and the `description()` method have `heading_using()` and `description_using()` twins, which take a callback to work out the text each time the form renders.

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

Sections have `hidden()`, `hidden_using()`, `visible_using()`, `disabled()`, `disabled_using()` and `schema_using()`, which the [schemas documentation](overview#hiding-components) explains.

## Running a hook when a field inside changes

You may run a hook after any field inside the section changes using the `after_state_updated()` method. The [live updates documentation](../forms/live-updates#running-a-hook-on-a-component) explains when it runs.
