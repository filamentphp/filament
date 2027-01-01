---
title: Color column
---

## Introduction

The color column shows a swatch for a CSS color, typically entered using a color picker, such as a HEX, RGB, HSL or OKLCH value:

```rust
use filament::tables::ColorColumn;

fn color<A>() -> ColorColumn<A> {
    ColorColumn::new("color")
}
```

The browser paints only literal CSS colors. Any other value leaves its swatch empty. Screen readers announce each swatch's color.

Use `ColorColumn::from_attribute(LabelAttribute::Color)` to build the column from a [record attribute](../resources/attributes#building-components-from-attributes).

## Displaying several colors

A color column displays a list as a row of swatches. A blank item keeps its place as an empty swatch:

```rust
use filament::tables::ColorColumn;

fn palette<A>() -> ColorColumn<A> {
    ColorColumn::new("palette")
}
```

Callbacks such as `tooltip()` and `copyable()` run once for each color and read it with `context.column_state()`. They read the row with `context.column_record()`, which holds the table's visible columns and anything you load with [`requires()`](overview#loading-attributes-for-a-calculation).

You may split a text value into several colors using `separator()`:

```rust
use filament::tables::ColorColumn;

fn palette<A>() -> ColorColumn<A> {
    ColorColumn::new("palette")
        .separator(",")
}
```

<DynamicSetting language="rust" methods="separator()" expressions="none" />

### Wrapping multiple color blocks

Swatches stay on one line by default. Use `wrap()` to let them wrap when they don't fit:

```rust
use filament::tables::ColorColumn;

fn palette<A>() -> ColorColumn<A> {
    ColorColumn::new("palette")
        .wrap(true)
}
```

The column's label affects how wide it is, so you may need a shorter or hidden label to wrap more tightly.

<DynamicSetting language="rust" methods="wrap()" expressions="server" />

## Setting a default value

Use `default()` to display a color when the record's value is `null`, blank text or an empty list:

```rust
use filament::tables::ColorColumn;

fn color<A>() -> ColorColumn<A> {
    ColorColumn::new("color")
        .default("#6b7280")
}
```

<DynamicSetting language="rust" methods="default()" expressions="none" />

## Displaying a placeholder

Use `placeholder()` to display muted text in an empty cell, and `empty_tooltip()` to explain the placeholder on hover and keyboard focus:

```rust
use filament::tables::ColorColumn;

fn accent<A>() -> ColorColumn<A> {
    ColorColumn::new("accent")
        .placeholder("No accent")
        .empty_tooltip("Choose an accent on the edit page")
}
```

<DynamicSetting language="rust" methods="placeholder() empty_tooltip()" expressions="server" />

## Adding a tooltip

Use `tooltip()` to describe each swatch on hover and keyboard focus:

```rust
use filament::Context;
use filament::tables::ColorColumn;

fn color<A>() -> ColorColumn<A> {
    ColorColumn::new("color")
        .tooltip(|context: Context| async move {
            let color = context.column_state().as_str().unwrap_or_default();

            Ok(format!("Brand color {color}"))
        })
}
```

<DynamicSetting language="rust" methods="tooltip()" expressions="server" />

## Allowing the color to be copied to the clipboard

Use `copyable()` to let the user click a swatch to copy its value to the clipboard. You may customize the confirmation message using `copy_message()`:

```rust
use filament::tables::ColorColumn;

fn color<A>() -> ColorColumn<A> {
    ColorColumn::new("color")
        .copyable(true)
        .copy_message("Color copied")
}
```

Copying doesn't open the record. A [clickable cell](overview#making-cells-clickable) opens its URL or runs its action instead of copying. `copyable_state()` changes the copied text. Copying needs a secure (HTTPS) connection.

<DynamicSetting language="rust" methods="copyable() copy_message()" expressions="server" />

<DynamicSetting language="rust" methods="copyable_state()" expressions="none" />
