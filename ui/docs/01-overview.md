---
title: Overview
---

## Introduction

Filament UI is the frontend that Filament for Rust and Filament for Go share: the React components that render panels, pages, schemas and forms, their CSS, and the props the backends send them. It's the `@filament-hq/ui` package, which ships as TypeScript source inside the `filament-rust` crate and the `filament-go` module, so the frontend matches the backend version your app uses.

These pages are for writing the React half of [custom components and fields](custom-components), shipping them in a [package](custom-components#shipping-components-in-a-package), [styling panels](themes), and understanding [what the backend sends](pages-and-schemas). To set up an app, visit the installation guide for [Rust](../../rust/docs/01-introduction/02-installation.md) or [Go](../../go/docs/01-introduction/02-installation.md).

## What the package contains

The package has two parts:

- `core/` holds framework-free code and CSS: the [props contract](pages-and-schemas) in `contract.ts`, design tokens in `tokens.css`, Tailwind aliases in `utilities.css`, document styles in `base.css`, scoped box sizing in `reset.css`, and each component's CSS. `components.css` composes the CSS layers; `theme.css` adds the document styles for panels.
- `react/` holds the React components built on it, which use [UI SDK](https://www.npmjs.com/package/@ui-sdk/react) underneath.

Apps import it through these entry points:

| Import | Contents |
| --- | --- |
| `@filament-hq/ui/pages` | `createPageResolver()`, which resolves Filament's Inertia pages |
| `@filament-hq/ui/react` | Components, hooks such as `useField()` and `useComponentMethod()`, `registerComponents()`, and the contract's types |
| `@filament-hq/ui/theme.css` | The default panel theme: base styles and every component's CSS |
| `@filament-hq/ui/components.css` | Every component's CSS, without base styles, for your app's own pages |

`react/` imports no CSS. Panel pages load their [theme](themes) instead.

## The Vite plugin

The `@filament-hq/ui-vite-plugin` package copies `@filament-hq/ui` into `node_modules/@filament-hq/ui`. By default, it looks for a `ui` directory inside the crate or module your app depends on. Its `filament-ui` command does this in your app's `postinstall` script, since `npm install` removes the previous copy, and the Vite plugin does it again on each Vite dev or build run:

```ts
import filament from '@filament-hq/ui-vite-plugin'

export default defineConfig({
    plugins: [filament()],
})
```

The plugin also compiles Filament's CSS entry points and adds the default theme to the build's inputs. Its Tailwind compilation is separate from your application's, doesn't load Preflight or generate utility classes, and leaves your application's Tailwind configuration independent. If your own CSS uses Tailwind, configure its Vite plugin in your app as usual. The plugin only replaces a directory in `node_modules` that it copied itself, which it marks with a `.filament-ui` file, so a package whose name clashes with an installed dependency fails instead of replacing it.

> [!WARNING]
> Releases of the crate and module don't include the `ui` directory yet, so pass [`path`](#copying-from-another-directory) until they do.

### Checking dependency versions

`@filament-hq/ui` needs particular versions of React, Inertia, UI SDK and Tailwind CSS, which it lists as peer dependencies. Your app installs them, and the plugin fails with the `npm install` command that fixes them when the installed versions don't match.

### Copying from another directory

You may copy the `ui` directory from another path, relative to the Vite root, using the `path` option, such as a checkout of the Filament repository:

```ts
filament({ path: '../../ui' })
```

Pass the same path to the `filament-ui` command:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../../ui"
    }
}
```

### Copying Filament packages

A Filament package, such as a crate or module with a custom field, ships its React components in a `ui` directory of its own. You may copy each package's `ui` into `node_modules` using the `packages` option. List each package by its Rust crate's name or Go module's path, or pass `{ path }` to a `ui` directory relative to the Vite root:

```ts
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
