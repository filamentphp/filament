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

The Vite plugin compiles Filament's CSS separately from your application's Tailwind configuration. It doesn't include Preflight or generate utility classes. To share your application's spacing, typography or palette, [emit the corresponding CSS variables](#sharing-tailwind-foundations).

If your own CSS uses Tailwind imports or `@apply`, install and configure `@tailwindcss/vite` in your application as usual. Filament's compiler only processes Filament's CSS, not your theme's custom rules. Keep React modules free of CSS imports so visiting an application page doesn't load a panel's styles.

## Changing the design tokens

You can change shared CSS variables on `:root` after importing the theme. For example, this reduces spacing, squares the corners, changes the font and removes shadows:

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

Load the font separately. The panel theme applies `--font-sans` to the body; component-only imports inherit your application's font family.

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

The spacing unit defaults to `0.25rem`. Changing `--spacing` also resizes icons and badges. Use [density factors](#setting-density-shape-and-elevation) to change only control or layout spacing. Use `@theme static` or declare the variable on `:root`: `@theme inline` alone may not emit the runtime variable Filament needs.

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
| `--color-amber-*` | `--tw-color-amber-*` | Default `warning` palette |
| `--color-red-*` | `--tw-color-red-*` | Default `danger` palette |
| `--color-green-*` | `--tw-color-green-*` | Default `success` palette |
| `--color-blue-*` | `--tw-color-blue-*` | Default `primary` and `info` palettes |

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

[Unordered lists](pages-and-schemas#rendering-unordered-lists) use the caption, body, title, large and extra-large font sizes for `xs`, `sm`, `md`, `lg` and `xl` bullets respectively. The indentation follows the bullet size. Each item's content keeps its own typography.

`--font-weight-normal`, `--font-weight-medium` and `--font-weight-semibold` control normal text, labels/buttons and emphasized text respectively. Text configured with `bold` follows `--font-weight-bold`, falling back to `700`. `--fi-letter-spacing-body` controls normal text tracking, `--fi-letter-spacing-title` section headings and the brand, and `--fi-letter-spacing-heading` page headings.

### Setting density, shape and elevation

| Tokens | Purpose |
| --- | --- |
| `--fi-control-density`, `--fi-layout-density` | Root-scoped factors, both defaulting to `1`, with a supported range of `0.5`–`1.5`. Each derivation clamps values to this range. |
| `--fi-control-min-height` | Minimum height of inputs, selects, buttons, navigation items, options and popup search. It accounts for their content and padding, with a `1.75rem` floor, or `2.75rem` for a coarse primary pointer. |
| `--fi-control-padding-inline`, `--fi-control-padding-block`, `--fi-control-gap` | Control and button padding and gaps, scaled by control density. |
| `--fi-item-padding`, `--fi-option-list-padding` | Padding within options and around the option list. Only item padding scales with control density. |
| `--fi-field-gap`, `--fi-schema-gap`, `--fi-section-padding`, `--fi-group-spacing`, `--fi-action-gap`, `--fi-page-padding` | Spacing for fields, schemas, sections, repeater items, actions and pages, scaled by layout density. |
| `--fi-content-width`, `--fi-select-max-height` | Maximum panel content width, following `--container-7xl` with an `80rem` fallback, and select popup height, defaulting to `15rem`. The popup also respects UI SDK's available viewport height. Neither scales with density. |
| `--fi-corner-radius` | Shared rounding baseline, following `--radius-md` with a `0.375rem` fallback. Inputs, buttons, navigation tracks and dropdown overlays share this shape. |
| `--fi-surface-radius`, `--fi-overlay-radius`, `--fi-modal-radius` | Corner radii for cards and repeater items, dropdowns and modals. |
| `--fi-backdrop-bg` | The dimmed background behind a modal. |
| `--fi-option-radius`, `--fi-small-radius` | Options default to the overlay radius minus list padding, clamped at zero. The small radius is half the baseline, shared by badges and embedded clear/remove buttons. |
| `--fi-control-shadow`, `--fi-surface-shadow`, `--fi-raised-shadow`, `--fi-overlay-shadow`, `--fi-modal-shadow` | Five elevation roles, with dark-mode highlights designed separately. Raised items sit inside recessed tracks; overlays float above content. The modal role is reserved for modal components. Use `0 0 0 0 transparent` for flat surfaces so composed focus halos remain valid; `none` can't appear in a comma-separated shadow list. |
| `--fi-button-edge-shadow` | The solid button's inset top highlight and darker inner edge, separate from its elevation. |
| `--fi-border-width` | Width of surface outlines, dividers and resting control rings. |
| `--fi-focus-width`, `--fi-focus-offset`, `--fi-focus-halo-width` | Focus edge, offset on standalone controls, and soft field halo. Defaults to `1px`, `2px` and `3px`; focusing a field doesn't change its dimensions. |
| `--fi-opacity-disabled` | Disabled button and option opacity. Disabled field text and backgrounds have separate color tokens. |
| `--fi-motion-duration`, `--fi-motion-exit-duration`, `--fi-motion-easing` | Color, shadow and overlay transitions. Defaults to `120ms` for entrance and interaction, `90ms` for exit. |
| `--fi-button-press-offset` | The button's downward press feedback, defaulting to `1px`. |

Density changes control padding and gaps, item padding, and layout spacing. It doesn't scale typography, icons, badges, embedded clear/remove buttons, the topbar shell, breakpoints, focus rings, borders or width limits.

> [!WARNING]
> Review your theme's target sizes for its users and input devices. The coarse-pointer minimum applies to outer controls, not every action. Embedded select clear and badge remove buttons have independent 20px minimum targets with the default spacing.

Reduced motion sets both durations and the press offset to zero. Retain that override when setting your own motion tokens.

Use shared variables to customize a theme, and component-specific variables or [hook classes](#styling-css-hook-classes) to style one component.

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

Set `--primary` to change the accent for buttons, field focus and selected indicators. Set `--danger` for validation messages, required marks and invalid fields. You can override either color for one mode:

```css
:root {
    --primary: #6741b5;
    --primary-dark: #c4b5fd;
    --danger-light: #be123c;
    --danger-dark: #fda4af;
}
```

Filament checks the current mode's value first, then the single color, then the role's numbered shade. The same order applies to `success`, `warning` and `info` text. Keep `gray` as a numbered palette: Filament uses different neutral shades for surfaces, text and controls and ignores `--gray`, `--gray-light` and `--gray-dark`.

Check the contrast of your colors in both modes. CSS uses the values directly for focus, selection and errors. Only [components that measure colors](06-colors.md#selecting-derived-roles-and-preserving-authored-roles) interpret palette aliases and custom shade lists or calculate contrasting labels.

To change the accent in part of a page, add `fi-color-scope` to the container where you set the variables. This recalculates the button, focus, selection and validation defaults there. Set any overrides for those roles on that container too. Inherited mode-specific values still take precedence over a local single color, so override both modes if needed:

```css
.billing.fi-color-scope {
    --primary-light: #0f766e;
    --primary-dark: #5eead4;
}
```

Use `--fi-divider-color` for section and input-affix separators, and `--fi-divider-subtle-color` for the lighter separators inside dropdowns. Set both on `:root` for light mode and `:root.dark` for dark mode when overriding the defaults.

Surface and control edges use `--fi-surface-ring-color`, `--fi-control-ring-color` and `--fi-control-hover-ring-color`. Disabled fields use `--fi-control-disabled-bg` for their background. The default edges, dividers, `--fi-hover-fill`, `--fi-track-fill` and `--fi-selected-fill` use translucent neutrals so they adapt to their surface. `--fi-raised-bg` separates an active item from its track. Selected labels stay neutral; `--fi-selected-indicator-color` accents their indicator.

Use `--fi-text-color` for content, `--fi-label-color` for labels, `--fi-muted-color` for supporting text and icons, and `--fi-placeholder-color` for placeholders. Focus uses `--fi-focus-ring-color` and `--fi-focus-halo-color`; invalid fields use `--fi-danger-ring-color` and `--fi-danger-halo-color` alongside `--fi-danger-text-color`.

Plain schema text uses `--fi-sc-text-color`. Its `fi-color-*` hooks select light and dark values from the configured semantic palette. Schema badges use the same [palette and label selection](06-colors.md#selecting-derived-roles-and-preserving-authored-roles) as standalone badges and the shared `--fi-surface-ring-color` for their outline.

Custom colors use `--fi-color-mode` (`light` or `dark`) to select their mode-specific values and `--fi-color-surface` to measure foreground contrast. The surface defaults to `--fi-body-bg`; sections set it to `--fi-surface-bg`. When you change a containing surface, declare its opaque sRGB color through `--fi-color-surface` on that container. See [using custom colors](06-colors.md) for compositing limits and authored-color diagnostics.

Filament UI's colors are CSS variables with shades from `50` to `950`:

| Color | Default |
| --- | --- |
| `--gray-*` | `--color-zinc-*`, falling back to Zinc literals |
| `--primary-*` | `--color-blue-*`, falling back to Blue literals |
| `--danger-*` | `--color-red-*`, falling back to Red literals |
| `--success-*` | `--color-green-*`, falling back to Green literals |
| `--warning-*` | `--color-amber-*`, falling back to Amber literals |
| `--info-*` | `--color-blue-*`, falling back to Blue literals |

To keep different shades for each role, override the numbered shades on `:root` instead of setting a single color or pair. For example, you can explicitly define the default Blue palette without following the host's `--color-blue-*` values:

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

### Using a monochrome primary color

To use near-black in light mode and white in dark mode without changing other semantic colors, set a pair for `primary`:

```css
:root {
    --primary-light: var(--gray-950);
    --primary-dark: white;
}

:root.dark {
    --fi-button-color: var(--gray-950);
}
```

Once JavaScript runs, solid primary buttons and primary badges use the pair for their backgrounds and choose contrasting labels. Outlined primary buttons use the pair for their text and border instead. The `--fi-button-color` fallback keeps the label readable on a white button before JavaScript runs or when it's disabled.

### Setting the button's colors

Form submit buttons use `primary`. Repeater buttons that add or insert an item use `gray`. You can override these palettes in your theme. Both use the same [color rules as standalone buttons](06-colors.md#coloring-standalone-buttons-and-badges).

The base CSS uses `--fi-button-bg`, `--fi-button-hover-bg` and `--fi-button-color` as fallbacks. To customize the colors that Button selects at runtime, set a single color, a light/dark pair or a palette for `primary`, or change the numbered shades for `gray`.

## Supporting dark mode

To add exact colors, light/dark pairs or numbered palettes for Text, Button and Badge, see [using colors](06-colors.md).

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
- Schemas: `.fi-sc`, `.fi-sc-item`, `.fi-sc-text` and `.fi-sc-unordered-list`.
- Sections: `.fi-section`, `.fi-section-header`, `.fi-section-header-heading`, `.fi-section-header-description` and `.fi-section-content`.
- Fields: `.fi-fo-field`, `.fi-fo-field-label`, `.fi-fo-field-label-required-mark`, `.fi-fo-field-wrp-helper-text`, `.fi-fo-field-wrp-error-message`, `.fi-input-wrp`, `.fi-input`, `.fi-input-wrp-prefix` and `.fi-input-wrp-suffix`.
- Repeaters: `.fi-fo-repeater`, `.fi-fo-repeater-items`, `.fi-fo-repeater-item` and `.fi-fo-repeater-item-actions`.
- Entries: `.fi-entry`, `.fi-entry-label`, `.fi-entry-content`, `.fi-entry-value`, `.fi-repeatable` and `.fi-repeatable-table`.

Style a component's state, such as whether it's open or checked, from the `data-*` attributes it sets, not from classes. For example, a [custom field](custom-components#writing-a-custom-field) may set `data-required` on its label.

UI SDK owns the parts' `data-slot`, state attributes and positioning variables such as `--anchor-width` and `--available-height`. Keep those intact; use Filament's hook classes for visual overrides rather than generated IDs or UI SDK's internal selectors.

## Styling custom components

Since the theme is the panel's only CSS, it also holds the styles of your [custom components and fields](custom-components). Import them from their own files:

```css
@import '@filament-hq/ui/theme.css';
@import './rating.css';
```
