---
title: Overview
---

## Introduction

Filament UI provides the React components and styles for Filament for Laravel PHP, Laravel Rust and Laravel Go. You can use it to build [custom components](custom-components), [custom fields](custom-fields) and [custom entries](custom-entries), [ship them in a package](custom-components#shipping-components-in-a-package), and [style panels](themes).

To set up an app, follow the [Laravel PHP](../../laravel-php/docs/01-introduction/02-installation.md), [Laravel Rust](../../laravel-rust/docs/01-introduction/02-installation.md) or [Laravel Go](../../laravel-go/docs/01-introduction/02-installation.md) installation guide.

> [!WARNING]
> These implementations are unreleased and experimental, with no compatibility or production-readiness guarantees.

## Importing components and styles

The `@filament-hq/ui` package has these entry points:

| Import | Contents |
| --- | --- |
| `@filament-hq/ui/pages` | `createPageResolver()`, which resolves Filament's Inertia pages |
| `@filament-hq/ui/react` | Components, hooks such as `useField()` and `useComponentMethod()`, `registerComponents()`, and the props' types |
| `@filament-hq/ui/theme.css` | The default panel theme: base styles and every component's CSS |
| `@filament-hq/ui/components.css` | Every component's CSS, without base styles, for your app's own pages |

The React entry points import no CSS. Panel pages load their [theme](themes) instead.

## Configuring the Vite plugin

The `@filament-hq/ui-vite-plugin` package copies Filament's React components and styles into `node_modules/@filament-hq/ui`. Add it to your Vite configuration, with `path` set to the `ui` directory of your Filament checkout, relative to the Vite root:

```ts
import filament from '@filament-hq/ui-vite-plugin'
import { defineConfig } from 'vite'

export default defineConfig({
    plugins: [filament({ path: '../filament/ui' })],
})
```

The plugin compiles Filament's CSS with its own Tailwind compiler. If your own CSS uses Tailwind, configure `@tailwindcss/vite` separately. See [controlling the cascade](themes#controlling-the-cascade) when combining the stylesheets.

`@filament-hq/ui` lists React, Inertia, UI SDK and Tailwind CSS as peer dependencies. Your app installs them, and the plugin fails with the `npm install` command to run when the installed versions don't match.

### Copying the package on install

Run the `filament-ui` command after `npm install` so the copy exists before you check types or start Vite. Pass it the same `path` as the plugin:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui"
    }
}
```

Set `path` in every app. The Rust crate and Go module don't include the `ui` directory yet, and the plugin doesn't look in Composer packages.

### Copying Filament packages

A Filament package, such as a Composer package, Rust crate or Go module with a custom field, ships its React components in a `ui` directory of its own. Copy it with the `packages` option. List a Rust crate by name or a Go module by path, or pass `{ path }` to a `ui` directory relative to the Vite root. Composer packages use `{ path }`:

```ts
import filament from '@filament-hq/ui-vite-plugin'

filament({
    path: '../filament/ui',
    packages: [{ path: '../packages/rating/ui' }],
})
```

The plugin copies each package into `node_modules` under the `name` in its `package.json`, checks its peer dependencies and [registers its components](custom-components#shipping-components-in-a-package).

Pass the same packages, in the same order, to the `filament-ui` command, with `--package` for a crate or module and `--package-path` for a directory:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui --package-path ../packages/rating/ui"
    }
}
```
