---
title: Themes
---

## Introduction

A panel loads Filament's default theme instead of your application's CSS. Use `filamentVite` once in your root view's `<head>`, before `{{.Head}}`, passing the root view's `.` and your application's JavaScript entry point:

```html
{{filamentVite . "resources/js/app.tsx"}}
```

The function loads the current panel's theme, your entry point and Filament's page module. Pass stylesheets for non-panel pages after the entry point, such as `{{filamentVite . "resources/js/app.tsx" "resources/css/app.css"}}`. Outside a panel, it loads only those stylesheets and your entry point. Keep application CSS out of your JavaScript imports so it does not also load on panel pages.

Replace your root view's `viteReactRefresh` and `vite` calls with `filamentVite` to avoid loading entries twice. It supports React Refresh in development and Laravel Go's production manifest.

Keep `{{.Body}}` in the body and your application's `createPageResolver()` setup. The [shared page resolver](../../../ui/docs/02-pages-and-schemas.md) loads a fresh document when crossing between the application and a panel, or between panels, so their styles do not accumulate. Visits within a panel remain Inertia visits.

## Using a custom theme

Use `ViteTheme()` to select a CSS file that Vite builds:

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

The Filament Vite plugin includes the default theme automatically. Keep CSS in the root view, never in React imports. See the [shared theme guide](../../../ui/docs/08-themes.md) for tokens, light and dark styling, and component-only styles.

## Replacing the default icons

To replace the icons that Filament draws by default, pass `iconAliases` to the Filament Vite plugin, as the [Icons UI documentation](../../../ui/docs/10-icons.md#replacing-the-default-icons) describes.

## Supporting dark mode

Filament's components follow the `dark` class on `<html>`. To follow the user's operating system, add this script to your root view's `<head>`, before the first paint:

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
