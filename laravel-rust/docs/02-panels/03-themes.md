---
title: Themes
---

## Introduction

A panel loads Filament's default theme instead of your application's CSS, or [your own theme](#using-a-custom-theme).

## Loading the theme

Call `filament_vite()` once in your root view's `<head>`, passing your application's JavaScript entry point and any stylesheets for non-panel pages:

```html
{{ filament_vite("resources/js/app.tsx", app_styles=["resources/css/app.css"]) }}
{{ inertia_head }}
```

In a panel, the function loads the panel's theme, your entry point and Filament's page module. Outside a panel, it loads only your entry point and `app_styles`, so keep your application's CSS out of your JavaScript imports.

`filament_vite()` replaces your root view's `vite_react_refresh()` and `vite()` calls. It supports React Refresh in development and Laravel Rust's production manifest, CSP nonces and integrity hashes.

If you set `ASSET_URL`, use the same URL at build time and at runtime. Publish `public/build` to `/build` on the CDN and keep the manifest on your application server. The CDN must allow cross-origin requests from your application.

Keep `{{ inertia }}` in the body and your application's `createPageResolver()` setup. The [shared page resolver](../../../ui/docs/02-pages-and-schemas.md) loads a fresh document when a visit enters or leaves a panel, so their styles don't accumulate.

## Using a custom theme

To use your own theme, pass its CSS file to `vite_theme()`:

```rust
use filament::Panel;

Panel::new("admin")
    .vite_theme("resources/css/filament/admin/theme.css")
```

[Add the theme to your Vite inputs](../../../ui/docs/08-themes.md#building-a-custom-theme), then start the file with:

```css
@import '@filament-hq/ui/theme.css';
```

Load panel CSS through the theme, never through React imports. See the [shared theme guide](../../../ui/docs/08-themes.md) for tokens, light and dark styling, and component-only styles.

## Replacing the default icons

To replace Filament's default icons, pass `iconAliases` to the Filament Vite plugin, as the [Icons UI documentation](../../../ui/docs/10-icons.md#replacing-the-default-icons) describes.

## Dark mode

By default, people can choose a light, dark or system appearance for each panel from the theme switcher in the [user menu](user-menu). Their browser remembers the choice for that panel, and `filament_vite()` applies it before the first paint. Pages outside a panel keep their own appearance.

Filament's components follow the `dark` class on `<html>`, so your own styles and components can use it too.

### Disabling dark mode

To always show a panel in light mode, pass `false` to `dark_mode()`:

```rust
use filament::Panel;

Panel::new("admin")
    .dark_mode(false)
```

<DynamicSetting language="rust" methods="dark_mode() dark_mode_forced()" expressions="none" />

### Hiding the theme switcher

To keep dark mode but stop people choosing, pass `false` to `theme_switcher()`. The panel then always uses the [default theme mode](#changing-the-default-theme-mode), ignoring any choice made earlier:

```rust
use filament::Panel;

Panel::new("admin")
    .theme_switcher(false)
```

<DynamicSetting language="rust" methods="theme_switcher()" expressions="none" />

### Forcing dark mode

To always show a panel in dark mode, use `dark_mode_forced()`. This also hides the theme switcher:

```rust
use filament::Panel;

Panel::new("admin")
    .dark_mode_forced(true)
```

### Changing the default theme mode

The panel follows the operating system's appearance until someone chooses one. To start in light or dark mode instead, pass `ThemeMode::Light` or `ThemeMode::Dark` to `default_theme_mode()`:

```rust
use filament::{Panel, ThemeMode};

Panel::new("admin")
    .default_theme_mode(ThemeMode::Light)
```

<DynamicSetting language="rust" methods="default_theme_mode()" expressions="none" />

If your application stores each user's preference, hide the theme switcher and return the preference from a callback:

```rust
use crate::models::User;
use filament::{Context, Panel, ThemeMode};

Panel::new("admin")
    .theme_switcher(false)
    .default_theme_mode(|context: Context| async move {
        let user = context.request().user::<User>().await?;
        Ok(if user.is_some_and(|user| user.prefers_dark) {
            ThemeMode::Dark
        } else {
            ThemeMode::Light
        })
    })
```
