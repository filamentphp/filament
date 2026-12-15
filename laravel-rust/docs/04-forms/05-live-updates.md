---
title: Live updates
---

## Introduction

Fields can react to each other as the user edits them: a select's options can follow the chosen country, a label can follow a type, and a hook can fill a slug from a title.

Use [expressions](../schemas/expressions) for settings the browser can update without a request. Use `live()` when a change needs the server, such as to load options, choose schema components or run a [hook](#running-a-hook-when-a-field-changes). It renders the form again when the field changes:

```rust
use filament::Context;
use filament::forms::{Select, SelectOption};
use filament::schemas::Component;

[
    Component::from(
        Select::new("country")
            .options([("fr", "France"), ("gb", "United Kingdom")])
            .live(true),
    ),
    Component::from(
        Select::new("city")
            .options(|context: Context| async move {
                Ok(match context.get_string("country").as_deref() {
                    Some("gb") => vec![SelectOption::new("london", "London")],
                    Some("fr") => vec![SelectOption::new("paris", "Paris")],
                    _ => Vec::new(),
                })
            }),
    ),
]
```

There's no list of the fields a closure depends on: every closure runs again, since closures may also read the request, the database or the time.

## Making a field live

A field passed `true` to the `live()` method sends its change to the server at once, runs the pending [hooks](#running-a-hook-when-a-field-changes), and renders the form again with the state after them. Text is sent once the user stops typing for 300 milliseconds, and a chosen value, such as a select's, at once.

You may send the change when the user leaves the field instead, using the `live_on_blur()` method:

```rust
use filament::forms::TextInput;

TextInput::new("title")
    .live_on_blur()
```

Or wait for another pause in typing, which also delays a chosen value, using the `live_debounce()` method:

```rust
use std::time::Duration;

use filament::forms::TextInput;

TextInput::new("title")
    .live_debounce(Duration::from_millis(750))
```

Each `live()`, `live_on_blur()` or `live_debounce()` call replaces the entire live configuration. A shortcut enables live updates itself; you do not need `live(true)` too. For example, `live_on_blur().live_debounce(duration)` selects debounce only, and the reverse selects blur only. Replaced closures do not run.

The `live()` method also takes `false`, for a field that isn't live, or a `Live` value. To configure both timing options, combine them in that value:

```rust
use std::time::Duration;

use filament::forms::{Live, TextInput};

TextInput::new("title")
    .live(Live::default()
        .on_blur()
        .debounce(Duration::from_millis(750)))
```

With both options, text sends immediately on blur; chosen values use the debounce, without waiting for blur. The delay is not applied after blur. A zero duration uses the field's default delay, not an immediate text request. Other delays must be at least one millisecond; smaller positive durations are configuration errors.

<DynamicSetting language="rust" methods="live()" expressions="none" />

The closure returns `Some(Live::default())` as `live(true)` does, or `None` for a field that isn't live. The blur and debounce shortcuts take fixed configuration only.

Live configuration resolves when the server renders the field, not on local edits; another request must reach the server to change it.

## Running a hook when a field changes

<DynamicSetting language="rust" methods="after_state_updated()" expressions="none" />

You may run a hook on the server after the user changes a field using the `after_state_updated()` method, such as to clear the city when the country changes. Calling it again adds another hook, which runs after the earlier ones. It reads and sets values through the [`Context`](overview#field-callbacks):

```rust
use filament::forms::Select;
use serde_json::Value;

Select::new("country")
    .options([("fr", "France"), ("gb", "United Kingdom")])
    .live(true)
    .after_state_updated(|context| async move {
        context.set("city", Value::Null);

        Ok(())
    })
```

Filament converts values a hook sets to the field's browser representation without running `fill_using()` again. For example, a number set on a plain text input becomes text.

Hooks are deferred. A non-live field waits for the next live update, [writing method](../schemas/custom-components#adding-methods) or submission. Read-only methods, such as select searches, receive current values without running hooks. Hooks run in the order of each field's last change, on one shared state. Undoing an edit before the request starts skips its hook.

One request runs the hooks of at most 100 changed fields, `MAX_HOOKED_CHANGES`, counting a field whose hook is its own or a component's around it, such as a repeater item's field. The browser decides how many changes it sends, and the form resolves again after each hook, so a request with more fails with a `422` before any hook runs.

### Reading the value before the change

You may read the field's value before the change, the value the server last saw, with `context.old()`, such as to keep a slug the user edited:

```rust
use filament::forms::TextInput;

fn slug(title: &str) -> String {
    title.to_lowercase().replace(' ', "-")
}

TextInput::new("title")
    .live_on_blur()
    .after_state_updated(|context| async move {
        let previous_title = context.old().as_str().unwrap_or_default().to_owned();

        if context.get_string("slug").unwrap_or_default() == slug(&previous_title) {
            context.set("slug", slug(&context.get_string("title").unwrap_or_default()));
        }

        Ok(())
    })
```

Like the state, it comes from the browser, so use it to compare values, not to authorize anything.

> [!WARNING]
> The browser decides which changes it sends, so a hook may run again with the same values. Keep hooks to reading and setting values, and leave side effects, such as sending email, to the [submit handler](overview#submitting-a-form).

### Running a hook on a component

You may run a hook after any field inside a [section](../schemas/sections), or a [custom component](../schemas/custom-components#holding-other-components), changes using its `after_state_updated()` method:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Address")
    .schema([
        TextInput::new("street"),
        TextInput::new("city"),
    ])
    .after_state_updated(|context| async move {
        context.set("verified", false);

        Ok(())
    })
```

It runs once in a request, however many fields inside it changed, after their own hooks and before those of the components around it, so the innermost runs first. Its `context.old()` is `null`.

A repeater follows the same rule. If you add an item and edit its fields before the next request, the repeater's hook runs once, after the fields' hooks, with `null` as the old value.

## Rendering only some components again

A live change renders the whole form again by default. When only some components read the field's value, you may render only those using the `partially_render_components_after_state_updated()` method, passing their keys:

```rust
use filament::Context;
use filament::forms::{Select, TextInput};
use filament::schemas::Component;

[
    Component::from(
        Select::new("unit")
            .options([("kg", "Kilograms"), ("lb", "Pounds")])
            .live(true)
            .partially_render_components_after_state_updated(["weight"]),
    ),
    Component::from(
        TextInput::new("weight")
            .suffix(|context: Context| async move { Ok(context.get_string("unit").unwrap_or_default()) }),
    ),
]
```

Keys are relative to the components around the field, as its own key is, such as `["city"]` for a sibling, or `["address.city"]` for a field inside a sibling section with `key("address")`. Each leading `../` leaves one keyed component, such as a repeater item, and a leading `/` starts from the form. A section needs a [key](../schemas/sections#giving-a-section-a-key) to render again on its own.

Targeting a repeater item normally refreshes only that item. In a [table repeater](repeater#editing-items-in-a-table), targeting a whole row refreshes the repeater so its headers and cells stay in sync. Filament also refreshes the whole collection field if a `schema()` callback builds it, since the callback might have removed the table. Targeting a field inside an item still refreshes just that field.

When you change the list of items in a repeater, Filament refreshes the whole form if the repeater or a component around it has an update hook, or the form contains a repeatable entry. This keeps the rows and previews in sync even when a hook changes the order or removes an item.

When only the field's own settings read its value, you may render only the field by passing `true` to the `partially_render_after_state_updated()` method. It combines with `partially_render_components_after_state_updated()`.

<DynamicSetting language="rust" methods="partially_render_components_after_state_updated() partially_render_after_state_updated()" expressions="server" />

The server evaluates these settings after the hooks run each time the field changes. An expression's values need the setting's type, such as `vec!["slug".to_owned()]`, a `Vec<String>`. The startup check can't check the keys a closure or an expression returns, so a key that isn't a component in the form renders the whole form.
