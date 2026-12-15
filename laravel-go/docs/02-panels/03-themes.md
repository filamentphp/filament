---
title: Themes
---

## Introduction

A panel's pages load a theme instead of your app's CSS. By default, that's Filament's own. You may load your own theme using the `ViteTheme()` method, passing the path of a CSS file that Vite builds:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	ViteTheme("resources/css/filament/admin/theme.css")
```

Keep each panel's theme in `resources/css/filament/<panel>/theme.css`, and add it to the `input` of Laravel's Vite plugin in `vite.config.ts`:

```ts
import laravel from 'laravel-vite-plugin'

laravel({
    input: ['resources/css/filament/admin/theme.css', 'resources/js/app.tsx'],
})
```

To learn how to write the theme, including its CSS variables and classes and the styles of your custom components, visit the [UI documentation on themes](../../../ui/docs/04-themes.md).

Import `@filament-hq/ui/theme.css` in your theme, not in `resources/js/app.tsx`. It includes UI SDK's behavior styles and Filament's CSS layers. Write overrides outside a layer so they take priority. The root view loads only the current panel's theme; changing panels reloads the document to remove the previous styles.

## Replacing the default icons

Use `RegisterIcons()` before your app starts serving requests to replace an icon that Filament draws by default. Each key is an icon alias, and each value is the name of another icon, such as a Heroicon or an [icon you added](../../../ui/docs/07-icons.md#registering-icon-sets):

```go
import "github.com/filamentphp/filament-laravel-go"

func init() {
	filament.RegisterIcons(map[string]string{
		filament.SupportIconAliasModalCloseButton:      filament.HeroiconOutlinedXCircle,
		filament.SupportIconAliasSectionCollapseButton: "lucide-chevron-up",
	})
}
```

The alias constants start with `SupportIconAlias`, `PanelsIconAlias`, `ActionsIconAlias` and `FormsIconAlias`. Replacements apply to every panel.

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
