---
title: Themes
---

## Introduction

A panel's pages load a theme instead of your app's CSS. By default, that's Filament's own, which holds the base styles and the styles of every component. You may load your own theme, which imports Filament's and overrides parts of it, using the `WithViteTheme()` method, passing the path of a CSS file that Vite builds:

```go
import "github.com/filamentphp/filament-go"

filament.NewPanel("admin").
	WithViteTheme("resources/css/filament/admin/theme.css")
```

Keep each panel's theme in `resources/css/filament/<panel>/theme.css`, and add it to the `input` of Laravel's Vite plugin in `vite.config.ts`:

```ts
laravel({
    input: ['resources/css/filament/admin/theme.css', 'resources/js/app.tsx'],
}),
```

## Writing a theme

A theme starts by importing Filament's default theme, then overrides its CSS variables and classes:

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

    /* White text contrasts with Blue 600, and with 700 on hover. */
    --fi-text-on-primary: oklch(1 0 0);
    --fi-btn-hover-bg: var(--primary-700);
}
```

Override every shade of a color to change it, and the [button's colors](../../../ui/docs/05-themes.md#setting-the-buttons-colors) so its text contrasts with the new color.

Filament's colors are CSS variables, such as `--primary-50` to `--primary-950` and `--gray-50` to `--gray-950`, and `--fi-` variables name the surfaces and text that change in dark mode. Each part of a component has a `fi-` class, such as `.fi-topbar`, that you may style. The [UI documentation on themes](../../../ui/docs/05-themes.md) lists them.

Since the theme is the panel's only CSS, it also holds the styles of your [custom components](../schemas/custom-components) and [custom fields](../forms/custom-fields). Import them from their own files:

```css
@import '@filament-hq/ui/theme.css';
@import './rating.css';
```
