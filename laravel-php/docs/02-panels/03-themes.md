---
title: Themes
---

## Introduction

A panel loads Filament's default theme instead of your application's CSS, or [your own theme](#using-a-custom-theme).

## Loading the theme

Use `@filamentVite()` once in your Blade root's `<head>`, passing your application's JavaScript entry point and any stylesheets for non-panel pages:

```blade
@filamentVite('resources/js/app.tsx', appStyles: ['resources/css/app.css'])
@inertiaHead
```

In a panel, the directive loads the panel's theme, your entry point and Filament's page module. Outside a panel, it loads only your entry point and `appStyles`, so keep your application's CSS out of your JavaScript imports.

`@filamentVite()` replaces your root's `@viteReactRefresh` and `@vite` calls. It supports React Refresh in development and Laravel's production manifest, CSP nonces and integrity hashes.

Keep `@inertia` in the body and your application's `createPageResolver()` setup. The [shared page resolver](../../../ui/docs/02-pages-and-schemas.md) loads a fresh document when a visit enters or leaves a panel, so their styles don't accumulate.

## Using a custom theme

To use your own theme, pass its CSS file to `viteTheme()`:

```php
use Filament\Panel;

Panel::make('admin')
    ->viteTheme('resources/css/filament/admin/theme.css')
    ->register();
```

[Add the theme to your Vite inputs](../../../ui/docs/08-themes.md#building-a-custom-theme), then start the file with:

```css
@import '@filament-hq/ui/theme.css';
```

Load panel CSS through the theme, never through React imports. See the [shared theme guide](../../../ui/docs/08-themes.md) for tokens, light and dark styling, and component-only styles.

## Replacing the default icons

To replace Filament's default icons, pass `iconAliases` to the Filament Vite plugin, as the [Icons UI documentation](../../../ui/docs/10-icons.md#replacing-the-default-icons) describes.

## Dark mode

By default, people can choose a light, dark or system appearance for each panel from the theme switcher in the [user menu](user-menu). Their browser remembers the choice for that panel, and `@filamentVite()` applies it before the first paint. Pages outside a panel keep their own appearance.

Filament's components follow the `dark` class on `<html>`, so your own styles and components can use it too.

### Disabling dark mode

To always show a panel in light mode, pass `false` to `darkMode()`:

```php
use Filament\Panel;

Panel::make('admin')
    ->darkMode(false)
    ->register();
```

<DynamicSetting language="php" methods="darkMode()" expressions="none" />

### Hiding the theme switcher

To keep dark mode but stop people choosing, pass `false` to `themeSwitcher()`. The panel then always uses the [default theme mode](#changing-the-default-theme-mode), ignoring any choice made earlier:

```php
use Filament\Panel;

Panel::make('admin')
    ->themeSwitcher(false)
    ->register();
```

<DynamicSetting language="php" methods="themeSwitcher()" expressions="none" />

### Forcing dark mode

To always show a panel in dark mode, pass `isForced: true` to `darkMode()`. This also hides the theme switcher:

```php
use Filament\Panel;

Panel::make('admin')
    ->darkMode(isForced: true)
    ->register();
```

### Changing the default theme mode

The panel follows the operating system's appearance until someone chooses one. To start in light or dark mode instead, pass `ThemeMode::Light` or `ThemeMode::Dark` to `defaultThemeMode()`:

```php
use Filament\Panel;
use Filament\ThemeMode;

Panel::make('admin')
    ->defaultThemeMode(ThemeMode::Light)
    ->register();
```

<DynamicSetting language="php" methods="defaultThemeMode()" expressions="none" />

If your application stores each user's preference, hide the theme switcher and return the preference from a callback:

```php
use App\Models\User;
use Filament\Panel;
use Filament\ThemeMode;
use Illuminate\Container\Attributes\CurrentUser;

Panel::make('admin')
    ->themeSwitcher(false)
    ->defaultThemeMode(static fn (#[CurrentUser] ?User $user): ThemeMode => $user?->prefers_dark ? ThemeMode::Dark : ThemeMode::Light)
    ->register();
```
