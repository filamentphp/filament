---
title: Themes
---

## Introduction

A panel's pages load a theme instead of your app's CSS. The default theme, `@filament-hq/ui/theme.css`, holds base styles for the whole page and every component's CSS. A custom theme imports it and overrides its CSS variables and classes:

```css
@import '@filament-hq/ui/theme.css';

:root {
    --fi-body-bg: oklch(1 0 0);
}
```

To load a custom theme, use `viteTheme()` in [Laravel PHP](../../laravel-php/docs/02-panels/03-themes.md), `vite_theme()` in [Laravel Rust](../../laravel-rust/docs/02-panels/03-themes.md) or `ViteTheme()` in [Laravel Go](../../laravel-go/docs/02-panels/03-themes.md).

Your app's own pages may use Filament's components without its base styles, by importing `@filament-hq/ui/components.css` from your app's CSS.

## Controlling the cascade

Both CSS entry points declare these layers in order, from lowest to highest priority:

1. `ui-sdk`: UI SDK's behavior styles, including keeping hidden parts hidden before hydration. Filament imports `@ui-sdk/core/layer.css` for you, not UI SDK's optional visual theme, `web.css`.
2. `filament.tokens`: the shared design scales, default palette colors and semantic `--fi-` variables that components use.
3. `filament.base`: component-scoped box sizing, plus document styles when you import `theme.css`.
4. `filament.components`: the styles for each component and its states.

Write your theme's overrides outside a layer, as in the examples on this page. Normal unlayered declarations take priority over Filament's layers, even when Filament's state selectors are more specific. You don't need `!important`. If you organize your own CSS into layers, declare your override layer after `filament.components`. Don't wrap Filament's import in another layer: that nests its layers and changes their priority relative to UI SDK's runtime styles.

Import Filament before other layered stylesheets so UI SDK's behavior layer is declared first. When combining it with Tailwind, declare the layer order before either import: Tailwind's reset goes below Filament, and its component and utility layers go above it.

```css
@layer ui-sdk, theme, base, filament, components, utilities;

@import '@filament-hq/ui/components.css';
@import 'tailwindcss';
```

Use `theme.css` instead for a panel theme. Write unlayered theme overrides after the imports.

The source ships through the Vite plugin with the frontend. On startup and when its source CSS changes, the plugin compiles Filament's two CSS entry points in the copy in `node_modules`. This separate Tailwind compilation doesn't read your application's prefix or compile-time theme settings. At runtime, however, Filament intentionally shares the foundation variables emitted by your application's theme. It doesn't ship Tailwind's Preflight reset or generate utility classes.

If your own CSS uses Tailwind imports or `@apply`, install and configure `@tailwindcss/vite` in your application as usual. Filament's compiler only processes Filament's CSS, not your theme's custom rules. Keep React modules free of CSS imports so visiting an application page doesn't load a panel's styles.

## Changing the design tokens

Tokens describe shared design decisions, rather than one CSS property on one component. Tailwind foundations such as spacing, typography and corner radius apply across components; Filament role tokens such as overlay elevation describe a particular purpose. Without a host Tailwind theme, literal fallbacks provide the defaults. Change shared variables on `:root` after importing the theme. For example, this reduces control and layout spacing selectively, with squarer corners, a different typeface and flat surfaces:

```css
@import '@filament-hq/ui/theme.css';

:root {
    --fi-control-density: 0.8;
    --fi-layout-density: 0.9;
    --radius-md: 0.125rem;
    --font-sans: 'Inter', ui-sans-serif, system-ui, sans-serif;
    --fi-control-shadow: 0 0 0 0 transparent;
    --fi-surface-shadow: 0 0 0 0 transparent;
    --fi-raised-shadow: 0 0 0 0 transparent;
    --fi-overlay-shadow: 0 0 0 0 transparent;
    --fi-modal-shadow: 0 0 0 0 transparent;
}
```

Load the font yourself. Component-only imports inherit the application's font family; the panel theme applies `--font-sans` to the body. Components use semantic size and line-height roles and ordinary Tailwind font-weight variables in either entry point.

Derived tokens resolve where they are declared. Set foundations and density factors on `:root`: changing `--fi-corner-radius` on one section doesn't recalculate its inherited `--fi-surface-radius`, and changing `--spacing` or a density factor on one form doesn't recalculate inherited control padding. To style only one component, override the role token it actually consumes or use its hook class.

### Sharing Tailwind foundations

If a foundation is used only by Filament, retain it with `@theme static` in your application's Tailwind stylesheet. Filament's isolated compilation isn't visible to your application's tree shaking. For example:

```css
@layer ui-sdk, theme, base, filament, components, utilities;

@import '@filament-hq/ui/theme.css';
@import 'tailwindcss';

@theme static {
    --spacing: 0.3rem;
    --font-sans: 'Inter', ui-sans-serif, system-ui, sans-serif;
}
```

The spacing unit defaults to `0.25rem`. Changing `--spacing` changes general dimensions, including icons and badges, as well as role-derived spacing. Use density factors instead when you want only the supported control or layout relationships to change. A literal customized through `@theme inline` can be inlined into your app's utilities without emitting the runtime variable Filament needs; it doesn't automatically propagate to Filament. Emit the shared variable with `@theme static` or declare it explicitly on `:root`.

With a Tailwind prefix, bridge only the foundations you customize to Filament's unprefixed names. For `prefix(tw)`, use these mappings; `*` means each shade `50`, `100`, `200`, `300`, `400`, `500`, `600`, `700`, `800`, `900` and `950`.

| Filament consumes | Prefixed source | Purpose |
| --- | --- | --- |
| `--spacing` | `--tw-spacing` | General dimensions and derived role spacing |
| `--font-sans` | `--tw-font-sans` | Panel body font family |
| `--font-weight-normal` | `--tw-font-weight-normal` | Normal text |
| `--font-weight-medium` | `--tw-font-weight-medium` | Labels, buttons, metadata and selected options |
| `--font-weight-semibold` | `--tw-font-weight-semibold` | Headings and active navigation |
| `--font-weight-bold` | `--tw-font-weight-bold` | Text configured with `bold` |
| `--text-xs` | `--tw-text-xs` | Caption size |
| `--text-sm` | `--tw-text-sm` | Body size |
| `--text-base` | `--tw-text-base` | Section title size |
| `--text-lg` | `--tw-text-lg` | Brand and large text size |
| `--text-xl` | `--tw-text-xl` | Extra-large text size |
| `--text-2xl` | `--tw-text-2xl` | Page heading size |
| `--radius-md` | `--tw-radius-md` | Corner baseline |
| `--container-7xl` | `--tw-container-7xl` | Maximum content width |
| `--color-zinc-*` | `--tw-color-zinc-*` | Default `gray` palette |
| `--color-amber-*` | `--tw-color-amber-*` | Default `primary` and `warning` palettes |
| `--color-red-*` | `--tw-color-red-*` | Default `danger` palette |
| `--color-green-*` | `--tw-color-green-*` | Default `success` palette |
| `--color-blue-*` | `--tw-color-blue-*` | Default `info` palette |

For example, this prefixed app customizes spacing and the panel font. Tailwind prefixes variables declared in `@theme`; the bridge is ordinary CSS outside that block:

```css
@layer ui-sdk, theme, base, filament, components, utilities;

@import '@filament-hq/ui/theme.css';
@import 'tailwindcss' prefix(tw);

@theme static {
    --spacing: 0.3rem;
    --font-sans: 'Inter', ui-sans-serif, system-ui, sans-serif;
}

:root {
    --spacing: var(--tw-spacing);
    --font-sans: var(--tw-font-sans);
}
```

Load Inter separately. For component-only imports, keep your application's body font rule too: components inherit it rather than assigning `--font-sans` themselves. Add a bridge for each additional customized foundation using the table, including each customized palette shade. Leave other foundations unbridged so Filament's standalone defaults remain available. No Filament Vite prefix option is needed.

### Setting typography

| Role | Size | Line height | Used for |
| --- | --- | --- | --- |
| Caption | `--fi-font-size-caption` | `--fi-line-height-caption` | Badges and text configured with `xs` |
| Body | `--fi-font-size-body` | `--fi-line-height-body` | Text and controls |
| Tight body | `--fi-font-size-body` | `--fi-line-height-tight` | Field labels, buttons, navigation, options and supporting text |
| Title | `--fi-font-size-title` | `--fi-line-height-title` | Section headings |
| Large text | `--fi-font-size-lg` | `--fi-line-height-lg` | Text configured with `lg` |
| Extra-large text | `--fi-font-size-xl` | `--fi-line-height-xl` | Text configured with `xl` |
| Brand | `--fi-font-size-brand` | `--fi-line-height-title` | Panel brand |
| Heading | `--fi-font-size-heading` | `--fi-line-height-heading` | Page heading |

Caption, body, title, large text, extra-large text and heading sizes default to Tailwind's `--text-xs`, `--text-sm`, `--text-base`, `--text-lg`, `--text-xl` and `--text-2xl` respectively. Tight body shares the body size; the brand shares the large text size. Line heights remain lengths in `rem`: body defaults to `1.5rem` (24px at a 16px root), tight body to `1.25rem` (20px). They don't follow Tailwind's paired unitless line-height ratios. Set length-valued line-height roles explicitly when your font or size changes need different proportions.

`--font-weight-normal`, `--font-weight-medium` and `--font-weight-semibold` control normal text, labels/buttons and emphasized text respectively. Text configured with `bold` follows `--font-weight-bold`, falling back to `700`. `--fi-letter-spacing-body` controls normal text tracking, `--fi-letter-spacing-title` section headings and the brand, and `--fi-letter-spacing-heading` page headings.

### Setting density, shape and elevation

| Tokens | Purpose |
| --- | --- |
| `--fi-control-density`, `--fi-layout-density` | Root-scoped factors, both defaulting to `1`, with a supported range of `0.5`–`1.5`. Each derivation clamps values to this range. |
| `--fi-control-min-height` | Minimum height of outer inputs, selects, buttons, navigation items, options and popup search. Takes the largest of body line height, caption line height plus two spacing units, and six spacing units for intrinsic badge/remove content, then adds twice the control block padding, with a `1.75rem` floor. The floor is `2.75rem` when the primary pointer is coarse. |
| `--fi-control-padding-inline`, `--fi-control-padding-block`, `--fi-control-gap` | Control/button padding and gaps, scaled by control density. Defaults are three, one and a half, and two spacing units respectively. |
| `--fi-item-padding`, `--fi-option-list-padding` | Padding for dropdown options, popup messages and navigation items scales with control density from two spacing units. The option list's inset stays at one spacing unit, independent of density. |
| `--fi-field-gap`, `--fi-schema-gap`, `--fi-section-padding`, `--fi-group-spacing`, `--fi-action-gap`, `--fi-page-padding` | Layout-density roles. Defaults are two, six, six, four, three and four spacing units respectively. Group spacing controls repeater-item gaps and padding. Page block padding is twice its role; inline padding is one, one and a half or two times it at the existing breakpoints. |
| `--fi-content-width`, `--fi-select-max-height` | Maximum panel content width, following `--container-7xl` with an `80rem` fallback, and select popup height, defaulting to `15rem`. The popup also respects UI SDK's available viewport height. Neither scales with density. |
| `--fi-corner-radius` | Shared rounding baseline, following `--radius-md` with a `0.375rem` fallback. Inputs, buttons, navigation tracks and dropdown overlays share this shape. |
| `--fi-surface-radius`, `--fi-overlay-radius`, `--fi-modal-radius` | Shape roles: cards/repeater items use twice the baseline, dropdown overlays use the baseline, and modals three times it. Override a role independently when your theme needs different proportions. |
| `--fi-option-radius`, `--fi-small-radius` | Options default to the overlay radius minus list padding, clamped at zero. The small radius is half the baseline, shared by badges and embedded clear/remove buttons. |
| `--fi-control-shadow`, `--fi-surface-shadow`, `--fi-raised-shadow`, `--fi-overlay-shadow`, `--fi-modal-shadow` | Five elevation roles, with dark-mode highlights designed separately. Raised items sit inside recessed tracks; overlays float above content. The modal role is reserved for modal components. Use `0 0 0 0 transparent` for flat surfaces so composed focus halos remain valid; `none` can't appear in a comma-separated shadow list. |
| `--fi-button-edge-shadow` | The solid button's inset top highlight and darker inner edge, separate from its elevation. |
| `--fi-border-width` | Width of surface outlines, dividers and resting control rings. |
| `--fi-focus-width`, `--fi-focus-offset`, `--fi-focus-halo-width` | Focus edge, offset on standalone controls, and soft field halo. Defaults to `1px`, `2px` and `3px`; focusing a field doesn't change its dimensions. |
| `--fi-opacity-disabled` | Disabled button and option opacity. Disabled field text and backgrounds have separate color tokens. |
| `--fi-motion-duration`, `--fi-motion-exit-duration`, `--fi-motion-easing` | Color, shadow and overlay transitions. Defaults to `120ms` for entrance and interaction, `90ms` for exit. |
| `--fi-button-press-offset` | The button's downward press feedback, defaulting to `1px`. |

Density changes only these approved role relationships. It doesn't scale icons, badges, embedded clear/remove targets, the topbar shell, breakpoints, font sizes, line heights, focus geometry, strokes or width limits. Navigation items inside the topbar still follow control density; the shell itself doesn't. With default foundations, embedded select clear and badge remove buttons have independent 20px minimum targets, including with a coarse primary pointer. This isn't a universal 44px target guarantee for every action. Review your theme's target sizes for its users and input devices.

Increasing shared `--spacing` intentionally grows icons and badges; control icons remain five ordinary spacing units, independent of density. The shared control minimum accounts for this content so single-line inputs, buttons, selects and populated multiple selects stay aligned when you combine customized spacing with density. Wrapped content may expand further. With default foundations and a 16px root, the minimum remains 30–42px across the supported control-density range, or at least 44px with a coarse primary pointer.

Reduced motion sets both durations and the press offset to zero. Retain that override when setting your own motion tokens.

Filament uses ordinary Tailwind utilities for general dimensions and internal semantic aliases such as `gap-fi-field`, `rounded-fi`, `text-fi-body` and `text-fi-muted` for roles. The aliases aren't an independent numeric scale. Prefer shared foundation or role overrides for a theme, and consumed role overrides or hook classes for changes specific to one component.

## Using components on application pages

Import only the component entry point from your application's stylesheet:

```css
@import '@filament-hq/ui/components.css';

/* Your application's document styles remain its own. */
body {
    font-family: Georgia, serif;
}
```

This includes tokens, UI SDK behavior styles and component styles. It normalizes box sizing and typography inside Filament component roots and popups, and removes the default margins from Filament's own headings and paragraphs. It doesn't reset the page's body, typography, color scheme or unrelated elements. Components inherit your application's font family.

The palette defaults are document-wide CSS variables, not an isolated theme per component. If your app uses the same variable names, its declarations override Filament's defaults; review both light and dark appearances. Set palette and semantic overrides on `:root`, where the semantic variables resolve, rather than changing a palette variable on an individual control.

Panel themes remain isolated by loading a new document when a visit crosses from an application page to a panel, or between panels. Visits within one panel remain client-side. Keep panel-specific CSS in that panel's theme, not in the shared JavaScript entry point.

## Changing colors

Use `--fi-divider-color` for section and input-affix separators, and `--fi-divider-subtle-color` for the lighter separators inside dropdowns. Set both on `:root` for light mode and `:root.dark` for dark mode when overriding the defaults.

Surface and control edges use `--fi-surface-ring-color`, `--fi-control-ring-color` and `--fi-control-hover-ring-color`. Disabled fields use `--fi-control-disabled-bg` for their background. The default edges, dividers, `--fi-hover-fill`, `--fi-track-fill` and `--fi-selected-fill` use translucent neutrals so they adapt to their surface. `--fi-raised-bg` separates an active item from its track. Selected labels stay neutral; `--fi-selected-indicator-color` accents their indicator.

Use `--fi-text-color` for content, `--fi-label-color` for labels, `--fi-muted-color` for supporting text and icons, and `--fi-placeholder-color` for placeholders. Focus uses `--fi-focus-ring-color` and `--fi-focus-halo-color`; invalid fields use `--fi-danger-ring-color` and `--fi-danger-halo-color` alongside `--fi-danger-text-color`.

Schema text uses `--fi-sc-text-color`; colored badges also use `--fi-sc-badge-bg` and `--fi-sc-badge-ring-color`. Its `fi-color-*` hooks select light and dark values from the configured semantic palette. Override these roles on the text hook when you need a component-specific treatment. Gray text and badges retain the shared neutral text and badge appearance.

Registered custom colors use `--fi-color-mode` (`light` or `dark`) to select their mode-specific values and `--fi-color-surface` to measure foreground contrast. The surface defaults to `--fi-body-bg`; sections set it to `--fi-surface-bg`. When you change a containing surface, declare its opaque sRGB color through `--fi-color-surface` on that container. See [registering custom colors](06-colors.md) for compositing limits and authored-color diagnostics.

Filament UI's colors are CSS variables with shades from `50` to `950`:

| Color | Default |
| --- | --- |
| `--gray-*` | `--color-zinc-*`, falling back to Zinc literals |
| `--primary-*` | `--color-amber-*`, falling back to Amber literals |
| `--danger-*` | `--color-red-*`, falling back to Red literals |
| `--success-*` | `--color-green-*`, falling back to Green literals |
| `--warning-*` | `--color-amber-*`, falling back to Amber literals |
| `--info-*` | `--color-blue-*`, falling back to Blue literals |

Override every shade of a color in your theme's `:root` to change it, such as `primary` to Blue:

```css
@import '@filament-hq/ui/theme.css';

:root {
    --primary-50: oklch(0.97 0.014 254.604);
    --primary-100: oklch(0.932 0.032 255.585);
    --primary-200: oklch(0.882 0.059 254.128);
    --primary-300: oklch(0.809 0.105 251.813);
    --primary-400: oklch(0.707 0.165 254.624);
    --primary-500: oklch(0.623 0.214 259.815);
    --primary-600: oklch(0.546 0.245 262.881);
    --primary-700: oklch(0.488 0.243 264.376);
    --primary-800: oklch(0.424 0.199 265.638);
    --primary-900: oklch(0.379 0.146 265.522);
    --primary-950: oklch(0.282 0.091 267.935);
}
```

### Setting the button's colors

The primary button uses `--fi-button-bg`, `--fi-button-hover-bg` and `--fi-button-color`. When you change `primary`, set them so the foreground contrasts with the background, such as white text and a darker hover for Blue:

```css
:root {
    --fi-button-color: oklch(1 0 0);
    --fi-button-hover-bg: var(--primary-700);
}
```

## Supporting dark mode

To add exact colors, light/dark pairs or numbered palettes for Text and passive badges, see [registering colors](06-colors.md). Registered custom colors use measured label selection; the existing semantic Text colors keep their component-specific styling unless explicitly registered.

Dark mode follows the `dark` class on `<html>`. Your application sets this class; the styles don't read or persist a preference. The panel theme also sets `color-scheme` so native controls follow it; component-only imports leave that to your application.

The `--fi-` variables name the surfaces and foregrounds that change in dark mode, such as `--fi-body-bg`, `--fi-surface-bg`, `--fi-control-bg`, `--fi-text-color`, `--fi-muted-color` and `--fi-focus-ring-color`. Dark elevation uses inset top highlights to separate near-black surfaces. Override tokens under `:root` for light mode and `:root.dark` for dark mode. An unlayered `:root` override also wins over the default dark values, so add a dark override when the value should differ:

```css
:root {
    --fi-surface-bg: oklch(1 0 0);
}

:root.dark {
    --fi-surface-bg: var(--gray-900);
}
```

## Styling CSS hook classes

Each part of a component has a semantic `fi-` class that you may style in your theme. Names follow the component and part they describe:

- The panel: `.fi-layout`, `.fi-topbar`, `.fi-logo`, `.fi-topbar-item`, `.fi-topbar-item-btn`, `.fi-topbar-item-label`, `.fi-main` and `.fi-header-heading`. The current page's navigation item also has `.fi-active`.
- Sections: `.fi-section`, `.fi-section-header`, `.fi-section-header-heading`, `.fi-section-header-description` and `.fi-section-content`.
- Fields: `.fi-fo-field`, `.fi-fo-field-label`, `.fi-fo-field-wrp-helper-text`, `.fi-fo-field-wrp-error-message`, `.fi-input-wrp`, `.fi-input`, `.fi-input-wrp-prefix` and `.fi-input-wrp-suffix`.
- Repeaters: `.fi-fo-repeater`, `.fi-fo-repeater-items`, `.fi-fo-repeater-item` and `.fi-fo-repeater-item-actions`.

Style a component's state, such as whether it's open or checked, from the `data-*` attributes it sets, not from classes. For example, a [custom field](custom-components#writing-a-custom-field) may set `data-required` on its label.

UI SDK owns the parts' `data-slot`, state attributes and positioning variables such as `--anchor-width` and `--available-height`. Keep those intact; use Filament's hook classes for visual overrides rather than generated IDs or UI SDK's internal selectors.

## Styling custom components

Since the theme is the panel's only CSS, it also holds the styles of your [custom components and fields](custom-components). Import them from their own files:

```css
@import '@filament-hq/ui/theme.css';
@import './rating.css';
```
