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

The source ships through the Vite plugin with the frontend. On startup and when its source CSS changes, the plugin compiles Filament's two CSS entry points in the copy in `node_modules`. This is a separate Tailwind compilation, so your application's prefix and theme settings don't change Filament's styles. It doesn't ship Tailwind's Preflight reset or generate utility classes.

If your own CSS uses Tailwind imports or `@apply`, install and configure `@tailwindcss/vite` in your application as usual. Filament's compiler only processes Filament's CSS, not your theme's custom rules. Keep React modules free of CSS imports so visiting an application page doesn't load a panel's styles.

## Changing the design tokens

Tokens describe shared design decisions, rather than one CSS property on one component. Foundations such as spacing, typography and corner radius apply across components; role tokens such as overlay elevation describe a particular purpose. Change them on `:root` after importing the theme. For example, this makes the whole interface more compact, with squarer corners, a different typeface and flat surfaces:

```css
@import '@filament-hq/ui/theme.css';

:root {
    --fi-spacing: 0.225rem;
    --fi-corner-radius: 0.125rem;
    --fi-font-family: 'Inter', ui-sans-serif, system-ui, sans-serif;
    --fi-control-shadow: 0 0 0 0 transparent;
    --fi-surface-shadow: 0 0 0 0 transparent;
    --fi-raised-shadow: 0 0 0 0 transparent;
    --fi-overlay-shadow: 0 0 0 0 transparent;
    --fi-modal-shadow: 0 0 0 0 transparent;
}
```

Load the font yourself. Component-only imports inherit the application's font family; the panel theme applies `--fi-font-family` to the body. Components use their own size, weight and line-height tokens in either entry point.

Derived tokens resolve where they are declared. Set shared scales on `:root`: changing `--fi-corner-radius` on one section doesn't recalculate its inherited `--fi-surface-radius`, and changing `--fi-spacing` on one form doesn't recalculate inherited control padding. To style only one component, override the role token it actually consumes or use its hook class.

### Setting typography

| Role | Size | Line height | Used for |
| --- | --- | --- | --- |
| Caption | `--fi-font-size-caption` | `--fi-line-height-caption` | Selected-option badges |
| Body | `--fi-font-size-body` | `--fi-line-height-body` | Text and controls |
| Compact body | `--fi-font-size-body` | `--fi-line-height-compact` | Field labels, buttons, navigation, options and supporting text |
| Title | `--fi-font-size-title` | `--fi-line-height-title` | Section headings |
| Brand | `--fi-font-size-brand` | `--fi-line-height-title` | Panel brand |
| Heading | `--fi-font-size-heading` | `--fi-line-height-heading` | Page heading |

`--fi-font-weight-body`, `--fi-font-weight-medium` and `--fi-font-weight-strong` control normal text, labels/buttons and emphasized text respectively. `--fi-letter-spacing-body` controls normal text tracking, `--fi-letter-spacing-title` section headings and the brand, and `--fi-letter-spacing-heading` page headings. Change sizes and line heights together when your font needs different proportions.

### Setting density, shape and elevation

| Tokens | Purpose |
| --- | --- |
| `--fi-spacing` | Spacing unit for padding, gaps and small dimensions. Defaults to `0.25rem`. |
| `--fi-control-min-height` | Minimum height of inputs, selects and buttons. Defaults to nine spacing units; text and padding can make a control taller. |
| `--fi-control-padding-inline`, `--fi-control-padding-block` | Shared control/button padding. To reduce control density independently of the rest of the page, reduce block padding and minimum height together. |
| `--fi-content-width`, `--fi-popup-height` | Maximum panel content width and select popup height. The popup also respects UI SDK's available viewport height. |
| `--fi-corner-radius` | Shared rounding baseline, defaulting to `0.375rem`. Inputs, buttons, navigation tracks and dropdown overlays share this shape. |
| `--fi-surface-radius`, `--fi-overlay-radius`, `--fi-modal-radius` | Shape roles: cards/repeater items use twice the baseline, dropdown overlays use the baseline, and modals three times it. Override a role independently when your theme needs different proportions. |
| `--fi-option-radius`, `--fi-badge-radius` | Options default to the overlay radius minus its list padding; badges to half the baseline. |
| `--fi-control-shadow`, `--fi-surface-shadow`, `--fi-raised-shadow`, `--fi-overlay-shadow`, `--fi-modal-shadow` | Five elevation roles, with dark-mode highlights designed separately. Raised items sit inside recessed tracks; overlays float above content. The modal role is reserved for modal components. Use `0 0 0 0 transparent` for flat surfaces so composed focus halos remain valid; `none` can't appear in a comma-separated shadow list. |
| `--fi-button-edge-shadow` | The solid button's inset top highlight and darker inner edge, separate from its elevation. |
| `--fi-border-width` | Width of surface outlines, dividers and resting control rings. |
| `--fi-focus-width`, `--fi-focus-offset`, `--fi-focus-halo-width` | Focus edge, offset on standalone controls, and soft field halo. Defaults to `1px`, `2px` and `3px`; focusing a field doesn't change its dimensions. |
| `--fi-opacity-disabled` | Disabled button and option opacity. Disabled field text and backgrounds have separate color tokens. |
| `--fi-motion-duration`, `--fi-motion-exit-duration`, `--fi-motion-easing` | Color, shadow and overlay transitions. Defaults to `120ms` for entrance and interaction, `90ms` for exit. |
| `--fi-button-press-offset` | The button's downward press feedback, defaulting to `1px`. |

Reduced motion sets both durations and the press offset to zero. Retain that override when setting your own motion tokens.

Filament's internal Tailwind aliases use names such as `gap-fi-6`, `rounded-fi`, `text-fi-body` and `text-fi-muted`. They resolve directly to the `--fi-` tokens; they don't redefine your application's Tailwind spacing, fonts or colors. Prefer token overrides for a theme, and hook classes for changes specific to one component.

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

Surface and control edges use `--fi-surface-ring-color`, `--fi-control-ring-color` and `--fi-control-hover-ring-color`. The default edges, dividers, `--fi-hover-fill`, `--fi-track-fill` and `--fi-selected-fill` use translucent neutrals so they adapt to their surface. `--fi-raised-bg` separates an active item from its track. Selected labels stay neutral; `--fi-selected-indicator-color` accents their indicator.

Use `--fi-text-color` for content, `--fi-label-color` for labels, `--fi-muted-color` for supporting text and icons, and `--fi-placeholder-color` for placeholders. Focus uses `--fi-focus-ring-color` and `--fi-focus-halo-color`; invalid fields use `--fi-danger-ring-color` and `--fi-danger-halo-color` alongside `--fi-danger-text-color`.

Filament UI's colors are CSS variables with the same names and shades as the Livewire-based implementation's, from `50` to `950`:

| Color | Default |
| --- | --- |
| `--gray-*` | Zinc |
| `--primary-*` | Amber |
| `--danger-*` | Red |
| `--success-*` | Green |
| `--warning-*` | Amber |
| `--info-*` | Blue |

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

Each part of a component has a semantic `fi-` class that you may style in your theme. Names follow the component and part they describe; some are shared with the Livewire-based implementation:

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
