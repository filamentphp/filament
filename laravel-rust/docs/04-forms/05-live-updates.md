---
title: Live updates
---

## Introduction

A live field renders the form again when it changes, and runs its hooks:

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

The `slug` field must be in the same form. Callbacks run on the server, so use [expressions](../schemas/expressions) for settings that should change without a request.

## Making a field live

`live(true)` sends text after a 300 ms pause in typing, and chosen values, such as select options, immediately. Use `live_on_blur(true)` to send text when the field loses focus, or `live_debounce(Duration::from_millis(750))` to delay text and chosen values. Either makes the field live.

`live()` resets both options, and `live(false)` turns live updates off.

The `live()`, `live_on_blur()` and `live_debounce()` methods each accept a [closure](overview#field-callbacks):

```rust
use std::time::Duration;

use filament::Context;
use filament::forms::TextInput;

TextInput::new("title")
    .live(|context: Context| async move {
        Ok(context.get_string("mode").as_deref() != Some("manual"))
    })
    .live_on_blur(|context: Context| async move {
        Ok(context.get("mode") == "review")
    })
    .live_debounce(|context: Context| async move {
        Ok(match context.get_string("speed").as_deref() {
            Some("slow") => Duration::from_millis(750),
            _ => Duration::from_millis(300),
        })
    })
```

<DynamicSetting language="rust" methods="live() live_on_blur() live_debounce()" expressions="none" />

They run when the server renders the field, not as the user types. A zero debounce uses the default delay.

## Running a hook when a field changes

You may run a hook after a field changes using the `after_state_updated()` method. If the field isn't live, the hook runs on the next live update, [writing component method](../schemas/custom-components#changing-the-forms-state-from-a-method) or submission.

<DynamicSetting language="rust" methods="after_state_updated()" expressions="none" />

Calling it again adds another hook, which runs after the earlier ones. To remove all hooks registered so far on the same component, use `clear_after_state_updated_hooks()`.

Hidden and disabled fields don't run their hooks. The browser can replay a change, so keep hooks free of side effects outside the form.

### Reading the value before the change

You may read the field's value before the change with `context.old()`:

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

Forms, sections, repeaters and custom components accept `after_state_updated()` too. Their hooks run once, after the hooks of the fields inside them, innermost first, so a form's hooks run last. Their old value is `null`.

## Rendering only some components again

After a live update, Filament renders the whole form again. You may render only some components using the `partially_render_components_after_state_updated()` method, passing their [keys](../schemas/overview#setting-component-keys):

```rust
use filament::forms::TextInput;

TextInput::new("title")
    .live(true)
    .partially_render_components_after_state_updated(["preview"])
```

Keys are relative to the field's keyed container. Each leading `../` leaves one level, and a leading `/` starts from the form. To render the field itself too, pass `true` to the `partially_render_after_state_updated()` method.

<DynamicSetting language="rust" methods="partially_render_components_after_state_updated() partially_render_after_state_updated()" expressions="server" />

If a key no longer exists, Filament renders the whole form.
