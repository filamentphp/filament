---
title: Themes
---

## Introduction

A panel's pages load a theme instead of your app's CSS. The default theme, `@filament-hq/ui/theme.css`, holds base styles for the whole page and every component's CSS. A custom theme imports it and overrides its CSS variables and classes:

```css
@import '@filament-hq/ui/theme.css';

:root {
    --fi-body-bg: oklch(0.985 0 0);
}

:root.dark {
    --fi-body-bg: var(--gray-950);
}
```

To load a custom theme, use `viteTheme()` in [Laravel PHP](../../laravel-php/docs/02-panels/03-themes.md), `vite_theme()` in [Laravel Rust](../../laravel-rust/docs/02-panels/03-themes.md) or `ViteTheme()` in [Laravel Go](../../laravel-go/docs/02-panels/03-themes.md).

## Building a custom theme

Add the theme to the Laravel Vite plugin's `input` array in [your Vite configuration](overview#configuring-the-vite-plugin). Keep the entries for your application's stylesheets and JavaScript:

```ts
import laravel from 'laravel-vite-plugin'

laravel({
    input: [
        'resources/css/app.css',
        'resources/css/filament/admin/theme.css',
        'resources/js/app.tsx',
    ],
})
```

## Controlling the cascade

Both CSS entry points declare these layers, from lowest to highest priority:

1. `ui-sdk`: UI SDK's behavior styles.
2. `filament.tokens`: design scales, palettes and the `--fi-` variables.
3. `filament.base`: box sizing, plus document styles in `theme.css`.
4. `filament.components`: each component's styles.

Write your overrides outside a layer, as in the examples on this page. They win over Filament's layers without `!important`. Don't wrap Filament's import in a layer of your own.

When you also use Tailwind, declare the layer order before both imports, so Tailwind's reset sits below Filament and its utilities above:

```css
@layer ui-sdk, theme, base, filament, components, utilities;

@import '@filament-hq/ui/theme.css';
@import 'tailwindcss';
```

The Vite plugin compiles Filament's CSS on its own. If your theme uses Tailwind imports or `@apply`, configure `@tailwindcss/vite` in your app. Keep CSS imports out of React modules, so app pages don't load a panel's styles.

## Using components on application pages

Your app's own pages may use Filament's components without its page-wide base styles. Import the component entry point from your app's CSS:

```css
@import '@filament-hq/ui/components.css';
```

Components inherit your page's font. Set palette and `--fi-` overrides on `:root`, as in a panel theme.

## Changing the design tokens

Set shared variables on `:root` after the import. For example, this reduces spacing, squares the corners, changes the font and removes shadows:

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

Load the font separately. Set foundations and density factors on `:root`, since derived tokens don't recalculate where you override them on one element. To style one component, override its own token or [hook class](#styling-css-hook-classes).

### Sharing Tailwind foundations

Filament reads Tailwind's foundation variables: `--spacing`, `--font-sans`, `--font-serif`, `--font-mono`, `--font-weight-*`, `--text-*`, `--radius-md`, `--container-7xl`, `--breakpoint-lg` and `--color-*`. To share your app's values, declare them with `@theme static`, so Tailwind emits them even when your own classes don't use them:

```css
@layer ui-sdk, theme, base, filament, components, utilities;

@import '@filament-hq/ui/theme.css';
@import 'tailwindcss';

@theme static {
    --spacing: 0.3rem;
    --font-sans: 'Inter', ui-sans-serif, system-ui, sans-serif;
}
```

Panel navigation switches from the mobile drawer to the desktop layout at `--breakpoint-lg`, which defaults to `64rem`.

With a Tailwind prefix, such as `prefix(tw)`, map each customized variable back to the name Filament reads:

```css
:root {
    --spacing: var(--tw-spacing);
    --font-sans: var(--tw-font-sans);
}
```

### Setting typography

| Role | Size | Line height | Used for |
| --- | --- | --- | --- |
| Caption | `--fi-font-size-caption` | `--fi-line-height-caption` | Badges and `xs` text |
| Body | `--fi-font-size-body` | `--fi-line-height-body` | Text and controls |
| Tight body | `--fi-font-size-body` | `--fi-line-height-tight` | Labels, buttons, navigation, options and supporting text |
| Title | `--fi-font-size-title` | `--fi-line-height-title` | Section headings |
| Large text | `--fi-font-size-lg` | `--fi-line-height-lg` | `lg` text |
| Extra-large text | `--fi-font-size-xl` | `--fi-line-height-xl` | `xl` text |
| Brand | `--fi-font-size-brand` | `--fi-line-height-title` | Panel brand |
| Heading | `--fi-font-size-heading` | `--fi-line-height-heading` | Page heading |

Sizes default to Tailwind's `--text-*` scale. Line heights are `rem` lengths, so set them too when you change sizes. `--font-weight-normal`, `--font-weight-medium`, `--font-weight-semibold` and `--font-weight-bold` set weights, and `--fi-letter-spacing-body`, `--fi-letter-spacing-title` and `--fi-letter-spacing-heading` set tracking.

### Setting density, shape and elevation

| Tokens | Purpose |
| --- | --- |
| `--fi-control-density`, `--fi-layout-density` | Factors from `0.5` to `1.5`, both defaulting to `1`, that scale control and layout spacing |
| `--fi-control-min-height` | Minimum height of inputs, buttons, navigation items and options |
| `--fi-control-padding-inline`, `--fi-control-padding-block`, `--fi-control-gap` | Control padding and gaps |
| `--fi-inset-button-size`, `--fi-inset-button-radius` | Size and rounding of square icon buttons embedded in a control or a repeater item's header, such as an input's copy button and attached actions. A select's smaller clear button keeps `--fi-small-radius` |
| `--fi-item-padding`, `--fi-option-list-padding` | Padding in options and around option lists |
| `--fi-field-gap`, `--fi-schema-gap`, `--fi-section-padding`, `--fi-group-spacing`, `--fi-action-gap`, `--fi-page-padding` | Layout spacing |
| `--fi-logo-height` | Height of the panel's logo, `1.5rem` by default |
| `--fi-sidebar-width`, `--fi-collapsed-sidebar-width` | Expanded sidebar and mobile drawer width, and the width of the desktop icon rail |
| `--fi-content-width`, `--fi-select-max-height` | Maximum content width on ordinary panel pages and maximum select popup height |
| `--fi-corner-radius` | Shared rounding, following `--radius-md` |
| `--fi-surface-radius`, `--fi-overlay-radius`, `--fi-modal-radius`, `--fi-option-radius`, `--fi-small-radius` | Radii of cards, dropdowns, modals, options and badges |
| `--fi-backdrop-bg` | The background behind a modal |
| `--fi-control-shadow`, `--fi-surface-shadow`, `--fi-raised-shadow`, `--fi-overlay-shadow`, `--fi-modal-shadow` | Elevation. Use `0 0 0 0 transparent`, not `none`, for a flat surface |
| `--fi-button-edge-shadow` | The solid button's inner edge |
| `--fi-border-width` | Outlines, dividers and control rings |
| `--fi-focus-width`, `--fi-focus-offset`, `--fi-focus-halo-width` | Focus rings |
| `--fi-opacity-disabled` | Disabled buttons and options |
| `--fi-motion-duration`, `--fi-motion-exit-duration`, `--fi-motion-easing` | Transitions |
| `--fi-button-press-offset` | The button's press movement |

Reduced motion sets the durations and press offset to zero. Keep that override when you set your own motion tokens.

### Styling image stacks

| Tokens | Purpose |
| --- | --- |
| `--fi-image-stack-overlap` | How far each stacked image overlaps the one before it |
| `--fi-image-stack-ring-width` | The ring that separates stacked images, in the color of the surface beneath |
| `--fi-image-remaining-count-font-size` | The text size of an image entry's or image column's `+N` count of images its limit hides |

## Changing colors

Set `--primary` to change the accent for buttons, focus and selection, and `--danger` for errors and invalid fields. Add `-light` or `-dark` to set one mode:

```css
:root {
    --primary: #6741b5;
    --primary-dark: #c4b5fd;
    --danger-light: #be123c;
    --danger-dark: #fda4af;
}
```

`success`, `warning` and `info` work the same way. `gray` always uses numbered shades. Check contrast in both modes. To set every shade of a palette, override `--primary-50` through `--primary-950` instead. See [colors](colors) for color names your components accept.

To change the accent in one part of a page, add `fi-color-scope` to a container and set the variables on it:

```css
.billing.fi-color-scope {
    --primary-light: #0f766e;
    --primary-dark: #5eead4;
}
```

A mode-specific value set on `:root` wins over a single color set on the container, so set both modes there if the theme sets them.

Surfaces, text and controls use their own color tokens:

| Tokens | Purpose |
| --- | --- |
| `--fi-body-bg`, `--fi-surface-bg`, `--fi-raised-bg`, `--fi-control-bg`, `--fi-control-disabled-bg` | Backgrounds of the page, cards, raised items, controls and disabled fields |
| `--fi-text-color`, `--fi-label-color`, `--fi-muted-color`, `--fi-placeholder-color`, `--fi-sc-text-color` | Content, labels, supporting text, placeholders and schema text |
| `--fi-surface-ring-color`, `--fi-control-ring-color`, `--fi-control-hover-ring-color` | Edges of surfaces and controls |
| `--fi-divider-color`, `--fi-divider-subtle-color` | Separators, and the lighter separators in dropdowns |
| `--fi-hover-fill`, `--fi-track-fill`, `--fi-selected-fill`, `--fi-selected-indicator-color` | Hovered items, tracks, selected items and their indicator |
| `--fi-stripe-fill` | Every other row of a striped table |
| `--fi-focus-ring-color`, `--fi-focus-halo-color` | Focus |
| `--fi-danger-text-color`, `--fi-danger-ring-color`, `--fi-danger-halo-color` | Invalid fields |
| `--fi-button-bg`, `--fi-button-hover-bg`, `--fi-button-color` | Solid button colors before Filament picks shades in the browser |
| `--fi-toggle-bg` | Toggle track color before Filament picks shades in the browser |
| `--fi-toggle-thumb-bg` | Toggle thumb color, resolved against the track in the browser |
| `--fi-toggle-off-bg` | Track color of a toggle that is off without an `offColor` |
| `--fi-color-surface`, `--fi-color-mode` | The surface and mode that [colors](colors#defining-stylesheet-values-and-surfaces) contrast with |

### Using a monochrome primary color

To use near-black in light mode and white in dark mode, set a pair for `primary` and a readable dark-mode button label:

```css
:root {
    --primary-light: var(--gray-950);
    --primary-dark: white;
}

:root.dark {
    --fi-button-color: var(--gray-950);
}
```

## Supporting dark mode

Dark mode follows the `dark` class on `<html>`, which each panel sets from its appearance settings. An override on `:root` also applies in dark mode, so add a `:root.dark` override whenever the dark value should differ:

```css
:root {
    --fi-surface-bg: oklch(1 0 0);
}

:root.dark {
    --fi-surface-bg: var(--gray-900);
}
```

## Changing the width of authentication cards

Authentication pages use the simple layout. To change the width of all medium centered schemas in that layout, add this rule to your panel's theme:

```css
.fi-simple-page-content .fi-sc-center-content.fi-width-md {
    width: 32rem;
}
```

For a custom width on just one centered schema, add a class to its `Center` component using extra attributes and target `.fi-sc-center-content` inside it.

## Styling CSS hook classes

Each part of a component has a `fi-` class that you may style in your theme:

- The panel: `.fi-layout`, `.fi-skip-link`, `.fi-topbar-ctn`, `.fi-topbar`, `.fi-topbar-start`, `.fi-logo`, `.fi-main-ctn`, `.fi-main`, `.fi-page`, `.fi-header`, `.fi-header-heading`, `.fi-header-subheading`, `.fi-header-actions-ctn` and `.fi-page-content`.
- The brand: `.fi-logo` holds the brand name or `.fi-logo-img` images in the topbar, the mobile drawer's header and simple headers. With a dark mode logo, `.fi-logo-light` and `.fi-logo-dark` mark each appearance's logo.
- Sidebar navigation: `.fi-sidebar`, `.fi-main-sidebar`, `.fi-sidebar-open`, `.fi-sidebar-nav`, `.fi-sidebar-nav-groups`, `.fi-sidebar-item`, `.fi-sidebar-item-btn`, `.fi-sidebar-item-icon` and `.fi-sidebar-item-label`. The desktop toggle uses `.fi-topbar-open-collapse-sidebar-btn` and `.fi-topbar-close-collapse-sidebar-btn`. The mobile drawer also uses `.fi-sidebar-header`, `.fi-sidebar-close-overlay`, `.fi-topbar-open-sidebar-btn` and `.fi-topbar-close-sidebar-btn`.
- Sidebar groups: `.fi-sidebar-group`, `.fi-collapsible`, `.fi-sidebar-group-btn`, `.fi-sidebar-group-label`, `.fi-sidebar-group-collapse-btn`, `.fi-sidebar-group-items` and `.fi-sidebar-group-dropdown-trigger-btn`. The group menu heading uses `.fi-dropdown-header`.
- Top navigation: `.fi-topbar-nav-groups`, `.fi-topbar-item`, `.fi-topbar-item-btn`, `.fi-topbar-item-icon`, `.fi-topbar-item-label` and `.fi-topbar-group-toggle-icon`.
- Navigation menus: `.fi-sidebar-group-dropdown` and `.fi-topbar-group-menu` use `.fi-dropdown-panel` with `.fi-dropdown-list-item` links, `.fi-dropdown-list-item-icon` and `.fi-dropdown-list-item-label`. The current navigation item and its group also have `.fi-active`.
- Simple pages: `.fi-simple-layout`, `.fi-simple-main`, `.fi-simple-page-content`, `.fi-simple-header`, `.fi-simple-header-heading` and `.fi-simple-header-subheading`.
- Panel actions: `.fi-topbar-end` in the topbar and `.fi-simple-page-actions` below a simple page.
- Schemas: `.fi-sc`, `.fi-sc-item`, `.fi-sc-center`, `.fi-sc-center-content`, `.fi-sc-text` and `.fi-sc-unordered-list`.
- Sections: `.fi-section`, `.fi-section-header`, `.fi-section-header-heading`, `.fi-section-header-description` and `.fi-section-content`.
- Fields: `.fi-fo-field`, `.fi-fo-field-label`, `.fi-fo-field-label-required-mark`, `.fi-fo-field-wrp-helper-text`, `.fi-fo-field-wrp-error-message`, `.fi-input-wrp`, `.fi-input`, `.fi-input-wrp-prefix` and `.fi-input-wrp-suffix`.
- Repeaters: `.fi-fo-repeater`, `.fi-fo-repeater-items`, `.fi-fo-repeater-item` and `.fi-fo-repeater-item-actions`.
- Key-value fields: `.fi-fo-key-value`, which also has the repeater and `.fi-repeatable-table` classes.
- Entries: `.fi-in-entry`, `.fi-in-entry-label-col`, `.fi-in-entry-label`, `.fi-in-entry-content-col`, `.fi-in-entry-content`, `.fi-in-placeholder`, `.fi-in-text`, `.fi-in-text-item`, `.fi-in-repeatable` and `.fi-repeatable-table`.

Style states, such as open or checked, with the `data-*` attributes components set, not classes. Leave UI SDK's `data-slot` attributes and positioning variables alone.

## Styling custom components

The theme is the panel's only CSS, so it also holds your [custom components](custom-components)' styles. Import them from their own files:

```css
@import '@filament-hq/ui/theme.css';
@import './rating.css';
```
