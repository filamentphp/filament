---
title: Colors
---

## Introduction

Register color names and formats on a page, then define their values in your stylesheet. Text and passive badges share the registry and measured rendering rules. Registration does not prove that CSS exists. Missing or unsupported definitions leave the ordinary component styling in place and report a `data-color-diagnostic` attribute and console warning.

Typed custom color registration is available in Laravel Rust, Laravel Go and Laravel PHP. All three send the same registry and use the shared renderer.

The existing Text API remains available: semantic colors (`gray`, `primary`, `success`, `info`, `warning` and `danger`), size, weight, badges, callbacks and expressions retain their behavior. Custom registration extends color selection without changing typography or passive badge semantics. An unregistered built-in semantic color keeps its existing component-specific styling; explicitly registering that name opts it into the measured rules below.

## Registering names and formats

`page.colors` is an optional array. Each entry has a unique `name` matching `[a-z][a-z0-9-]*` and one of three formats:

| Entry | Stylesheet variables | Meaning |
| --- | --- | --- |
| `{ "name": "navy", "format": "single" }` | `--navy` | One exact color in both modes |
| `{ "name": "status", "format": "pair" }` | `--status-light`, `--status-dark` | Explicit mode-specific colors |
| `{ "name": "brand", "format": "palette", "shades": [50, 500, 900] }` | `--brand-50`, `--brand-500`, `--brand-900` | Existing shades for derived roles |

Shades are distinct integers from 0 to 1000; a palette cannot be empty. Registration rejects duplicates rather than overriding another registration implicitly. Calling the page's registration setter again replaces the previous list. Built-in stylesheet palettes such as `primary` can be registered as palettes using their existing shade numbers. The frontend and all backends send component choices as names, never CSS values. Runtime custom choices are checked against the rendering registry; unknown names are not applied and report `unregistered`.

Laravel Rust returns typed `ColorRegistration` values from `single()`, `pair()` and `palette()`. Invalid registration panics during configuration. Obtain a `Color` with `color()` before moving the registrations into the page:

```rust
use filament::{ColorRegistration, Page};
use filament::schema::Text;

let navy = ColorRegistration::single("navy");
let status = ColorRegistration::pair("status");
let brand = ColorRegistration::palette("brand", [50, 500, 900]);
let navy_color = navy.color();
let brand_color = brand.color();

Page::new("colors")
    .colors([navy, status, brand])
    .schema([
        Text::new("Enterprise")
            .color(navy_color)
            .badge(true),
        Text::new("Ready")
            .color(brand_color),
    ])
```

Rust rejects raw strings at Text's `color()` and the page's `colors()` call sites. Registration names and shade lists are checked at configuration time; compilation cannot prove registry membership or stylesheet definitions. `Color::Registered(String)` and deserialized expression values are runtime choices, checked by the frontend. `Color` now owns custom names and implements `Clone` rather than `Copy`; clone a choice when a callback needs to return it repeatedly. The six existing semantic variants and `Prop<Color>` setter remain available.

Laravel Go returns typed `ColorRegistration` values from `SingleColor()`, `PairedColor()` and `PaletteColor()`. Invalid configuration panics while it is constructed. Use the registration's `Color()` to select its name through the existing typed Text setter:

```go
import "github.com/filamentphp/filament-laravel-go"

var navy = filament.SingleColor("navy")
var status = filament.PairedColor("status")
var brand = filament.PaletteColor("brand", 50, 500, 900)
var colorsPage = filament.NewPage("colors").
    Colors(navy, status, brand).
    Schema([]filament.Component{
        filament.NewText("Enterprise").Color(navy.Color()).Badge(true),
        filament.NewText("Ready").Color(brand.Color()),
    })
```

Laravel PHP returns typed choices from `Color::single()`, `Color::pair()` and `Color::palette()`. Invalid configuration throws `InvalidArgumentException`. Pass these choices to `color()` alongside the existing semantic-string API:

```php
use Filament\Color;
use Filament\Page;
use Filament\Schema\Components\Text;

$navy = Color::single('navy');
$status = Color::pair('status');
$brand = Color::palette('brand', 50, 500, 900);

Page::make('colors')
    ->colors($navy, $status, $brand)
    ->schema([
        Text::make('Enterprise')->color($navy)->badge(true),
        Text::make('Ready')->color($brand),
    ]);
```

Both color and badge settings accept callbacks and existing expressions. A custom color callback returns a typed choice (`Color` in PHP and Rust, the registration's `Color()` in Go). Existing semantic callbacks still work. Expressions serialize choices to names and must resolve to a built-in semantic or registered name. Reset to the existing gray default with `color(Color::Gray)` in Rust, `color('gray')` in PHP or `Color(filament.ColorGray)` in Go. The last setter replaces the previous setting, including a callback. Dynamic registration itself is not a component expression.

Go validates resolved custom names against the page's registrations. PHP also checks custom expression results against that list; fixed values and callbacks use typed `Color` choices. This preserves invalid-value diagnostics while allowing registered colors through the same prop pipeline.

## Defining stylesheet values and surfaces

```css
:root {
    --navy: #1c398e;
    --status-light: #1e3a8a;
    --status-dark: #bfdbfe;
    --brand-50: #eff6ff;
    --brand-500: #3b82f6;
    --brand-900: #1e3a8a;
}

@supports (color: oklch(0.379 0.146 265.522)) {
    :root {
        --brand-900: oklch(0.379 0.146 265.522);
    }
}
```

Keep an authored sRGB base value before feature-gating newer color syntax. Selection uses browser-resolved sRGB and does not require `contrast-color()` or `color-mix()`. It does not invent a missing CSS fallback. The sRGB and enhanced definitions may resolve to slightly different colors, so test both.

Declare the actual opaque surface as `--fi-color-surface` on the container where it is painted. The shared page and Section styles declare their respective body and section surfaces. On a standalone host, set it yourself, together with `--fi-color-mode: light` or `dark`:

```css
.account-summary {
    --fi-color-surface: #ffffff;
    --fi-color-mode: light;
    background: var(--fi-color-surface);
}
```

Wrap standalone React components in `<Colors registrations={registrations}>`; panel pages receive the same provider automatically. The registry is not global. Measured styles apply on the client after hydration; server rendering and disabled JavaScript retain ordinary component styles. The renderer recalculates after prop changes, ancestor class/style/`data-theme` changes and preferred-color-scheme changes. Changing CSS rules or stylesheets without one of these signals requires a remount; arbitrary stylesheet mutation and animated surfaces are outside this slice.

## Selecting derived roles and preserving authored roles

Text uses an exact single or pair as its foreground without changing it. A passive badge uses that exact color as its surface in both modes (or the explicitly authored pair member), then chooses a readable black or white label. A requested navy badge never becomes a light-blue badge in dark mode.

For a palette, Text searches existing shades in ascending numeric order in light mode and descending order in dark mode. A badge uses the lightest/darkest registered shade as its surface and searches those same existing shades for its label. The first candidate reaching 4.5:1 wins; if none passes, the derived foreground uses whichever of black and white has higher measured contrast. This neutral is checked by the same WCAG formula. Generated tints and fixed-percentage mixes are not part of this slice.

The target is best-effort AA, 4.5:1 for normal text, against declared opaque sRGB surfaces. Known single-layer alpha colors composite over that surface for measurement; exact authored CSS values remain intact. Authored foregrounds below 4.5:1 report `authored-contrast-below-aa`, without being silently replaced. An unavailable surface reports `missing-or-unsupported-surface`; the renderer preserves supported exact values but cannot promise a readable derived label there.

Shadows, unknown ancestor opacity, images, gradients, blend modes, animated backgrounds, wide-gamut displays and glyph antialiasing are not covered. The surface declaration must match what your application paints. A diagnostic is not an accessibility fix; review authored conflicts yourself. Passive badges remain escaped text with no button role, keyboard stop or automatic live-region announcement.
