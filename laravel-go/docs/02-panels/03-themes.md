---
title: Themes
---

## Introduction

A panel loads Filament's default theme instead of your application's CSS, or [your own theme](#using-a-custom-theme).

## Loading the theme

Use `filamentVite` once in your root view's `<head>`, before `{{.Head}}`, passing your application's JavaScript entry point:

```html
{{filamentVite "resources/js/app.tsx"}}
```

In a panel, the function loads the panel's theme, your entry point and Filament's page module. Outside a panel, it loads only your entry point and any stylesheets you pass after it, such as `{{filamentVite "resources/js/app.tsx" "resources/css/app.css"}}`, so keep your application's CSS out of your JavaScript imports.

`filamentVite` replaces your root view's `viteReactRefresh` and `vite` calls. It supports React Refresh in development and Laravel Go's production manifest, CSP nonces and integrity hashes.

Keep `{{.Body}}` in the body and your application's `createPageResolver()` setup. The [shared page resolver](../../../ui/docs/02-pages-and-schemas.md) loads a fresh document when a visit enters or leaves a panel, so their styles don't accumulate.

## Using a custom theme

To use your own theme, pass its CSS file to `ViteTheme()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	ViteTheme("resources/css/filament/admin/theme.css")
```

Add that file to the Laravel Vite plugin's `input` array in `vite.config.ts`:

```ts
import laravel from 'laravel-vite-plugin'

laravel({
    input: ['resources/css/filament/admin/theme.css', 'resources/js/app.tsx'],
})
```

Start the theme with:

```css
@import '@filament-hq/ui/theme.css';
```

Load panel CSS through the theme, never through React imports. See the [shared theme guide](../../../ui/docs/08-themes.md) for tokens, light and dark styling, and component-only styles.

## Replacing the default icons

To replace Filament's default icons, pass `iconAliases` to the Filament Vite plugin, as the [Icons UI documentation](../../../ui/docs/10-icons.md#replacing-the-default-icons) describes.

## Supporting dark mode

Filament's components follow the `dark` class on `<html>`. To follow the user's operating system, add this script to your root view's `<head>`:

```html
<script>
    (() => {
        const query = matchMedia('(prefers-color-scheme: dark)')
        const apply = () => document.documentElement.classList.toggle('dark', query.matches)

        apply()
        query.addEventListener('change', apply)
    })()
</script>
```

If your application manages its own preference, use it to set the `dark` class instead.
