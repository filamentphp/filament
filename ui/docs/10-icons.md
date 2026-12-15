---
title: Icons
---

## Introduction

Use the same icon name in your schema and in React. Filament includes [Heroicons](https://heroicons.com). Add `heroicon-` to the icon's name, for example `heroicon-trash`. After [setting up Filament](overview#introduction), you don't need to install an icon package or connect to an icon service.

```tsx
import { Button, Icon } from '@filament-hq/ui/react'

export function DownloadReport() {
    return (
        <Button render={<a href="/reports/download" />}>
            <Icon name="heroicon-arrow-down-tray" />
            Download report
        </Button>
    )
}
```

Icons are decorative and hidden from screen readers. Give every control a meaningful label, including icon-only buttons. If you use the components outside a panel, [import the component styles](overview#importing-components-and-styles).

## Choosing a Heroicon

The icon's `size` selects both its display size and the matching solid artwork. `md` is the default. Schema buttons pass their size to the icon. When using `Button` and `Icon` directly, set the size on each component.

| Size | Default display size | Solid artwork |
| --- | --- | --- |
| `sm` | 16px | Micro (16px) |
| `md` | 20px | Mini (20px) |
| `lg` | 24px | Solid (24px) |

Use `heroicon-o-trash` for the 24px outline. To choose specific solid artwork regardless of display size, use `heroicon-c-trash` (micro), `heroicon-m-trash` (mini) or `heroicon-s-trash` (24px). If there's no micro version, Filament uses the mini version instead.

## Using dynamic names

`hasIcon(name)` checks whether the name is registered without loading any artwork. For an unknown name, Filament warns during development. Icon-only schema buttons display their label while artwork loads or if it's unavailable. For your own controls, pass `fallback` to `Icon` to show text in those cases:

```tsx
import { Button, Icon } from '@filament-hq/ui/react'

export function OpenProject({ icon }: { icon: string }) {
    return (
        <Button aria-label="Open project" render={<a href="/project" />}>
            <Icon name={icon} size="sm" className="project-icon" fallback="Open project" />
        </Button>
    )
}
```

Filament includes the Heroicon artwork its own controls use in the initial bundle. For other icons, the browser loads a small group of icons from your application's assets the first time it renders one of them. All controls that need the same group share the download. For example, showing the same delete icon on 100 rows needs at most one request for artwork.

You can return an icon name from a callback or expression without listing it ahead of time. During server rendering, lazy icons show their fallback or reserve space until the browser loads the artwork after hydration. Deploy all the JavaScript chunks the [Vite plugin](overview#configuring-the-vite-plugin) builds, including when using an asset CDN.

## Adding SVG files

> [!WARNING]
> Use only trusted, reviewed sources for icons, including packages and Iconify collections. Filament inserts their SVG markup directly into the page without sanitizing it. Never point the plugin at user uploads. Pass names, not SVG, URLs or paths, to `Icon`.

Put `invoice.svg` in `resources/svg` under the Vite root and use `app-invoice`. Use lowercase letters and digits separated by single hyphens in filenames. Filament reads `.svg` files directly in the directory, not subdirectories. Include a `viewBox` and use `currentColor` to inherit the surrounding text color.

Keep the artwork self-contained. Filament gives each copy of an icon unique IDs and updates local references such as `url(#gradient)` and `href="#shape"`. Use inline SVG attributes for styles. The plugin rejects embedded `<style>` elements in files and icon sets because their selectors can break when IDs change or affect the rest of the page.

```svg
<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
    <path d="M5 3h14v18l-4-2-3 2-3-2-4 2zM8 8h8M8 12h5" />
</svg>
```

## Registering icon sets

In your Vite configuration, pass `icons` to `filament()`. Each key is a unique prefix starting with a lowercase letter and containing only lowercase letters and digits. Filament reserves the `heroicon` prefix. Values are SVG directory paths relative to the Vite root or Iconify JSON collections. For example, install `@iconify-json/lucide` as a development dependency and register it alongside your own brand icons:

```js
import filament from '@filament-hq/ui-vite-plugin'
import { icons as lucide } from '@iconify-json/lucide'

filament({
    path: '../filament/ui',
    icons: {
        lucide,
        brand: './resources/brand',
    },
})
```

Use `lucide-calendar` or `brand-logo` for `resources/brand/logo.svg`. Providing an `app` entry replaces the default `resources/svg` directory. Check the licenses of any icon sets you distribute.

### Shipping icons in a package

In a [Filament package](custom-components#shipping-components-in-a-package), include the icon directory in `files` and map its prefix to that directory in `filamentIcons` in `ui/package.json`:

```json
{
    "name": "@acme/filament-rating",
    "files": ["icons"],
    "filamentIcons": { "rating": "./icons" }
}
```

When the app lists your package in the plugin's `packages` option, `icons/star.svg` becomes `rating-star`.

## Replacing the default icons

Register icon replacements by alias on the backend, in [Laravel PHP](../../laravel-php/docs/02-panels/03-themes.md#replacing-the-default-icons), [Laravel Rust](../../laravel-rust/docs/02-panels/03-themes.md#replacing-the-default-icons) or [Laravel Go](../../laravel-go/docs/02-panels/03-themes.md#replacing-the-default-icons). Each panel page provides them to its components.

To let apps replace an icon in your own component, pass `Icon` an `alias` along with its default `name`:

```tsx
import { Icon } from '@filament-hq/ui/react'

export function ArchiveIcon() {
    return <Icon alias="app.archive-button" name="heroicon-archive-box" />
}
```
