---
title: Themes
---

## Introduction

A panel loads Filament's default theme instead of your application's CSS. Your Blade root chooses the stylesheet from the `filament` view data, which is present only on panel responses:

```blade
@viteReactRefresh
@if (isset($filament))
    @vite([$filament['theme'], 'resources/js/app.tsx', $filament['page']])
@else
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
@endif
@inertiaHead
```

Keep `@inertia` in the body and your application's `createPageResolver()` setup. The [shared page resolver](../../../ui/docs/02-pages-and-schemas.md) loads a fresh document when crossing between the application and a panel, or between panels, so their styles do not accumulate. Visits within a panel remain Inertia visits.

## Using a custom theme

Use `viteTheme()` to select a CSS file that Vite builds:

```php
use Filament\Laravel\Panel;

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
