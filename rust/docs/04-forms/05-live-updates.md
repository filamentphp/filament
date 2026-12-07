---
title: Live updates
---

## Introduction

Fields can react to each other as the user edits them: a select's options can follow the chosen country, a label can follow a type, and a hook can fill a slug from a title.

A setting given a [condition](../schemas/overview#working-out-settings-from-the-forms-state) follows the form in the browser as the user types, without a request, so it needs no live field. Live updates are for what only the server can work out: a closure that reads the request, the database or the time, a component list from `schema_using()`, or a hook. Each closure reads the form's state each time the form renders, so all a field needs to do is make the form render again when it changes. The `live()` method does that:

```rust
use filament::Context;
use filament::forms::{Select, SelectOption};
use filament::schema::Component;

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

You may make a field live by passing `true` to the `live()` method. A live field sends its change to the server at once, runs the pending [hooks](#running-a-hook-when-a-field-changes), and renders the form again with the state after them. Text is sent once the user stops typing for 300 milliseconds, and a chosen value, such as a select's, at once.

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

The two shortcuts combine. You may also pass the `live()` method a `Live`, changed with `Live::on_blur()` or `Live::debounce()`, which replaces what the shortcuts set:

```rust
use std::time::Duration;

use filament::forms::{Live, TextInput};

TextInput::new("title")
    .live(Live::default().on_blur().debounce(Duration::from_millis(750)))
```

The `live()` method also takes a closure, which decides whether the field is live, and how, each time the form renders. It returns `Some(Live::default())` as `live(true)` does, or `None` for a field that isn't live. It doesn't take a condition.

## Running a hook when a field changes

You may run a hook on the server after the user changes a field using the `after_state_updated()` method, such as to clear the city when the country changes. It reads and sets values through the [`Context`](overview#field-callbacks):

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

The browser receives the enabled fields whose values the hook changed, and sets each one the user hasn't changed again while the hook ran.

Hooks are deferred. A field that isn't live doesn't send its change on its own: its hook runs when a live field sends its changes, or before the form submits. The hooks of several changed fields run in the order of their last change, on one shared state, and a change the user undid before it was sent runs none.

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

You may run a hook after any field inside a [section](../schemas/sections), or a custom component, changes using its `after_state_updated()` method:

```rust
use filament::forms::TextInput;
use filament::schema::{Component, Section};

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
use filament::Context;
use filament::forms::{Select, TextInput};
use filament::schema::Component;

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

When only the field's own settings read its value, you may render only the field using the `renders_only_itself()` method. It combines with `renders_only()`.

The `renders_only()` method also takes a closure, or a condition, which the server works out after the hooks run each time the field changes. A condition's two branches need the same type, such as `vec!["slug".to_owned()]`, a `Vec<String>`. The startup check can't check keys a closure or a condition returns, so one that isn't a component in the form renders the whole form.

When several fields change in one request, the form renders all the keys they ask for, or the whole form when one of them doesn't render partially.
