---
title: Prime components
---

## Introduction

Prime components show content in a schema. Use `Text` to show a paragraph and [`UnorderedList`](#showing-an-unordered-list) to show components as bulleted items:

```rust
use filament::schemas::Text;

Text::new("Choose a page from the navigation to get started.")
```

Change a text's content with `content()`. It has the `key()`, `hidden()` and `visible()` methods a section has.

<DynamicSetting language="rust" methods="content()" expressions="browser" />

## Coloring text

You may set a text's semantic color using `color()`:

```rust
use filament::Color;
use filament::schemas::Text;

Text::new("Published")
    .color(Color::Success)
```

Choose `Color::Gray` (the default), `Color::Primary`, `Color::Success`, `Color::Info`, `Color::Warning`, or `Color::Danger`. Gray keeps the ordinary text color. The other colors use the theme's palettes, with shades for light and dark mode. Color changes presentation only; include meaningful text rather than conveying a status through color alone.

<DynamicSetting language="rust" methods="color()" expressions="browser" />

For example, you may change the color when a field's value changes:

```rust
use filament::Color;
use filament::expression::{state, when};
use filament::schemas::Text;

Text::new("Publication status")
    .color(when(state("status").is("published"), Color::Success, Color::Warning))
```

You can also choose a Tailwind CSS 4.1 palette directly, such as `Color::Indigo` or `Color::Emerald`. Use `Color::Gray` or `Color::default()` to reset to the theme's neutral text.

### Using custom colors

Use `Color::named()` with the name of a color you [define in your stylesheet](../../../ui/docs/06-colors.md#defining-stylesheet-values-and-surfaces). You don't need to register the name on a page or panel:

```rust
use filament::Color;
use filament::schemas::Text;

Text::new("Enterprise")
    .color(Color::named("navy"))
    .badge(true)
```

`Color::named()` returns the matching variant for built-in names, so `Color::named("indigo")` equals `Color::Indigo`. It panics if the name doesn't match `[a-z][a-z0-9-]*`. Filament checks the name, not whether your stylesheet defines it. Check contrast in both light and dark modes.

To use your own enum, implement `From` for `Color` and `Prop<Color>`. The first conversion gives callbacks and expressions a typed `Color`. The second lets you pass your enum directly to `color()`:

```rust
use filament::{Color, Context};
use filament::expression::{state, when};
use filament::props::Prop;
use filament::schemas::Text;

enum BrandColor {
    Enterprise,
    Starter,
}

impl From<BrandColor> for Color {
    fn from(color: BrandColor) -> Self {
        match color {
            BrandColor::Enterprise => Color::named("navy"),
            BrandColor::Starter => Color::Indigo,
        }
    }
}

impl From<BrandColor> for Prop<Color> {
    fn from(color: BrandColor) -> Self {
        Prop::fixed(color.into())
    }
}

Text::new("Enterprise")
    .color(BrandColor::Enterprise);

Text::new("Current plan")
    .color(|context: Context| async move {
        Ok(match context.get_string("plan").as_deref() {
            Some("enterprise") => BrandColor::Enterprise.into(),
            _ => BrandColor::Starter.into(),
        })
    });

Text::new("Selected plan")
    .color(when(
        state("plan").is("enterprise"),
        Color::from(BrandColor::Enterprise),
        Color::from(BrandColor::Starter),
    ))
```

An application that overrides the theme's palettes must preserve readable contrast against its backgrounds. See the [shared UI text props](../../../ui/docs/02-pages-and-schemas.md#receiving-text-props) for the frontend contract.

## Sizing and weighting text

You may set the font size and weight independently:

```rust
use filament::schemas::{Text, TextSize, TextWeight};

Text::new("Publication summary")
    .size(TextSize::Lg)
    .weight(TextWeight::Semibold)
```

Sizes are `TextSize::Xs`, `Sm`, `Md`, `Lg`, and `Xl`. Weights are `TextWeight::Normal`, `Medium`, `Semibold`, and `Bold`. Without an explicit size or weight, ordinary text uses the theme's body size and normal weight, while badges use its caption size and medium weight.

<DynamicSetting language="rust" methods="size() weight()" expressions="browser" />

## Showing text as a badge

You may present text as a noninteractive badge:

```rust
use filament::Color;
use filament::schemas::Text;

Text::new("Published")
    .color(Color::Success)
    .badge(true)
```

The badge uses the theme's badge typography unless you set `size()` or `weight()`. It displays escaped text, not a button or link, and does not announce updates as a live region. Use a custom interactive component when the user needs to do something.

The `badge()` setting defaults to `false`. Pass `false` to return to ordinary text.

<DynamicSetting language="rust" methods="badge()" expressions="browser" />

## Showing an unordered list

Use `UnorderedList` to show one bullet for each visible component in its `schema()`. Use `Text` for plain, escaped strings. A section or a custom component with its own children still counts as one item:

```rust
use filament::schemas::{Text, TextSize, UnorderedList};

UnorderedList::new()
    .size(TextSize::Md)
    .schema([
        Text::new("Daily backups"),
        Text::new("Priority support")
            .size(TextSize::Lg),
    ])
```

The list's `size()` controls the bullets independently of each item's [text size](#sizing-and-weighting-text). It accepts the same sizes and defaults to the theme's body size.

<DynamicSetting language="rust" methods="size()" expressions="browser" />

To change the items with the request, pass an [async closure to `schema()`](overview#working-out-components-from-the-forms-state). Give each item a stable [key](overview#setting-component-keys), such as `key("backups")`, so it keeps its identity when items move. The list shares the surrounding context and adds no form state or persistence of its own.

Put fields in `schema()`. The [built-in list renderer](../../../ui/docs/02-pages-and-schemas.md#rendering-unordered-lists) doesn't display named slots, but the form can still validate and submit fields in them.

Filament omits the list if its schema is empty or you hide every item. To avoid empty list items, use [`hidden()`](overview#hiding-components) on custom components instead of hiding their content in React.

Only include data the user may see. Give custom content meaningful text and accessible names for any controls.

<DynamicSetting language="rust" methods="schema()" expressions="none" />
