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

To load a custom theme, use `vite_theme()` in [Rust](../../rust/docs/02-panels/03-themes.md) or `WithViteTheme()` in [Go](../../go/docs/02-panels/03-themes.md).

Your app's own pages may use Filament's components without its base styles, by importing `@filament-hq/ui/components.css` from your app's CSS.

## Changing colors

Filament's colors are CSS variables with the same names and shades as Filament for Laravel PHP's, from `50` to `950`:

| Color | Default |
| --- | --- |
| `--gray-*` | Zinc |
| `--primary-*` | Amber |
| `--danger-*` | Red |
| `--success-*` | Green |
| `--warning-*` | Amber |
| `--info-*` | Blue |

Override every shade of a color in your theme's `:root` to change it.

### Setting the button's colors

The primary button uses `--fi-btn-bg`, `--fi-btn-hover-bg` and `--fi-text-on-primary`. When you change `primary`, set them so the text contrasts with the background, such as white text and a darker hover for Blue:

```css
:root {
    --fi-text-on-primary: oklch(1 0 0);
    --fi-btn-hover-bg: var(--primary-700);
}
```

## Supporting dark mode

Dark mode follows the `dark` class on `<html>`, as in Filament for Laravel PHP. The `--fi-` variables name the surfaces and text that change in dark mode, such as `--fi-body-bg`, `--fi-surface-bg`, `--fi-input-bg`, `--fi-text-color`, `--fi-muted-text-color` and `--fi-focus-ring-color`. Override them under `:root` for light mode and `.dark` for dark mode.

## Styling CSS hook classes

Each part of a component has a `fi-` class, reusing Filament for Laravel PHP's names where they exist, that you may style in your theme:

- The panel: `.fi-layout`, `.fi-topbar`, `.fi-logo`, `.fi-topbar-item`, `.fi-topbar-item-btn`, `.fi-topbar-item-label`, `.fi-main` and `.fi-header-heading`. The current page's navigation item also has `.fi-active`.
- Sections: `.fi-section`, `.fi-section-header`, `.fi-section-header-heading`, `.fi-section-header-description` and `.fi-section-content`.
- Fields: `.fi-fo-field`, `.fi-fo-field-label`, `.fi-fo-field-wrp-helper-text`, `.fi-fo-field-wrp-error-message`, `.fi-input-wrp`, `.fi-input`, `.fi-input-wrp-prefix` and `.fi-input-wrp-suffix`.
- Repeaters: `.fi-fo-repeater`, `.fi-fo-repeater-items`, `.fi-fo-repeater-item` and `.fi-fo-repeater-item-actions`.

Style a component's state, such as whether it's open or checked, from the `data-*` attributes it sets, not from classes. For example, a [custom field](custom-components#writing-a-custom-field) may set `data-required` on its label.
