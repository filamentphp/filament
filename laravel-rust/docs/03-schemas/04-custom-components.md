---
title: Custom components
---

## Introduction

A custom component has two halves: a React component that renders it, and a Rust value that sends that component's props. Create the Rust half with `CustomComponent::new()`, passing the `type` of its React component and its props, a value that serializes to a JSON object, such as a struct, or `()` for none:

```rust
use filament::schemas::CustomComponent;
use serde_json::json;

CustomComponent::new("badge", json!({ "label": "New" }))
```

A `CustomComponent` converts into `Component`, so it fits in any schema, as [mixing component types](overview#sharing-a-state-path-between-fields) explains.

Then register the React half under the same `type`, as the [UI documentation](../../../ui/docs/03-custom-components.md) explains.

Keep each custom component in its own file. With several panels, keep the ones they share directly in `src/filament/`.

## Rendering props for each request

You may pass a callback to `CustomComponent::new()` to work out its props each time the page renders. The callback receives the [`Context`](../forms/overview#field-callbacks), with the request and the values of the form around the component, which are empty outside a form:

```rust
use filament::Context;
use filament::schemas::CustomComponent;
use serde_json::json;

CustomComponent::new("greeting", |context: Context| async move {
    Ok(json!({ "name": context.get_string("name").unwrap_or_default() }))
})
```

The callback may return `Props`, or any value that serializes to a JSON object, such as a struct. A value that serializes to anything else, such as a list, fails the request.

You may replace either form using `props()`. The last call replaces the previous props configuration, whether it was a fixed value or a callback.

<DynamicSetting language="rust" methods="props()" expressions="none" />

To follow expressions on individual props, return `Props` as shown below rather than passing an expression for the whole props object.

### Following expressions

You may let a prop follow an [expression](expressions), or a closure, by returning `Props` and adding the setting with `Props::prop()`. It sends the setting's value, and the expression the browser works it out with as the user types:

```rust
use filament::Context;
use filament::expression::{state, when};
use filament::props::{Prop, Props};
use filament::schemas::CustomComponent;

let label: Prop<String> = when(state("plan").is("pro"), "Pro", "Free").into();

CustomComponent::new("badge", move |context: Context| {
    let label = label.clone();

    async move {
        Props::new()
            .prop("label", &label, &context)
            .await
    }
})
```

`Props::prop_map()`, `Props::resolved()` and `Prop::or_if_blank()` cover props whose value needs converting, which the [custom fields documentation](../forms/custom-fields#adding-settings) explains.

## Holding other components

You may set the components inside a custom component using the `schema()` method. It also takes a closure that [works out its components](overview#working-out-components-from-the-forms-state) from the form's state. Its React component receives them already rendered:

```rust
use filament::schemas::{CustomComponent, Text};

CustomComponent::new("card", ())
    .schema([Text::new("Inside the card.")])
```

Use [`columns()` and `gap()`](overview#setting-columns) to arrange the children. The `component_builders!` macro also gives your own component type these methods.

Fields inside it render, validate and submit as part of the form around it. Custom components also have `key()` and `state_path()`, which the [schemas documentation](overview) explains, and `after_state_updated()`, which runs a [hook](../forms/live-updates#running-a-hook-on-a-component) after a field inside changes.

<DynamicSetting language="rust" methods="schema()" expressions="none" />

### Repeating a read-only schema

Use `display_items()` to render the body once per item. Register a [React renderer](../../../ui/docs/03-custom-components.md#rendering-a-component) for the component and one for the item type passed to `DisplayItems::new()`:

```rust
use filament::infolists::TextEntry;
use filament::schemas::{CustomComponent, DisplayItem, DisplayItems};
use serde_json::json;

CustomComponent::new("directory", ())
    .display_items(DisplayItems::new("contact-card", [
        DisplayItem::new("design", json!({"name": "Ada"})),
        DisplayItem::new("sales", json!({"name": "Bea"})),
    ]))
    .schema([TextEntry::new("name")])
```

Give each item a distinct, stable key and a subject. The schema callback and its children can read `context.item_key()`, `context.item_index()` and `context.subject()`. Filament sends an opaque key and the rendered children, not the raw key or subject. Authorize records before returning them.

Items can't contain fields, forms, actions, action groups, surfaces or component methods. Neither the owner nor the items can have persistence mappings. Slots on the owner render once, outside the items. `DisplayItems::grid()` arranges the items, while `columns()` and `gap()` on the component arrange each item's children.

For a dynamic list, pass a callback returning `Vec<DisplayItem>`. To preview a [collection field](../forms/custom-fields#holding-a-list-of-items) inside a form, use `DisplayItem::from_state()` instead of exposing each item's raw state:

```rust
use filament::Context;
use filament::infolists::TextEntry;
use filament::schemas::{CustomComponent, DisplayItem, DisplayItems};

CustomComponent::new("directory", ())
    .display_items(DisplayItems::new("contact-card", |context: Context| async move {
        DisplayItem::from_state(&context, "members", 50)
    }))
    .schema([TextEntry::new("name")])
```

The last argument limits the number of items. Only declared fields sent to the browser can supply direct entry values. Filament refreshes the form after collection methods change its items. Use `DisplayItems::validate_schema_using()` to check the immediate child count against the owner's props, as in [custom collection fields](../forms/custom-fields#holding-a-list-of-items).

## Hiding and disabling a custom component

You may hide a custom component using the `hidden()` method, or its opposite `visible()`, and disable the fields inside it using the `disabled()` method. They work as a [section's](overview#hiding-components) do:

<DynamicSetting language="rust" methods="hidden() visible() disabled()" expressions="browser" />

```rust
use filament::expression::state;
use filament::schemas::CustomComponent;

CustomComponent::new("notes", ())
    .visible(state("type").is("company"))
```

## Owning separately mounted content

A keyed component can own a [modal](../actions/modals) without an action button. Unlike a slot, a surface has its own lifetime and isolated form drafts:

```rust
use filament::schemas::{CustomComponent, Text};
use filament::actions::Modal;

CustomComponent::new("history", ())
    .key("history")
    .surface("details", Modal::new()
        .key("v2")
        .heading("Details")
        .schema([Text::new("Only published revisions appear here.")]))
```

Open it from React using [`useSurface(componentKey).open('details', arguments)`](../../../ui/docs/06-actions-and-modals.md#opening-a-modal-from-a-custom-component). Names must start with an ASCII letter and contain only ASCII letters, digits, underscores or hyphens. `surface()` replaces the configuration with the same name; pass `None` to remove it. Owners reserve `prepareSurface`, `readSurface`, `surface` and `applySurface` for transport. Form and field owners use the same API.

## Validating custom configuration

You may report invalid configuration of your own component type by calling `problem()` on its `CustomComponent` as it converts into a `Component`, with a sentence about the component. Filament reports problems at startup, and fails a request when a component that a `schema()` callback returns has one. Checks shouldn't run request callbacks:

```rust
use filament::schemas::{Component, CustomComponent};
use serde_json::json;

pub struct Banner {
    component: CustomComponent,
    tone: String,
}

impl From<Banner> for Component {
    fn from(banner: Banner) -> Self {
        let mut component = banner.component.props(json!({ "tone": banner.tone }));

        if banner.tone.is_empty() {
            component = component.problem("its tone is empty");
        }

        component.into()
    }
}
```

## Adding methods

You may add a method that the React component calls on the server using the `method()` method, such as to load data as the user types. The method needs the component to have a [key](overview#setting-component-keys). It receives the `Context` and the JSON arguments the browser sent, decoded into a type, and returns a result the browser receives as JSON:

```rust
use filament::Context;
use filament::schemas::CustomComponent;
use serde::Deserialize;
use serde_json::json;

#[derive(Deserialize)]
struct Preview {
    text: String,
}

CustomComponent::new("markdown-preview", ())
    .key("preview")
    .method("render", |_: Context, preview: Preview| async move {
        Ok(json!({ "html": preview.text.to_uppercase() }))
    })
```

This example only uppercases the text. A real preview must return sanitized HTML, since its React component renders it as HTML.

Arguments that don't fit the type fail with a `422`. At any depth, each field is required unless it's an `Option` or has `#[serde(default)]`. Only an `Option`, a `serde_json::Value` or a type whose own `Deserialize` allows it accepts a `null`. A method without arguments takes `serde::de::IgnoredAny`.

Method requests follow the panel's [JSON request limits](../panels/overview#calling-component-methods). Invalid JSON fails with `400`; a `component` or `method` longer than 1,024 bytes fails with `422`.

Methods only read: they may run alongside the form's other requests, so changes they make to the form's state are dropped, the user's pending changes stay pending, and nothing renders again.

> [!WARNING]
> The arguments and the form's state come from the browser unvalidated, so authorize the user from the request before querying with them, as [authorizing users](../security/authorizing-users) explains.

### Changing the form's state from a method

You may add a method that changes the form's state using the `write_method()` method, such as to fill fields from a template:

```rust
use filament::Context;
use filament::schemas::CustomComponent;
use serde::de::IgnoredAny;

CustomComponent::new("template-picker", ())
    .key("template")
    .write_method("apply", |context: Context, _: IgnoredAny| async move {
        context.set("site_name", "Acme Inc.");

        Ok(())
    })
```

It runs in turn with the form's other changes: the hooks of the user's pending changes run first, then the method, then the hooks of the components around it. The browser receives the values that changed and the form rendered again. A writing method of a disabled component fails with a `403`.

Its React component calls it with `useComponentMethod()`'s `write()`, as the [UI documentation](../../../ui/docs/03-custom-components.md#changing-the-forms-state-from-a-method) explains.
