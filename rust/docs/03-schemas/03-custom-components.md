---
title: Custom components
---

## Introduction

A custom component has two halves: a React component that renders it, and a Rust value that sends that component's props. Create the Rust half with `Component::new()`, passing the `type` of its React component and its props, which serialize to JSON:

```rust
use filament::schema::Component;
use serde_json::json;

Component::new("badge", json!({ "label": "New" }))
```

Then register the React half under the same `type`, as the [UI documentation](../../../ui/docs/03-custom-components.md) explains.

Keep each custom component in its own file. With several panels, keep the ones they share directly in `src/filament/`.

## Rendering props for each request

You may work out a component's props each time the page renders using `Component::render_using()`. The callback receives the [`Context`](../forms/overview#field-callbacks), with the request and the values of the form around the component, which are empty outside a form:

```rust
use filament::Context;
use filament::schema::Component;
use serde_json::json;

Component::render_using("greeting", |context: Context| async move {
    Ok(json!({ "name": context.get_string("name").unwrap_or_default() }))
})
```

The callback may return any value that serializes to a JSON object, such as a struct, or `Props`.

### Following conditions

You may let a prop follow a [condition](overview#working-out-settings-from-the-forms-state), or a closure, by returning `Props` and adding the setting with `Props::prop()`, which sends its value and the condition the browser works it out with as the user types:

```rust
use filament::Context;
use filament::expr::{state, when};
use filament::forms::{Prop, Props};
use filament::schema::Component;

let label: Prop<String> = when(state("plan").eq("pro"), "Pro", "Free").into();

Component::render_using("badge", move |context: Context| {
    let label = label.clone();

    async move { Props::new().prop("label", &label, &context).await }
})
```

`Props::prop_map()`, `Props::resolved()` and `Prop::or_if_blank()` cover props whose value needs converting, which the [custom fields documentation](../forms/custom-fields#adding-settings) explains.

## Holding other components

You may set the components inside a custom component using the `schema()` method. Its React component receives them already rendered:

```rust
use filament::schema::{Component, Text};
use serde_json::json;

Component::new("card", json!({})).schema([Text::new("Inside the card.")])
```

Fields inside it render, validate and submit as part of the form around it. Custom components also have `key()`, `state_path()` and `schema_using()`, which the [schemas documentation](overview) explains, and `after_state_updated()`, which runs a [hook](../forms/live-updates#running-a-hook-on-a-component) after a field inside changes.

## Hiding and disabling a custom component

You may hide a custom component using the `hidden()` method, or its opposite `visible()`, and disable the fields inside it using the `disabled()` method. They work as a [section's](overview#hiding-components) do, taking a fixed value, a closure or a [condition](overview#working-out-settings-from-the-forms-state):

```rust
use filament::expr::state;
use filament::schema::Component;
use serde_json::json;

Component::new("notes", json!({}))
    .visible(state("type").eq("company"))
```

## Adding methods

You may add a method that the React component calls on the server using the `method()` method, such as to load data as the user types. The method needs the component to have a [key](overview#keys). It receives the `Context` and the JSON arguments the browser sent, decoded into a type, and returns a result the browser receives as JSON:

```rust
use filament::Context;
use filament::schema::Component;
use serde::Deserialize;
use serde_json::json;

#[derive(Deserialize)]
struct Preview {
    text: String,
}

Component::new("markdown-preview", json!({}))
    .key("preview")
    .method("render", |_: Context, preview: Preview| async move {
        Ok(json!({ "html": preview.text.to_uppercase() }))
    })
```

This example only uppercases the text. A real preview must return sanitized HTML, since its React component renders it as HTML.

Arguments that don't fit the type fail with a `422`. At any depth, each field is required unless it's an `Option` or has `#[serde(default)]`, and only an `Option`, a `serde_json::Value` or a type with its own `Deserialize` that allows it accepts a `null`, as in Go. A method without arguments takes `serde::de::IgnoredAny`.

Methods only read: they may run alongside the form's other requests, so changes they make to the form's state are dropped, the user's pending changes stay pending, and nothing renders again.

> [!WARNING]
> The arguments and the form's state come from the browser unvalidated, so authorize the user with `context.request()` before querying with them.

### Changing the form's state from a method

You may add a method that changes the form's state using the `write_method()` method, such as to fill fields from a template:

```rust
use filament::Context;
use filament::schema::Component;
use serde::de::IgnoredAny;
use serde_json::json;

Component::new("template-picker", json!({}))
    .key("template")
    .write_method("apply", |context: Context, _: IgnoredAny| async move {
        context.set("site_name", "Acme Inc.");
        Ok(())
    })
```

It runs in turn with the form's other changes: the hooks of the user's pending changes run first, then the method, then the hooks of the components around it. The browser receives the values that changed and the form rendered again. A writing method of a disabled component fails with a `403`.

> [!WARNING]
> The frontend has no public hook for a custom component to call its writing methods through the form yet, so only Filament's own components, such as the repeater, use them. Visit the [UI documentation](../../../ui/docs/03-custom-components.md#calling-methods-on-the-server) for details.
