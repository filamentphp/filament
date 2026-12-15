---
title: Custom components
---

## Introduction

You may build your own schema components with a Rust value and a React renderer.

## Building custom components

Create a custom component with `CustomComponent::new()`, passing the frontend `type` of its React renderer and its props, a value that serializes to a JSON object, such as a struct, or `()` for none:

```rust
use filament::schemas::CustomComponent;
use serde_json::json;

CustomComponent::new("badge", json!({ "label": "New" }))
```

A `CustomComponent` converts into `Component`, so it fits in any schema, as [mixing component types](overview#sharing-a-state-path-between-fields) explains. Register its React renderer under the same `type`, as the [UI documentation](../../../ui/docs/03-custom-components.md) explains. Keep each custom component in its own file. With several panels, keep the ones they share directly in `src/filament/`.

You may pass a callback instead, to work out the props each time the page renders. It receives the [`Context`](../forms/overview#field-callbacks), with the request and the values of the form around the component, which are empty outside a form:

```rust
use filament::Context;
use filament::schemas::CustomComponent;
use serde_json::json;

CustomComponent::new("greeting", |context: Context| async move {
    Ok(json!({ "name": context.get_string("name").unwrap_or_default() }))
})
```

The callback may return `Props`, or any value that serializes to a JSON object. A value that serializes to anything else, such as a list, fails the request. You may replace either form using `props()`; the last call wins.

<DynamicSetting language="rust" methods="props()" expressions="none" />

You may set the components inside a custom component using the `schema()` method. It also takes a closure that [works out its components](overview#working-out-components-from-the-forms-state) from the form's state. Its React renderer receives them already rendered, and fields inside it render, validate and submit as part of the form around it:

```rust
use filament::schemas::{CustomComponent, Text};

CustomComponent::new("card", ())
    .schema([Text::new("Inside the card.")])
```

<DynamicSetting language="rust" methods="schema()" expressions="none" />

Custom components share the other components' settings, which the [schemas documentation](overview) explains: `key()`, `state_path()`, [`columns()` and `gap()`](overview#setting-columns), [`hidden()`, `visible()` and `disabled()`](overview#hiding-components), and `after_state_updated()`, which runs a [hook](../forms/live-updates#running-a-hook-on-a-component) after a field inside changes. The `component_builders!` macro gives your own component type these methods too.

<DynamicSetting language="rust" methods="hidden() visible() disabled()" expressions="browser" />

### Following expressions

You may let a prop follow an [expression](expressions), or a closure, by returning `Props` and adding the setting with `Props::prop()`. It sends the setting's value, and the expression the browser works it out with as the user types. Passing an expression for the whole props object isn't supported:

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

### Owning separately mounted content

Any keyed component can own a named surface. Use `surface()` to register a [modal](../actions/modals) without a hidden button. Unlike a slot, a surface has its own lifetime and isolated form drafts:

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

Its React renderer opens the content with [`useSurface(componentKey).open('details', arguments)`](../../../ui/docs/06-actions-and-modals.md#opening-a-modal-from-a-custom-component). Names must start with an ASCII letter and contain only ASCII letters, digits, underscores or hyphens. `surface()` replaces the configuration with the same name; `without_surface()` removes it. Owners reserve `prepareSurface`, `readSurface`, `surface` and `applySurface` for transport. Form and field owners use the same API.

### Validating custom configuration

You may reject invalid configuration using the `validate_using()` method. Its callback receives the component, whose settings it reads with getters such as `get_key()`, and returns each problem as a sentence about the component. Filament reports problems at startup, and fails a request when a component that a `schema()` callback returns has one. Checks shouldn't run request callbacks:

```rust
use filament::schemas::CustomComponent;

CustomComponent::new("dismissible-banner", ())
    .validate_using(|component| match component.get_key() {
        Some(_) => Ok(()),
        None => Err(vec!["it remembers its dismissal, so it needs key()".to_owned()]),
    })
```

### Displaying read-only items

Use `display_items()` to render the component's `schema()` once per item. Register a [React renderer](../../../ui/docs/03-custom-components.md#rendering-a-component) for the component and one for the item type passed to `DisplayItems::new()`:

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

For a dynamic list, pass a callback returning `Vec<DisplayItem>`. To preview a [collection field](../forms/custom-fields#building-collection-fields) inside a form, use `DisplayItem::from_state()` instead of exposing each item's raw state:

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

The last argument limits the number of items. Only declared fields sent to the browser can supply direct entry values. Filament refreshes the form after collection methods change its items. Use `DisplayItems::validate_schema_using()` to check the immediate child count against the owner's props, as in [custom collection fields](../forms/custom-fields#building-collection-fields).

### Adding server methods

You may add a method that the React renderer calls on the server using the `method()` method, such as to load data as the user types. The method needs the component to have a [key](overview#setting-component-keys). It receives the `Context` and the JSON arguments the browser sent, decoded into a type, and returns a result the browser receives as JSON:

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

This example only uppercases the text. A real preview must return sanitized HTML, since its React renderer renders it as HTML.

Arguments that don't fit the type fail with a `422`. At any depth, each field is required unless it's an `Option` or has `#[serde(default)]`. Only an `Option`, a `serde_json::Value` or a type whose own `Deserialize` allows it accepts a `null`. A method without arguments takes `serde::de::IgnoredAny`.

Method requests follow the panel's [JSON request limits](../panels/overview#calling-component-methods). Invalid JSON fails with `400`; a `component` or `method` longer than 1,024 bytes fails with `422`.

Methods only read: they may run alongside the form's other requests, so changes they make to the form's state are dropped, the user's pending changes stay pending, and nothing renders again. To change the form's state, such as to fill fields from a template, use `write_method()`:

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

A writing method runs in turn with the form's other changes: the hooks of the user's pending changes run first, then the method, then the hooks of the components around it. The browser receives the values that changed and the form rendered again. A writing method of a disabled component fails with a `403`. Its React renderer calls it with `useComponentMethod()`'s `write()`, as the [UI documentation](../../../ui/docs/03-custom-components.md#changing-the-forms-state-from-a-method) explains.

> [!WARNING]
> The arguments and the form's state come from the browser unvalidated, so authorize the user from the request before querying with them, as [authorizing users](../security/authorizing-users) explains.
