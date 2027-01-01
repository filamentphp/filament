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

## Dark mode

By default, people can choose a light, dark or system appearance for each panel from the theme switcher in the [user menu](user-menu). Their browser remembers the choice for that panel, and `filamentVite` applies it before the first paint. Pages outside a panel keep their own appearance.

Filament's components follow the `dark` class on `<html>`, so your own styles and components can use it too.

### Disabling dark mode

To always show a panel in light mode, pass `false` to `DarkMode()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	DarkMode(false)
```

<DynamicSetting language="go" methods="DarkMode() DarkModeForced()" expressions="none" />

### Hiding the theme switcher

To keep dark mode but stop people choosing, pass `false` to `ThemeSwitcher()`. The panel then always uses the [default theme mode](#changing-the-default-theme-mode), ignoring any choice made earlier:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	ThemeSwitcher(false)
```

<DynamicSetting language="go" methods="ThemeSwitcher()" expressions="none" />

### Forcing dark mode

To always show a panel in dark mode, use `DarkModeForced()`. This also hides the theme switcher:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	DarkModeForced(true)
```

### Changing the default theme mode

The panel follows the operating system's appearance until someone chooses one. To start in light or dark mode instead, pass `filament.ThemeModeLight` or `filament.ThemeModeDark` to `DefaultThemeMode()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	DefaultThemeMode(filament.ThemeModeLight)
```

<DynamicSetting language="go" methods="DefaultThemeMode()" expressions="none" />

If your application stores each user's preference, hide the theme switcher and return the preference from a callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/models"
)

filament.NewPanel("admin").
	ThemeSwitcher(false).
	DefaultThemeMode(func(ctx *filament.Context) (filament.ThemeMode, error) {
		if user := auth.User[models.User](ctx); user != nil && user.PrefersDark {
			return filament.ThemeModeDark, nil
		}

		return filament.ThemeModeLight, nil
	})
```
