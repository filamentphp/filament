---
title: Icon column
---

## Introduction

Icon columns render an [icon](../../../ui/docs/10-icons.md) representing the state of the column:

```rust
use filament::tables::IconColumn;
use filament::{Context, Heroicon};

fn status<A>() -> IconColumn<A> {
    IconColumn::new("status")
        .icon(|context: Context| async move {
            Ok(match context.column_state().as_str() {
                Some("reviewing") => Heroicon::OutlinedClock,
                Some("published") => Heroicon::OutlinedCheckCircle,
                _ => Heroicon::OutlinedPencil,
            }
            .into())
        })
}
```

A value without an icon displays nothing. Screen readers read the icon's [tooltip](#adding-a-tooltip) if you set one. Otherwise, they read the localized “Yes” or “No” for a boolean, the enum label or the value itself.

Callbacks read the value with `context.column_state()` and the row with `context.column_record()`. The row holds the table's visible columns and anything you load with [`requires()`](overview#loading-attributes-for-a-calculation).

<DynamicSetting language="rust" methods="icon()" expressions="server" />

Use `IconColumn::from_attribute(TaskAttribute::Status)` to build a column from a [record attribute](../resources/attributes#building-components-from-attributes). An [enum](../resources/enums#displaying-enum-values) can supply the icon and color. Override either with `icon()` or `color()`, or use `without_icon()` or `without_color()` to ignore that enum setting.

## Customizing the color

Icons are gray by default. You may change the [color](../schemas/primes#coloring-text) using `color()`:

```rust
use filament::tables::IconColumn;
use filament::{Color, Context};

fn status<A>() -> IconColumn<A> {
    IconColumn::new("status")
        .color(|context: Context| async move {
            Ok(match context.column_state().as_str() {
                Some("draft") => Color::Info,
                Some("reviewing") => Color::Warning,
                Some("published") => Color::Success,
                _ => Color::Gray,
            })
        })
}
```

<DynamicSetting language="rust" methods="color()" expressions="server" />

## Customizing the size

The default size is `IconSize::Large`. You may also use `ExtraSmall`, `Small`, `Medium`, `ExtraLarge` or `TwoExtraLarge`:

```rust
use filament::IconSize;
use filament::tables::IconColumn;

fn status<A>() -> IconColumn<A> {
    IconColumn::new("status")
        .size(IconSize::Medium)
}
```

<DynamicSetting language="rust" methods="size()" expressions="server" />

## Handling booleans

Use `boolean(true)` to display a green check for true and a red cross for false:

```rust
use filament::tables::IconColumn;

fn is_featured<A>() -> IconColumn<A> {
    IconColumn::new("is_featured")
        .boolean(true)
}
```

A `true` or `false` value, such as a `bool` model column, displays the check or cross without `boolean(true)`. Other values, such as the integers `1` and `0`, need `boolean(true)`. Use `boolean(false)` to turn this off.

An empty value uses the [default or placeholder](text-column#setting-a-default-value). `false`, `0` and `"0"` display the cross.

<DynamicSetting language="rust" methods="boolean()" expressions="server" />

### Customizing the boolean icons

Use `true_icon()` and `false_icon()` to change the icon for each state. These methods enable boolean mode and apply when neither `icon()` nor the enum supplies an icon:

```rust
use filament::Heroicon;
use filament::tables::IconColumn;

fn is_featured<A>() -> IconColumn<A> {
    IconColumn::new("is_featured")
        .true_icon(Heroicon::OutlinedCheckBadge)
        .false_icon(Heroicon::OutlinedXMark)
}
```

Use `without_true_icon()` or `without_false_icon()` to hide that icon.

<DynamicSetting language="rust" methods="true_icon() false_icon()" expressions="server" />

### Customizing the boolean colors

Use `true_color()` and `false_color()` to change the default `Color::Success` and `Color::Danger` colors. These methods enable boolean mode and apply when neither `color()` nor the enum supplies a color:

```rust
use filament::Color;
use filament::tables::IconColumn;

fn is_featured<A>() -> IconColumn<A> {
    IconColumn::new("is_featured")
        .true_color(Color::Info)
        .false_color(Color::Gray)
}
```

<DynamicSetting language="rust" methods="true_color() false_color()" expressions="server" />

## Adding a tooltip

Use `tooltip()` to show text on hover and keyboard focus. Screen readers read it in place of the icon's value:

```rust
use filament::Context;
use filament::tables::IconColumn;

fn is_verified<A>() -> IconColumn<A> {
    IconColumn::new("is_verified")
        .tooltip(|context: Context| async move {
            Ok(if context.column_state() == true {
                "Verified"
            } else {
                "Awaiting verification"
            }
            .to_owned())
        })
}
```

A cell with its own [URL or action](overview#making-cells-clickable) doesn't show the tooltip, but screen readers still read it as the cell's name.

<DynamicSetting language="rust" methods="tooltip()" expressions="server" />

## Wrapping multiple icons

A list of values, such as a JSON array, displays one icon for each nonblank value. `icon()`, `color()`, `size()`, `tooltip()` and `boolean()` callbacks run once for each value and read it with `context.column_state()`. Use `wrap(true)` to let the icons wrap when they don't fit on one line, or `list_with_line_breaks(true)` to put each on its own line:

```rust
use filament::tables::IconColumn;

fn checks<A>() -> IconColumn<A> {
    IconColumn::new("checks")
        .wrap(true)
}
```

The column label affects the width available for wrapping, so a shorter label wraps more tightly.

<DynamicSetting language="rust" methods="wrap() list_with_line_breaks()" expressions="server" />
