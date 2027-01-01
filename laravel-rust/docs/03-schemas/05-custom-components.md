---
title: Custom components
---

## Introduction

You may build your own schema components with a Rust value and a React renderer.

## Building custom components

Create a custom component with `CustomComponent::new()`, passing the type of its React renderer and its props, which serialize to a JSON object, such as a struct, or `()` for none:

```rust
use filament::schemas::CustomComponent;
use serde_json::json;

CustomComponent::new("badge", json!({ "label": "New" }))
```

It fits in any schema, as [mixing component types](overview#sharing-a-state-path-between-fields) explains. Register its React renderer under the same type, as the [UI documentation](../../../ui/docs/03-custom-components.md) explains. Keep each custom component in its own file, and keep the ones several panels share in `src/filament/`.

You may pass a callback instead, to work out the props each time the page renders. It receives the [`Context`](../forms/overview#field-callbacks), with the request and the values of the form around the component:

```rust
use filament::Context;
use filament::schemas::CustomComponent;
use serde_json::json;

CustomComponent::new("greeting", |context: Context| async move {
    Ok(json!({ "name": context.get_string("name").unwrap_or_default() }))
})
```

The callback may return `Props` or any value that serializes to a JSON object. You may replace the props using `props()`.

<DynamicSetting language="rust" methods="props()" expressions="none" />

You may set the components inside a custom component using `schema()`, which also takes a closure that [works out its components](overview#working-out-components-from-the-forms-state). Its React renderer receives them already rendered, and fields inside them belong to the form around it:

```rust
use filament::schemas::{CustomComponent, Text};

CustomComponent::new("card", ())
    .schema([Text::new("Inside the card.")])
```

<DynamicSetting language="rust" methods="schema()" expressions="none" />

It has the other components' settings, which the [schemas documentation](overview) explains: `key()`, `state_path()`, [`columns()` and `gap()`](layouts#grid-system), [`hidden()`, `visible()` and `disabled()`](overview#hiding-components), and `after_state_updated()`, which runs a [hook](../forms/live-updates#running-a-hook-on-a-component) after a field inside changes. The `component_builders!` macro gives your own component type these methods too.

<DynamicSetting language="rust" methods="hidden() visible() disabled()" expressions="browser" />

### Following expressions

To let a prop follow an [expression](expressions) in the browser, return `Props` and add the setting with `Props::prop()`. You can't pass an expression for the whole props:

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

You may give a keyed component a named surface, a [modal](../actions/modals) or slideover without a button, using `surface()`. Unlike a slot, a surface is mounted separately, and its forms have their own drafts:

```rust
use filament::schemas::{CustomComponent, Text};
use filament::schemas::Modal;

CustomComponent::new("history", ())
    .key("history")
    .surface("details", Modal::new()
        .key("v2")
        .heading("Details")
        .schema([Text::new("Only published revisions appear here.")]))
```

Its React renderer opens the surface with [`useSurface(componentKey).open('details', arguments)`](../../../ui/docs/06-actions-and-modals.md#opening-a-modal-from-a-custom-component). A name starts with an ASCII letter and contains only ASCII letters, digits, underscores and hyphens. Its owner can't register methods named `prepareSurface`, `readSurface`, `surface` or `applySurface`.

Forms and fields can also own surfaces. Use `without_surface("details")` on the owner to remove that surface.

Open surfaces stay open when the page renders again. To replace open instances when the content changes, change the surface's `key()`, as `key("v2")` does. `lazy(false)` sends the content, including its forms' values, with the page instead of loading it when the surface opens.

### Validating custom configuration

You may reject invalid configuration using `validate_using()`. Its callback reads the component's settings with getters such as `get_key()`, and returns each problem as a sentence about the component. Filament checks it at startup and when it resolves components, so it shouldn't run request callbacks:

```rust
use filament::schemas::CustomComponent;

CustomComponent::new("dismissible-banner", ())
    .validate_using(|component| match component.get_key() {
        Some(_) => Ok(()),
        None => Err(vec!["it remembers its dismissal, so it needs key()".to_owned()]),
    })
```

### Displaying read-only items

Use `display_items()` to repeat the component's `schema()` for each item. Register a [React renderer](../../../ui/docs/03-custom-components.md#rendering-a-component) for the component and for the item type passed to `DisplayItems::new()`:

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

Give each item a unique, stable key and a subject. Callbacks can read its key using `context.item_key()`, its position using `context.item_index()` and its subject using `context.subject()`. Only the rendered children reach the browser, not the keys or subjects, so authorize the data before returning it.

Item schemas can't contain fields, forms, actions, action groups, surfaces, persistence mappings or component methods, and the component can't have persistence mappings either. Named slots on the component render once, outside the items.

Set `items.columns = 2.into()` to arrange the items in a grid. `columns()` and `gap()` on the component arrange each item's children.

You may pass a callback returning `Vec<DisplayItem>` instead. To preview a [collection field](../forms/custom-fields#building-collection-fields), use `DisplayItem::from_state()`:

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

The last argument limits the number of items. The rows follow the collection as the user changes it, and only fields sent to the browser supply their values. To check each item's number of immediate components against the props, use `validate_item_schema_using()` on the component, as in [custom collection fields](../forms/custom-fields#building-collection-fields).

### Reading the page's filters

A custom component may read the [page's filters](../panels/pages#filtering-the-pages-data) in its props callback using `context.page_filters()`. Give it a `key()` so Filament can refresh it when the filters change:

```rust
use filament::Context;
use filament::schemas::CustomComponent;
use laravel::db::col;
use laravel::time::civil::Date;
use serde_json::{Value, json};

use crate::models::Project;

CustomComponent::new("projects-card", |context: Context| async move {
    let filters = context.page_filters().await?;
    let mut projects = context.new_query::<Project>()?;
    if let Some(date) = filters.get("startDate").and_then(Value::as_str) {
        projects = projects.filter(col("created_at").date().ge(date.parse::<Date>()?));
    }

    Ok(json!({ "total": projects.count().await? }))
})
.key("projects")
```

The component must be read-only. Its React renderer receives the new props after each refresh, so it doesn't need to read the filters itself.

### Adding server methods

You may add a method that the React renderer calls on the server using `method()`, such as to load data as the user types. The component needs a [key](overview#setting-component-keys). The method receives the `Context` and the browser's JSON arguments, decoded into a type, and returns a JSON result:

```rust
use filament::schemas::CustomComponent;
use serde::Deserialize;
use serde_json::json;

#[derive(Deserialize)]
struct Preview {
    text: String,
}

CustomComponent::new("markdown-preview", ())
    .key("preview")
    .method("render", |_, preview: Preview| async move {
        Ok(json!({ "html": preview.text.to_uppercase() }))
    })
```

This example only uppercases the text; a real preview must return sanitized HTML.

Arguments that don't fit the type fail with a `422`. Each field is required unless it's an `Option` or has `#[serde(default)]`. A method without arguments takes `serde::de::IgnoredAny`.

A reading method may run alongside the form's other requests, so it only reads the form's state.

To return props from a method such as `getBadge` for a [lazy-loaded tab badge](tabs#lazy-loading-tab-badges), build them with `Props::prop()` and return `Ok(props.into_prepared())`. The result includes the resolved `props` and any `expressions` the browser can follow.

Filament reserves `filament:authorizeRealtime`, `filament:refreshSubject`, `filament:authorizeForm` and `filament:refreshForm` for [real-time updates](realtime) and [refreshing a form](../actions/overview#refreshing-a-form). It reserves `filament:presence` for [presence](presence), `filament:refresh` for [polling](polling) and `filament:load` for [lazy loading](overview#lazy-loading-a-read-only-component).

### Changing the form's state from a method

Use `write_method()` to change the form's state. For example, add this template picker to a form with a `site_name` field and register its [React renderer](../../../ui/docs/03-custom-components.md#changing-the-forms-state-from-a-method):

```rust
use filament::schemas::CustomComponent;
use serde::de::IgnoredAny;

CustomComponent::new("template-picker", ())
    .key("template")
    .write_method("apply", |context, _: IgnoredAny| async move {
        context.set("site_name", "Acme Inc.");

        Ok(())
    })
```

A writing method runs after the updated fields' hooks and renders the form again. A hidden component's methods fail with a `404`, and a disabled component's writing methods fail with a `403`.

> [!WARNING]
> The arguments and the form's state come from the browser unvalidated, so validate them and authorize the user from the request, as [authorizing users](../security/authorizing-users) explains.

### Using a dropdown to update a field

You may use Filament's [dropdown and loading indicator](../../../ui/docs/13-shared-controls.md#opening-a-dropdown-from-a-custom-component) in a custom renderer. For example, add this component to a form with a `team` field. Its `assign` method accepts either of the two teams offered by the menu:

```rust
use filament::schemas::CustomComponent;
use serde::Deserialize;

#[derive(Deserialize)]
enum Team {
    Finance,
    Support,
}

#[derive(Deserialize)]
struct AssignTeam {
    team: Team,
}

CustomComponent::new("assign-team", ())
    .key("assignment")
    .write_method("assign", |context, arguments: AssignTeam| async move {
        context.set("team", match arguments.team {
            Team::Finance => "Finance",
            Team::Support => "Support",
        });

        Ok(())
    })
```

You may also use the same controls on [your own application pages](../../../ui/docs/13-shared-controls.md#paginating-an-application-page) without a schema.

### Validating part of a form

In a writing method, call `context.validate_schema("order.checkout.delivery").await?` to validate the fields inside a component without submitting the form. Choose the [component key](overview#setting-component-keys) on the server. Use `.` for the component that owns the method or `./delivery` for its child, even inside a repeater item.

By default, pending `after_state_updated()` hooks on parent components and the form run after the method. Use `settle_updates(true)` to run them first so the method validates the updated draft:

```rust
use filament::forms::TextInput;
use filament::schemas::{CustomComponent, Method};
use serde::de::IgnoredAny;

let check = Method::write(|context, _: IgnoredAny| async move {
    context.validate_schema(".").await
})
.settle_updates(true);

CustomComponent::new("delivery-checker", ())
    .key("delivery")
    .schema([TextInput::new("postcode")
        .required(true)])
    .methods([("check", check)])
```
