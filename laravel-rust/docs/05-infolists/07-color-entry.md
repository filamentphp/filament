---
title: Color entry
---

## Introduction

A color entry displays a read-only swatch. Use a HEX, HSL, RGB or RGBA value, such as `#6366f1`, `hsl(210 50% 40%)`, `rgb(16, 185, 129)` or `rgba(245, 158, 11, 0.8)`:

```rust
use filament::infolists::ColorEntry;

ColorEntry::new("brand_color")
    .label("Brand color")
    .default("#6366f1")
```

Filament checks the color before painting the swatch. Screen readers announce the color, with the swatch's `tooltip()` as its description. An unsafe value leaves the swatch unpainted, and the tooltip names it instead. Use `placeholder()` for a missing value when you don't want a default color.

Use `ColorEntry::from_attribute(BrandAttribute::Color)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes).

## Allowing the color to be copied to the clipboard

Use `copyable(true)` to let users copy the original value by clicking the swatch or pressing Enter or Space. Customize the confirmation with `copy_message()`:

```rust
use filament::infolists::ColorEntry;

ColorEntry::new("brand_color")
    .copyable(true)
    .copy_message("Brand color copied")
```

Copying requires a secure connection (HTTPS). If copying fails, Filament shows and announces an error.

Screen readers announce each copyable swatch as a button unless you set a URL or action on the entry. In that case, clicking a swatch also copies its value, while activating the link or action with the keyboard does not.

<DynamicSetting language="rust" methods="copyable() copy_message()" expressions="browser" />

To copy different text without changing the swatch, use `copyable_state()`. Use `without_copyable_state()` to restore the original value:

```rust
use filament::Context;
use filament::infolists::ColorEntry;

ColorEntry::new("brand_color")
    .copyable(true)
    .copyable_state(|context: Context| async move {
        let color = context.entry_state().as_str().unwrap_or_default();

        Ok(format!("Brand: {color}"))
    })
```

When you set a custom copy value or use a callback for the tooltip or copy settings, the swatch updates on the server. Use a [live field](overview#updating-an-entry-from-a-live-field) to refresh it as the user types.

<DynamicSetting language="rust" methods="copyable_state()" expressions="none" />

## Listing multiple values

Pass a list of colors to display a palette. Swatches wrap by default. Use `wrap(false)` to keep them on one line:

```rust
use filament::Context;
use filament::infolists::ColorEntry;
use serde_json::json;

ColorEntry::new("palette")
    .state(json!(["#6366f1", "#10b981", "#f59e0b"]))
    .tooltip(|context: Context| async move {
        Ok(context.entry_state().as_str().unwrap_or_default().to_owned())
    })
    .copyable(true)
    .wrap(false)
```

<DynamicSetting language="rust" methods="wrap()" expressions="browser" />

If the colors are stored in one string, use `separator("|")` to split a value like `#6366f1|rgb(16, 185, 129)`. The separator only splits the original value, not the default. Empty items keep their places in the palette but can't be copied.

<DynamicSetting language="rust" methods="separator()" expressions="none" />

Filament evaluates the tooltip and copy settings for each swatch on the server with the color as `context.entry_state()`. A URL or action applies to the whole palette.
