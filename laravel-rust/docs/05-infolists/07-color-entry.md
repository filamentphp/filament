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

Screen readers use the swatch's `tooltip()` if you set one, or the color value itself. Filament checks the color before painting the swatch. An unsafe value leaves the swatch unpainted. Use `placeholder()` for a missing value when you don't want a default color.

Use `ColorEntry::from_attribute(BrandAttribute::Color)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes).

## Allowing the color to be copied to the clipboard

Use `copyable(true)` to let users copy the original value by clicking the swatch or pressing Enter or Space. Customize the confirmation with `copy_message()`:

```rust
use filament::infolists::ColorEntry;

ColorEntry::new("brand_color")
    .copyable(true)
    .copy_message("Brand color copied")
```

Copying requires a secure (HTTPS) connection. If the browser can't copy the value, Filament shows and announces an error. If you also set a URL or action, clicking the swatch copies the value and follows the link or runs the action.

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

With a custom copy value, the swatch and the copied text update together on the server. Use a [live field](overview#updating-an-entry-from-a-live-field) to refresh them as the user types.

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

If the colors are stored in one string, use `separator("|")` to split a value like `#6366f1|rgb(16, 185, 129)`.

Empty items keep their places in the palette. The separator only splits the original value, not the default.

Filament evaluates the tooltip and copy settings for each swatch on the server with the color as `context.entry_state()`. A URL or action applies to the whole palette.

Use `distinct_list(true)` to show each color from a resource's collection relationship, such as `variants.color`, once in order of first appearance. This doesn't affect ordinary lists, `state()`, values split by `separator()` or defaults.

<DynamicSetting language="rust" methods="separator() distinct_list()" expressions="none" />
