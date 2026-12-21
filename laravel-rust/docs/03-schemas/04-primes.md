---
title: Prime components
---

## Introduction

Prime components display simple content. Use `Text` for plain, escaped text, [`Icon`](#showing-an-icon) for a standalone icon and [`UnorderedList`](#showing-an-unordered-list) for a bulleted list of components:

```rust
use filament::schemas::Text;

Text::new("Choose a page from the navigation to get started.")
```

You may change the text's content using `content()`, or clear it with `content("")`.

<DynamicSetting language="rust" methods="content()" expressions="browser" />

## Rendering HTML

Pass an `HtmlString` to `new()` or `content()` to include links and emphasis:

```rust
use filament::HtmlString;
use filament::schemas::Text;

Text::new(HtmlString::new(r#"<strong>Warning:</strong> Read the <a href="/terms">terms</a>."#))
```

The browser sanitizes every `HtmlString`. It keeps `strong`, `b`, `em`, `i`, `br`, `code` and `a` with an HTTP, HTTPS or relative `href`. Only `href` on links survives. Badges and copy buttons keep link text without making it interactive.

Only send content the user may see. Escape interpolated values and check link destinations before including them in HTML.

A closure may return a `String` or an `HtmlString`. For example, to display a quantity from the form:

```rust
use filament::{Context, HtmlString};
use filament::schemas::Text;

Text::new(|context: Context| async move {
    let count = context.get("count").as_u64().unwrap_or_default();
    Ok(HtmlString::new(format!("<strong>{count}</strong> items")))
})
```

Expressions return plain strings. For copying, the server strips tags, skips scripts, styles, templates, `noscript`, SVG and MathML, decodes entities and collapses whitespace, including line breaks, to spaces.

You may pass an `HtmlString` directly in [custom component props](../../../ui/docs/03-custom-components.md#rendering-formatted-content). Use `plain()` for the text or `as_str()` for the original markup.

## Coloring text

You may set a text's semantic color using `color()`:

```rust
use filament::Color;
use filament::schemas::Text;

Text::new("Published")
    .color(Color::Success)
```

Choose `Color::Gray` (the default), `Color::Primary`, `Color::Success`, `Color::Info`, `Color::Warning` or `Color::Danger`. Don't convey a status through color alone.

You may also pass a Tailwind CSS 4.1 palette, such as `Color::Indigo`:

```rust
use filament::Color;
use filament::schemas::Text;

Text::new("Featured")
    .color(Color::Indigo)
```

<DynamicSetting language="rust" methods="color()" expressions="browser" />

For example, you may change the color when a field's value changes:

```rust
use filament::Color;
use filament::expression::{state, when};
use filament::schemas::Text;

Text::new("Publication status")
    .color(when(state("status").is("published"), Color::Success, Color::Warning))
```

### Using custom colors

[Define a color in your stylesheet](../../../ui/docs/09-colors.md#defining-stylesheet-values-and-surfaces), then pass its name to `Color::named()`:

```rust
use filament::Color;
use filament::schemas::Text;

Text::new("Enterprise")
    .color(Color::named("navy"))
    .badge(true)
```

To pass your own enum, implement `From` for `Color`, which callbacks and expressions use, and for `Prop<Color>`, which lets you pass it to `color()`:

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

A name must start with a lowercase letter and contain only lowercase letters, digits and hyphens, or `Color::named()` panics. Filament doesn't check that your stylesheet defines it, so check its contrast in light and dark mode.

## Showing text as a badge

You may show text as a badge using `badge()`:

```rust
use filament::Color;
use filament::schemas::Text;

Text::new("Published")
    .color(Color::Success)
    .badge(true)
```

A badge isn't interactive and doesn't announce changes to screen readers.

<DynamicSetting language="rust" methods="badge()" expressions="browser" />

### Adding an icon to the badge

You may add an [icon](../../../ui/docs/10-icons.md) to the badge using `icon()`, and move it after the text using `icon_position()`:

```rust
use filament::schemas::Text;
use filament::{Color, Heroicon, IconPosition};

Text::new("Warning")
    .color(Color::Warning)
    .badge(true)
    .icon(Heroicon::ExclamationTriangle)
    .icon_position(IconPosition::After)
```

The icon is `IconSize::Small` by default, and you may change it to `IconSize::Medium` or `IconSize::Large` using `icon_size()`. Text that isn't a badge doesn't show the icon.

<DynamicSetting language="rust" methods="icon() icon_position() icon_size()" expressions="browser" />

## Sizing and weighting text

You may set the font size and weight using `size()` and `weight()`:

```rust
use filament::schemas::Text;
use filament::{FontWeight, TextSize};

Text::new("Publication summary")
    .size(TextSize::Large)
    .weight(FontWeight::SemiBold)
```

Sizes are `TextSize::ExtraSmall`, `Small`, `Medium`, `Large` and `ExtraLarge`. Weights are `FontWeight::Thin`, `ExtraLight`, `Light`, `Normal`, `Medium`, `SemiBold`, `Bold`, `ExtraBold` and `Black`. Text uses the theme's body size and normal weight by default, and badges use its caption size and medium weight.

<DynamicSetting language="rust" methods="size() weight()" expressions="browser" />

## Changing the font family

You may change the font family to `FontFamily::Sans`, `FontFamily::Serif` or `FontFamily::Mono` using `font_family()`. Text uses the panel's font by default:

```rust
use filament::FontFamily;
use filament::schemas::Text;

Text::new("28o.-AK%D~xh*.:[4\"3)zPiC")
    .font_family(FontFamily::Mono)
```

<DynamicSetting language="rust" methods="font_family()" expressions="browser" />

## Adding a tooltip to the text

You may add a tooltip to the text using `tooltip()`:

```rust
use filament::schemas::Text;

Text::new("28o.-AK%D~xh*.:[4\"3)zPiC")
    .tooltip("Your secret recovery code")
```

Don't put information the user needs only in a tooltip.

<DynamicSetting language="rust" methods="tooltip()" expressions="browser" />

## Allowing the text to be copied to the clipboard

Use `copyable()` to let the user click the text to copy it to the clipboard. You may customize the confirmation message using `copy_message()`:

```rust
use filament::FontFamily;
use filament::schemas::Text;

Text::new("28o.-AK%D~xh*.:[4\"3)zPiC")
    .font_family(FontFamily::Mono)
    .copyable(true)
    .copy_message("Code copied")
```

Copying needs a secure (HTTPS) connection.

<DynamicSetting language="rust" methods="copyable() copy_message()" expressions="browser" />

## Showing an icon

Pass a `Heroicon` or a registered [icon name or alias](../../../ui/docs/10-icons.md) to `Icon::new()`. The icon doesn't trigger an action or submit a form value:

```rust
use filament::Heroicon;
use filament::schemas::Icon;

Icon::new(Heroicon::Star)
```

You may replace the icon using `icon()`. An empty name hides it.

<DynamicSetting language="rust" methods="new() icon()" expressions="browser" />

### Providing an accessible label

Screen readers ignore decorative icons. If the icon conveys information that isn't available as text, use `aria-label` to name it or `aria-labelledby` to reference existing text:

```rust
use filament::Heroicon;
use filament::schemas::Icon;

Icon::new(Heroicon::CheckCircle)
    .extra_attributes([("aria-label", "Verified")])
```

### Setting the icon color

Icons use `Color::Primary` by default. You may set any of the same [colors as text](#coloring-text), including [custom colors](#using-custom-colors):

```rust
use filament::{Color, Heroicon};
use filament::schemas::Icon;

Icon::new(Heroicon::ExclamationCircle)
    .color(Color::Danger)
```

<DynamicSetting language="rust" methods="color()" expressions="browser" />

### Setting the icon size

Icons use `IconSize::Medium` by default. You may set the size to `IconSize::ExtraSmall`, `Small`, `Large`, `ExtraLarge` or `TwoExtraLarge`:

```rust
use filament::{Heroicon, IconSize};
use filament::schemas::Icon;

Icon::new(Heroicon::Star)
    .size(IconSize::Large)
```

<DynamicSetting language="rust" methods="size()" expressions="browser" />

### Adding a tooltip to the icon

`tooltip()` shows plain text on hover and keyboard focus. It also names the icon for screen readers unless you provide an accessible label:

```rust
use filament::Heroicon;
use filament::schemas::Icon;

Icon::new(Heroicon::Clock)
    .tooltip("Awaiting review")
```

<DynamicSetting language="rust" methods="tooltip()" expressions="browser" />

## Showing an image

You may display an image using `Image::new()`, passing its URL and alternative text. Pass `""` as the alternative text for a decorative image:

```rust
use filament::schemas::Image;

Image::new("/images/team.png", "The team outside the office")
```

Only provide URLs the current user may access; hiding an image or knowing its URL never grants permission to read a private file, so its serving endpoint must enforce authorization. The browser accepts relative, HTTP(S), `blob:` and `data:image/` URLs, and does not render other URL schemes.

You may replace these values using `url()` and `alt()`. Validate URLs derived from untrusted input before passing them to the component.

<DynamicSetting language="rust" methods="url() alt()" expressions="browser" />

### Sizing an image

You may set the image's width and height using `image_width()` and `image_height()`. Pass a `u32` for pixels or a CSS string:

```rust
use filament::schemas::Image;

Image::new("/images/team.png", "The team outside the office")
    .image_width(240)
    .image_height("auto")
```

The default width is automatic and the default height is `8rem`. Use `without_image_width()` and `without_image_height()` to restore these defaults. A callback restores them by returning `"auto"` for the width or `"8rem"` for the height.

You may set both dimensions using `image_size()`. A later width or height replaces only that dimension:

```rust
use filament::schemas::Image;

Image::new("/images/avatar.png", "Alex Morgan")
    .image_size(48)
    .image_width(64)
```

<DynamicSetting language="rust" methods="image_width() image_height() image_size()" expressions="browser" />

Dimension callbacks return `ImageDimension`, which converts from a `u32` or a string:

```rust
use filament::Context;
use filament::schemas::Image;

Image::new("/images/team.png", "The team outside the office")
    .image_width(|context: Context| async move {
        Ok(if context.get("compact") == true {
            120_u32.into()
        } else {
            "100%".into()
        })
    })
```

### Aligning an image

You may align an image using `alignment()`, or the `align_start()`, `align_center()`, `align_end()`, `align_left()` and `align_right()` shortcuts. The default alignment is `Alignment::Start`:

```rust
use filament::schemas::Image;

Image::new("/images/team.png", "The team outside the office")
    .align_center()
```

Images follow the text direction: left aligns like start, and right like end.

<DynamicSetting language="rust" methods="alignment()" expressions="browser" />

### Making an image circular

You may display a circular image using `circular(true)`. Pass `false` to undo it:

```rust
use filament::schemas::Image;

Image::new("/images/avatar.png", "Alex Morgan")
    .image_size(48)
    .circular(true)
```

<DynamicSetting language="rust" methods="circular()" expressions="browser" />

### Adding a tooltip to an image

You may add a tooltip using `tooltip()`, and remove it using `without_tooltip()`. Decorative images and tooltips matching the alternative text don't show a tooltip. Don't put information the user needs only in a tooltip:

```rust
use filament::schemas::Image;

Image::new("/images/team.png", "The team outside the office")
    .tooltip("Taken at the launch")
```

<DynamicSetting language="rust" methods="tooltip()" expressions="browser" />

### Adding image attributes

Use `extra_attributes()` for classes and safe HTML attributes, including `srcset` and `sizes` for responsive images. Image settings control the source, dimensions and accessible name; event handlers and attributes that override those settings are ignored:

```rust
use std::collections::BTreeMap;
use filament::schemas::Image;
use serde_json::json;

Image::new("/images/office.jpg", "Our London office")
    .extra_attributes(BTreeMap::from([
        ("loading".into(), json!("lazy")),
        ("data-office".into(), json!("london")),
    ]))
```

Custom components may send the same [`ImageProps`](../../../ui/docs/03-custom-components.md#reusing-standalone-images) and use the exported React `Image` component.

## Showing an unordered list

You may show a bulleted list using `UnorderedList::new()`. Each string becomes a [`Text`](#introduction) component:

```rust
use filament::schemas::UnorderedList;

UnorderedList::new(["Tables", "Schemas", "Actions", "Notifications"])
```

You may mix strings, [`HtmlString`](#rendering-html) values and components in a tuple. Each component counts as one item:

```rust
use filament::{HtmlString, TextSize};
use filament::schemas::{Text, UnorderedList};

UnorderedList::new((
    "Daily backups",
    HtmlString::new("<strong>Unlimited</strong> projects"),
    Text::new("Priority support")
        .size(TextSize::Large),
))
    .size(TextSize::Large)
```

The list's `size()` sets the bullets' size, separately from each item's [text size](#sizing-and-weighting-text).

<DynamicSetting language="rust" methods="size()" expressions="browser" />

You may pass an [async closure](overview#working-out-components-from-the-forms-state) that returns the same kinds of items:

```rust
use filament::Context;
use filament::schemas::UnorderedList;

UnorderedList::new(|context: Context| async move {
    let mut benefits = vec!["Daily backups"];
    if context.get("plan") == "pro" {
        benefits.push("Priority support");
    }

    Ok(benefits)
})
```

For items that move, use components with stable [keys](overview#setting-component-keys), such as `Text::new("Daily backups").key("backups")`.

Fields may be items too. The list doesn't display named slots, but fields inside them still validate and submit.

The list isn't shown when every item is hidden. To hide a custom component's item, use [`hidden()`](overview#hiding-components) rather than rendering nothing in React. Only include data the user may see.

<DynamicSetting language="rust" methods="new()" expressions="none" />
