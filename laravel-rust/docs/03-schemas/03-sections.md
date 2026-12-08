---
title: Sections
---

## Introduction

A section groups components under a heading:

```rust
use filament_laravel::forms::TextInput;
use filament_laravel::schema::Section;

Section::new("General").schema([TextInput::new("site_name")])
```

## Adding a description

You may set the text shown under the heading using the `description()` method. An empty description is left out:

```rust
use filament_laravel::schema::Section;

Section::new("Billing")
    .description("Invoices are sent to this address.")
```

You may change the heading using the `heading()` method. The `heading()` and `description()` methods also take a closure or an [expression](expressions).

## Giving a section a key

Sections have no key by default, so they add nothing to the keys of the components inside them. You may give one a key using the `key()` method, which it needs to be [rendered again on its own](../forms/live-updates#rendering-only-some-components-again):

```rust
use filament_laravel::schema::Section;

Section::new("Billing")
    .key("billing")
```

## Nesting the state of fields

You may nest the state of the fields inside a section under a path using the `state_path()` method, so a `city` field has the state path `address.city`:

```rust
use filament_laravel::forms::TextInput;
use filament_laravel::schema::Section;

Section::new("Address")
    .state_path("address")
    .schema([TextInput::new("city")])
```

## Hiding, disabling and working out the components

Sections have `hidden()`, `visible()`, `disabled()` and `schema_using()`, which the [schemas documentation](overview#hiding-components) explains. `hidden()`, `visible()` and `disabled()` take a fixed value, a closure or an [expression](expressions).

## Running a hook when a field inside changes

You may run a hook after any field inside the section changes using the `after_state_updated()` method. The [live updates documentation](../forms/live-updates#running-a-hook-on-a-component) explains when it runs.
