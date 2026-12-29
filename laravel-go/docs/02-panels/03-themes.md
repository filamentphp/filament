---
title: Themes
---

## Introduction

A panel loads Filament's default theme instead of your application's CSS, or [your own theme](#using-a-custom-theme).

## Loading the theme

Use `filamentVite` once in your root view's `<head>`, before `{{.Head}}`, passing your application's JavaScript entry point and any stylesheets for non-panel pages:

```html
{{filamentVite "resources/js/app.tsx" "resources/css/app.css"}}
```

In a panel, the function loads the panel's theme, your entry point and Filament's page module. Outside a panel, it loads only your entry point and any stylesheets you pass after it, so keep your application's CSS out of your JavaScript imports.

`filamentVite` replaces your root view's `viteReactRefresh` and `vite` calls. It supports React Refresh in development and Laravel Go's production manifest, CSP nonces and integrity hashes.

If you set `ASSET_URL`, use the same URL at build time and at runtime. Publish `public/build` to `/build` on the CDN and keep the manifest on your application server. The CDN must allow cross-origin requests from your application.

Keep `{{.Body}}` in the body and your application's `createPageResolver()` setup. The [shared page resolver](../../../ui/docs/02-pages-and-schemas.md) loads a fresh document when a visit enters or leaves a panel, so their styles don't accumulate.

## Using a custom theme

To use your own theme, pass its CSS file to `ViteTheme()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	ViteTheme("resources/css/filament/admin/theme.css")
```

[Add the theme to your Vite inputs](../../../ui/docs/08-themes.md#building-a-custom-theme), then start the file with:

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
