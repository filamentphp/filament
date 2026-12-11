---
title: Overview
---

## Introduction

Filament UI provides the React components and styles for Filament for Laravel PHP, Laravel Rust and Laravel Go. You can use it to build [custom components and fields](custom-components), [ship component packages](custom-components#shipping-components-in-a-package), and [style panels](themes).

To set up an app, follow the [Laravel PHP](../../laravel-php/docs/01-introduction/02-installation.md), [Laravel Rust](../../laravel-rust/docs/01-introduction/02-installation.md) or [Laravel Go](../../laravel-go/docs/01-introduction/02-installation.md) guide.

> [!WARNING]
> These implementations are unreleased and experimental, with no compatibility or production-readiness guarantees.

## Importing components and styles

The `@filament-hq/ui` package provides these entry points:

| Import | Contents |
| --- | --- |
| `@filament-hq/ui/pages` | `createPageResolver()`, which resolves Filament's Inertia pages |
| `@filament-hq/ui/react` | Components, hooks such as `useField()` and `useComponentMethod()`, `registerComponents()`, and the contract's types |
| `@filament-hq/ui/theme.css` | The default panel theme: base styles and every component's CSS |
| `@filament-hq/ui/components.css` | Every component's CSS, without base styles, for your app's own pages |

The React entry points import no CSS. Panel pages load their [theme](themes) instead.

## Configuring the Vite plugin

The `@filament-hq/ui-vite-plugin` package copies `@filament-hq/ui` into `node_modules/@filament-hq/ui`. By default, it looks for a `ui` directory inside the Rust crate or Go module your app depends on. Composer package discovery is not implemented; Laravel PHP apps pass an explicit [`path`](#copying-from-another-directory). Its `filament-ui` command does this in your app's `postinstall` script, since `npm install` removes the previous copy, and the Vite plugin does it again on each Vite dev or build run:

```ts
import filament from '@filament-hq/ui-vite-plugin'
import { defineConfig } from 'vite'

export default defineConfig({
    plugins: [filament()],
})
```

The plugin compiles Filament's CSS and includes the default theme in the build. If your own CSS uses Tailwind, configure its Vite plugin separately. See [controlling the cascade](themes#controlling-the-cascade) when combining the stylesheets.

The plugin only replaces directories it previously copied. A package whose name clashes with an installed dependency causes an error instead of replacing that dependency.

> [!WARNING]
> Releases of the crate and module don't include the `ui` directory yet, so pass [`path`](#copying-from-another-directory) until they do.

### Checking dependency versions

`@filament-hq/ui` needs particular versions of React, Inertia, UI SDK and Tailwind CSS, which it lists as peer dependencies. Your app installs them, and the plugin fails with the `npm install` command that fixes them when the installed versions don't match.

### Copying from another directory

You may copy the `ui` directory from another path, relative to the Vite root, using the `path` option, such as a checkout of the Filament repository:

```ts
import filament from '@filament-hq/ui-vite-plugin'

filament({ path: '../filament/ui' })
```

Pass the same path to the `filament-ui` command:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui"
    }
}
```

### Copying Filament packages

A Filament package, such as a Composer package, Rust crate or Go module with a custom field, ships its React components in a `ui` directory of its own. You may copy each package's `ui` into `node_modules` using the `packages` option. List each package by its Rust crate's name or Go module's path, or pass `{ path }` to a `ui` directory relative to the Vite root. Composer packages use `{ path }`:

```ts
import filament from '@filament-hq/ui-vite-plugin'

filament({
    packages: ['filament-rating', { path: '../packages/rating/ui' }],
})
```

Each package is copied into `node_modules` under the `name` in its `package.json`. The plugin then registers the components the package exports, as [shipping components in a package](custom-components#shipping-components-in-a-package) explains.

Pass the same packages, in the same order, to the `filament-ui` command, with `--package` for a crate or module and `--package-path` for a directory:

```json
{
    "scripts": {
        "postinstall": "filament-ui --package filament-rating --package-path ../packages/rating/ui"
    }
}
```

The plugin checks each package's peer dependencies, as it does Filament's own.
