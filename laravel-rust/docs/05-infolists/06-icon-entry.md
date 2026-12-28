---
title: Icon entry
---

## Introduction

An icon entry displays a read-only value as an [icon](../../../ui/docs/10-icons.md). Use `icon()` to choose an icon for each status:

```rust
use filament::infolists::IconEntry;
use filament::{Context, Heroicon};

IconEntry::new("status")
    .icon(|context: Context| async move {
        Ok(match context.entry_state().as_str() {
            Some("shipped") => Heroicon::Truck,
            Some("delivered") => Heroicon::CheckBadge,
            _ => Heroicon::Clock,
        }.into())
    })
```

Screen readers use the icon's `tooltip()` if you set one. Otherwise, they read the localized “Yes” or “No” for a boolean, the enum label or the value itself.

<DynamicSetting language="rust" methods="icon()" expressions="browser" />

Use `IconEntry::from_attribute(OrderAttribute::Status)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes). An [enum](../resources/enums#displaying-enum-values) can supply the icon and color. Override either with `icon()` or `color()`, or use `without_icon()` or `without_color()` to ignore that enum setting.

## Customizing the color

Icons are gray by default. You may change the [color](../schemas/primes#coloring-text) using `color()`:

```rust
use filament::infolists::IconEntry;
use filament::{Color, Context, Heroicon};

IconEntry::new("priority")
    .icon(Heroicon::Flag)
    .color(|context: Context| async move {
        Ok(if context.entry_state() == "urgent" {
            Color::Danger
        } else {
            Color::Info
        })
    })
```

<DynamicSetting language="rust" methods="color()" expressions="browser" />

## Customizing the size

The default size is `IconSize::Large`. You may also use `ExtraSmall`, `Small`, `Medium`, `ExtraLarge` or `TwoExtraLarge`:

```rust
use filament::infolists::IconEntry;
use filament::{Heroicon, IconSize};

IconEntry::new("priority")
    .icon(Heroicon::Flag)
    .size(IconSize::Small)
```

<DynamicSetting language="rust" methods="size()" expressions="browser" />

## Handling booleans

Use `boolean(true)` to display a green check for true and a red cross for false:

```rust
use filament::infolists::IconEntry;

IconEntry::new("is_paid")
    .boolean(true)
```

Filament detects `bool` and `Option<bool>` on a typed column such as `IconEntry::new(Order::is_paid)` or a record attribute. Use `boolean(false)` to turn this off. For a path into JSON, call `boolean(true)` explicitly. To read a model's value, use a [`state()` callback](overview#reading-a-subject-and-related-data).

An empty value uses the [default or placeholder](overview#setting-defaults-and-placeholders). `false`, `0` and `"0"` display the false icon.

<DynamicSetting language="rust" methods="boolean()" expressions="browser" />

### Customizing the boolean icons

Use `true_icon()` and `false_icon()` to change the icons for each state. These methods enable boolean mode and apply when neither `icon()` nor the enum supplies an icon:

```rust
use filament::Heroicon;
use filament::infolists::IconEntry;

IconEntry::new("is_paid")
    .true_icon(Heroicon::CheckBadge)
    .false_icon(Heroicon::Clock)
```

Use `without_true_icon()` or `without_false_icon()` to hide that icon.

<DynamicSetting language="rust" methods="true_icon() false_icon()" expressions="browser" />

### Customizing the boolean colors

Use `true_color()` and `false_color()` to change the default `Color::Success` and `Color::Danger` colors. These methods enable boolean mode and apply when neither `color()` nor the enum supplies a color:

```rust
use filament::Color;
use filament::infolists::IconEntry;

IconEntry::new("is_paid")
    .true_color(Color::Info)
    .false_color(Color::Warning)
```

<DynamicSetting language="rust" methods="true_color() false_color()" expressions="browser" />

## Listing multiple values

A JSON list displays one icon per nonblank item. Icons wrap by default. Use `wrap(false)` to keep them on one line or `list_with_line_breaks(true)` to put each on its own line:

```rust
use filament::Context;
use filament::infolists::IconEntry;
use serde_json::json;

IconEntry::new("checks")
    .state(json!([true, false, true]))
    .boolean(true)
    .tooltip(|context: Context| async move {
        Ok(if context.entry_state() == true { "Passed" } else { "Failed" }.to_owned())
    })
    .list_with_line_breaks(true)
```

For a list, Filament resolves each icon's settings, tooltip and URL on the server with the item as `context.entry_state()`. To access a related record with `context.subject()` and its owner with `context.parent_subject()`, put the icon entry inside a [repeatable entry](repeatable-entry).

<DynamicSetting language="rust" methods="wrap() list_with_line_breaks()" expressions="browser" />
