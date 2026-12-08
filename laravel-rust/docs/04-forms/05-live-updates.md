---
title: Live updates
---

## Introduction

Fields can react to each other as the user edits them: a select's options can follow the chosen country, a label can follow a type, and a hook can fill a slug from a title.

A setting given an [expression](../schemas/expressions) follows the form's state in the browser as the user types, without a request, so the fields it reads don't need to be live. Live updates are for what only the server can work out: closures, which may read the request, the database or the time, components from `schema_using()`, and [hooks](#running-a-hook-when-a-field-changes). A closure reads the form's state each time the form renders, so all a field needs to do is make the form render again when it changes. The `live()` method does that:

```rust
use filament_laravel::Context;
use filament_laravel::forms::{Select, SelectOption};
use filament_laravel::schema::Component;

[
    Component::from(
        Select::new("country")
            .options([("fr", "France"), ("gb", "United Kingdom")])
            .live(true),
    ),
    Component::from(Select::new("city").options(|context: Context| async move {
        Ok(match context.get_string("country").as_deref() {
            Some("gb") => vec![SelectOption::new("london", "London")],
            Some("fr") => vec![SelectOption::new("paris", "Paris")],
            _ => Vec::new(),
        })
    })),
]
```

There's no list of the fields a closure depends on: every closure runs again, since closures may also read the request, the database or the time.

## Making a field live

A field passed `true` to the `live()` method sends its change to the server at once, runs the pending [hooks](#running-a-hook-when-a-field-changes), and renders the form again with the state after them. Text is sent once the user stops typing for 300 milliseconds, and a chosen value, such as a select's, at once.

You may send the change when the user leaves the field instead, using the `live_on_blur()` method:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("title")
    .live_on_blur()
```

Or wait for another pause in typing, which also delays a chosen value, using the `live_debounce()` method:

```rust
use std::time::Duration;

use filament_laravel::forms::TextInput;

TextInput::new("title")
    .live_debounce(Duration::from_millis(750))
```

The two shortcuts combine. The `live()` method also takes `false`, for a field that isn't live, or a `Live` value, changed with `Live::on_blur()` and `Live::debounce()`. A later call to `live()` replaces what the shortcuts set:

```rust
use std::time::Duration;

use filament_laravel::forms::{Live, TextInput};

TextInput::new("title")
    .live(Live::default().on_blur().debounce(Duration::from_millis(750)))
```

You may also decide whether a field is live, and how, each time the form renders, by passing the `live()` method a closure. It returns `Some(Live::default())` as `live(true)` does, or `None` for a field that isn't live. `live()` doesn't take an expression.

## Running a hook when a field changes

You may run a hook on the server after the user changes a field using the `after_state_updated()` method, such as to clear the city when the country changes. It reads and sets values through the [`Context`](overview#field-callbacks):

```rust
use filament_laravel::forms::Select;
use serde_json::Value;

Select::new("country")
    .options([("fr", "France"), ("gb", "United Kingdom")])
    .live(true)
    .after_state_updated(|context| async move {
        context.set("city", Value::Null);
        Ok(())
    })
```

The browser receives the values the hook changed. Each one converts as a filled value does, such as a number set on a text input to text, so the request validates and submits the value the browser is told it holds.

Hooks are deferred. A field that isn't live doesn't send its change on its own: its hook runs when a live field sends its changes, or before the form submits. The hooks of several changed fields run in the order of their last change, on one shared state, and a change the user undid before it was sent runs none.

One request runs the hooks of at most 100 changed fields, `MAX_HOOKED_CHANGES`, counting a field whose hook is its own or a component's around it, such as a repeater item's field. The browser decides how many changes it sends, and the form resolves again after each hook, so a request with more fails with a `422` before any hook runs.

### Reading the value before the change

You may read the field's value before the change, the value the server last saw, with `context.old()`, such as to keep a slug the user edited:

```rust
use filament_laravel::forms::TextInput;

fn slug(title: &str) -> String {
    title.to_lowercase().replace(' ', "-")
}

TextInput::new("title")
    .live_on_blur()
    .after_state_updated(|context| async move {
        let old = context.old().as_str().unwrap_or_default().to_owned();

        if context.get_string("slug").unwrap_or_default() == slug(&old) {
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
use filament_laravel::forms::TextInput;
use filament_laravel::schema::{Component, Section};

Section::new("Address")
    .after_state_updated(|context| async move {
        context.set("verified", false);
        Ok(())
    })
    .schema([
        Component::from(TextInput::new("street")),
        Component::from(TextInput::new("city")),
    ])
```

It runs once in a request, however many fields inside it changed, after their own hooks and before those of the components around it, so the innermost runs first. Its `context.old()` is `null`.

## Rendering only some components again

A live change renders the whole form again by default. When only some components read the field's value, you may render only those using the `renders_only()` method, passing their keys:

```rust
use filament_laravel::Context;
use filament_laravel::forms::{Select, TextInput};
use filament_laravel::schema::Component;

[
    Component::from(
        Select::new("unit")
            .options([("kg", "Kilograms"), ("lb", "Pounds")])
            .live(true)
            .renders_only(["weight"]),
    ),
    Component::from(
        TextInput::new("weight")
            .suffix(|context: Context| async move { Ok(context.get_string("unit").unwrap_or_default()) }),
    ),
]
```

Keys are relative to the components around the field, as its own key is, such as `["city"]` for a sibling, or `["address.city"]` for a field inside a sibling section with `key("address")`. Each leading `../` leaves one keyed component, such as a repeater item, and a leading `/` starts from the form. A section needs a [key](../schemas/sections#giving-a-section-a-key) to render again on its own.

When only the field's own settings read its value, you may render only the field by passing `true` to the `renders_only_itself()` method. It combines with `renders_only()`.

The `renders_only()` and `renders_only_itself()` methods also take a closure or an [expression](../schemas/expressions), which the server works out after the hooks run each time the field changes. An expression's values need the setting's type, such as `vec!["slug".to_owned()]`, a `Vec<String>`. The startup check can't check the keys a closure or an expression returns, so a key that isn't a component in the form renders the whole form.
