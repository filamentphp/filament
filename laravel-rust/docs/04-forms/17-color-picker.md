---
title: Color picker
---

## Introduction

The color picker lets users pick a color visually or type its value. By default, it stores the color in HEX format:

```rust
use filament::forms::ColorPicker;

ColorPicker::new("color")
```

Users can pick a color in a panel or type any value, which stays as they typed it until [validation](#color-picker-validation) checks it. An empty field submits `null`, which decodes as `None`.

## Setting the color format

While HEX format is used by default, you can choose which color format to use:

```rust
use filament::forms::ColorPicker;

ColorPicker::new("hsl_color")
    .hsl();

ColorPicker::new("rgb_color")
    .rgb();

ColorPicker::new("rgba_color")
    .rgba();
```

Colors picked in the panel are written in this format, such as `hsl(210, 80%, 50%)` or `rgba(59, 130, 246, 0.5)`. Only RGBA includes transparency, with an opacity slider in the panel.

You may also pass a `ColorFormat` to `format()`:

```rust
use filament::forms::{ColorPicker, ColorFormat};

ColorPicker::new("color")
    .format(ColorFormat::Rgb)
```

<DynamicSetting language="rust" methods="format()" expressions="none" />

## Offering preset colors

You may list colors below the picker, such as your brand's palette, using the `preset_colors()` method. Clicking a preset color selects it:

```rust
use filament::forms::ColorPicker;

ColorPicker::new("color")
    .preset_colors([
        ("#ef4444", "Red"),
        ("#f59e0b", "Amber"),
        ("#3b82f6", "Blue"),
    ])
```

<DynamicSetting language="rust" methods="preset_colors()" expressions="none" />

Each pair is a color and the label that screen readers announce and that is shown when hovering over it. A color on its own, such as `["#111827"]`, is used as its own label. To mix both in one list, use `ColorPickerPreset`:

```rust
use filament::forms::{ColorPicker, ColorPickerPreset};

ColorPicker::new("color")
    .preset_colors([
        ColorPickerPreset::new("#ef4444").label("Red"),
        ColorPickerPreset::new("#111827"),
    ])
```

Preset colors are saved exactly as they are written, so write them in the [format of the color picker](#setting-the-color-format). The preset color that matches the current state is highlighted.

## Picking a color from the screen

You may add a button to pick a color from anywhere on the screen using the `eye_dropper()` method:

```rust
use filament::forms::ColorPicker;

ColorPicker::new("color")
    .eye_dropper(true)
```

<DynamicSetting language="rust" methods="eye_dropper()" expressions="browser" />

The picked color is converted to the [format of the color picker](#setting-the-color-format). The button uses the browser's [EyeDropper API](https://developer.mozilla.org/en-US/docs/Web/API/EyeDropper_API), and is hidden in browsers that do not support it.

> [!WARNING]
> This feature only works when SSL is enabled for the app.

## Allowing the color to be copied to the clipboard

Use `copyable()` to add a button next to the input that copies the color to the clipboard. You may customize the confirmation message using `copy_message()`:

```rust
use filament::forms::ColorPicker;

ColorPicker::new("color")
    .copyable(true)
    .copy_message("Copied!")
```

<DynamicSetting language="rust" methods="copyable() copy_message()" expressions="browser" />

> [!WARNING]
> This feature only works when SSL is enabled for the app.

## Customizing the loading placeholder

Pass trusted HTML to `loading_placeholder()` to show it while the picker's JavaScript loads:

```rust
use filament::HtmlString;
use filament::forms::ColorPicker;

ColorPicker::new("color")
    .loading_placeholder(HtmlString::new("<span>Loading colors…</span>"))
```

<DynamicSetting language="rust" methods="loading_placeholder()" expressions="none" />

Keep your placeholder decorative and noninteractive. Filament hides it from assistive technologies and announces that the field is loading.

## Adding affixes

You may place text or icons before and after the input:

```rust
use filament::Heroicon;
use filament::forms::ColorPicker;

ColorPicker::new("theme_color")
    .placeholder("#0ea5e9")
    .prefix_icon(Heroicon::Swatch)
```

<DynamicSetting language="rust" methods="placeholder() prefix() suffix() prefix_icon() suffix_icon() prefix_icon_color() suffix_icon_color()" expressions="browser" />

## Making the field read-only

A read-only field still submits its value, which users can change with browser tools:

```rust
use filament::forms::ColorPicker;

ColorPicker::new("theme_color")
    .read_only(true)
```

<DynamicSetting language="rust" methods="read_only()" expressions="browser" />

## Color picker validation

You may use Laravel Rust's validation rules to validate the values of the color picker:

```rust
use filament::forms::ColorPicker;

ColorPicker::new("hex_color")
    .hex_color();

ColorPicker::new("hsl_color")
    .hsl()
    .regex(r"^hsl\(\s*(\d+)\s*,\s*(\d*(?:\.\d+)?%)\s*,\s*(\d*(?:\.\d+)?%)\)$");

ColorPicker::new("rgb_color")
    .rgb()
    .regex(r"^rgb\((\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3})\)$");

ColorPicker::new("rgba_color")
    .rgba()
    .regex(r"^rgba\((\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3}),\s*(\d*(?:\.\d+)?)\)$");
```

An empty optional field passes these rules, while badly formed text fails them.
