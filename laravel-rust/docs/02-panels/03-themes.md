---
title: Themes
---

## Introduction

A panel's pages load a theme instead of your app's CSS. By default, that's Filament's own. You may load your own theme using the `vite_theme()` method, passing the path of a CSS file that Vite builds:

```rust
use filament::Panel;

Panel::new("admin")
    .vite_theme("resources/css/filament/admin/theme.css")
```

Keep each panel's theme in `resources/css/filament/<panel>/theme.css`, and add it to the `input` of Laravel's Vite plugin in `vite.config.ts`:

```ts
import laravel from 'laravel-vite-plugin'

laravel({
    input: ['resources/css/filament/admin/theme.css', 'resources/js/app.tsx'],
})
```

Start your theme with this import to keep Filament's component styles:

```css
@import '@filament-hq/ui/theme.css';
```

To learn how to write the theme, including its CSS variables and classes and the styles of your custom components, visit the [UI documentation on themes](../../../ui/docs/08-themes.md).

Keep theme imports in the CSS file, not in `resources/js/app.tsx`, so styles load only for the current panel. The theme includes UI SDK's behavior styles and Filament's CSS layers. Write overrides outside a layer so they take priority. Changing panels loads a new document to discard the previous styles.

## Replacing the default icons

Use `FilamentIcon::register()` before your app starts serving requests to replace an icon that Filament draws by default. Each pair is an icon alias and the name of another icon, such as a `Heroicon` or an [icon you added](../../../ui/docs/10-icons.md#registering-icon-sets):

```rust
use filament::{FilamentIcon, Heroicon, SupportIconAlias};

FilamentIcon::register([
    (SupportIconAlias::MODAL_CLOSE_BUTTON, String::from(Heroicon::OutlinedXCircle)),
    (SupportIconAlias::SECTION_COLLAPSE_BUTTON, String::from("lucide-chevron-up")),
]);
```

The alias constants are on `SupportIconAlias`, `PanelsIconAlias`, `ActionsIconAlias` and `FormsIconAlias`. Replacements apply to every panel.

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
