---
title: Live updates
---

## Introduction

Make a field live to rerender the form's server callbacks and run pending hooks when it changes:

```rust
use filament::forms::TextInput;

fn slug(title: &str) -> String {
    title.trim().to_lowercase().replace(' ', "-")
}

TextInput::new("title")
    .live_on_blur(true)
    .after_state_updated(|context| async move {
        context.set("slug", slug(&context.get_string("title").unwrap_or_default()));

        Ok(())
    })
```

The sibling `slug` field must be in the same form. Changes from hooks return to the existing React form without a page visit. Callbacks run on the server; use [expressions](../schemas/expressions) for settings that should also change locally without a request.

## Making a field live

`live(true)` sends text changes after a 300 ms typing pause and chosen values, such as select options, immediately. Use `live_on_blur(true)` to send text when the field loses focus, or `live_debounce(Duration::from_millis(750))` to choose a delay. Either makes the field live. A debounce also delays chosen values. With both options, text sends immediately on blur, while chosen values use the debounce without waiting for blur.

Use `live(false)` to disable live updates. `live()` resets both options, so `live_on_blur(true).live(true)` restores the default timing, and `live_on_blur(true).live(false)` leaves the field not live.

The `live()`, `live_on_blur()` and `live_debounce()` methods each accept a server closure that reads the [`Context`](overview#field-callbacks):

```rust
use std::time::Duration;

use filament::Context;
use filament::forms::TextInput;

TextInput::new("title")
    .live(|context: Context| async move {
        Ok(context.get_string("mode").as_deref() != Some("manual"))
    })
    .live_on_blur(|context: Context| async move {
        Ok(context.get_string("mode").as_deref() == Some("review"))
    })
    .live_debounce(|context: Context| async move {
        Ok(match context.get_string("speed").as_deref() {
            Some("slow") => Duration::from_millis(750),
            _ => Duration::from_millis(300),
        })
    })
```

<DynamicSetting language="rust" methods="live() live_on_blur() live_debounce()" expressions="none" />

These closures run when the server renders the field, not as the user types. A zero debounce uses the default delay.

## Running a hook when a field changes

You may run a hook after a field changes using the `after_state_updated()` method. A field that isn't live runs its hook on the next live update, [component method](../schemas/custom-components#adding-server-methods) or submission. Calling it again adds another hook, which runs after the earlier ones. Hooks can't be removed once added.

<DynamicSetting language="rust" methods="after_state_updated()" expressions="none" />

Later hooks see the changes earlier hooks made. Hidden and disabled fields' hooks don't run. The browser can replay a change, so keep hooks free of side effects outside the form.

### Reading the value before the change

You may read the field's value before the change with `context.old()`. A missing or `null` value gives you `null`:

```rust
use filament::forms::TextInput;

TextInput::new("email")
    .live_on_blur(true)
    .after_state_updated(|context| async move {
        context.set("previous_email", context.old().clone());

        Ok(())
    })
```

### Running a hook on a component

Sections, repeaters and custom components accept `after_state_updated()` too. Their hooks run once, after the hooks of the fields inside them, innermost first. Their old value is `null`.

## Rendering only some components again

After a live update, Filament renders the whole form again. You may render only some components using the `partially_render_components_after_state_updated()` method, passing their [keys](../schemas/overview#setting-component-keys):

```rust
use filament::forms::TextInput;

TextInput::new("title")
    .live(true)
    .partially_render_components_after_state_updated(["preview"])
```

Keys are relative to the field's keyed container. Each leading `../` leaves one level, and a leading `/` starts from the form. To render the field itself again, pass `true` to the `partially_render_after_state_updated()` method, which combines with the other.

<DynamicSetting language="rust" methods="partially_render_components_after_state_updated() partially_render_after_state_updated()" expressions="server" />

If a key no longer exists, Filament renders the whole form.
