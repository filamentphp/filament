---
title: Themes
---

## Introduction

A panel loads Filament's default theme instead of your application's CSS. Use `@filamentVite()` once in your Blade root's `<head>`, passing your application's JavaScript entry point and any stylesheets for non-panel pages:

```blade
@filamentVite('resources/js/app.tsx', appStyles: ['resources/css/app.css'])
@inertiaHead
```

The directive loads the current panel's theme, your entry point and Filament's page module. Outside a panel, it loads only `appStyles` and your entry point. Omit `appStyles` if your application has no separate stylesheets. Keep application CSS out of your JavaScript imports so it does not also load on panel pages.

The directive uses Laravel's Vite integration, including React Refresh in development, production manifest assets, CSP nonces and manifest integrity hashes. Replace your root's `@viteReactRefresh` and `@vite` calls with it rather than loading the same entries twice. Add any CSP nonce required by your own inline scripts separately.

Keep `@inertia` in the body and your application's `createPageResolver()` setup. The [shared page resolver](../../../ui/docs/02-pages-and-schemas.md) loads a fresh document when crossing between the application and a panel, or between panels, so their styles do not accumulate. Visits within a panel remain Inertia visits.

## Using a custom theme

Use `viteTheme()` to select a CSS file that Vite builds:

```php
use Filament\Panel;

Panel::make('admin')
    ->viteTheme('resources/css/filament/admin/theme.css')
    ->register();
```

Add that file to the Laravel Vite plugin's `input` array and start it with:

```css
@import '@filament-hq/ui/theme.css';
```

The Filament Vite plugin includes the default theme automatically. Keep CSS in the Blade root, never in React imports. See the [shared theme guide](../../../ui/docs/04-themes.md) for tokens, light and dark styling, and component-only styles.

The demo follows the operating system's color scheme before the first paint and when it changes. If your application manages its own preference, apply the `dark` class to its document root instead.
