---
title: Overview
---

## Introduction

Filament UI provides the React components and styles for Filament for Laravel PHP, Laravel Rust and Laravel Go. You can use it to build [custom components](custom-components), [fields](custom-fields), [entries](custom-entries) and [table columns](custom-columns), [ship them in a package](custom-components#shipping-components-in-a-package), and [style panels](themes).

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

## Installing the frontend

From your application's root, install the Vite plugin from the Filament checkout beside your application, along with its dependencies:

```bash
npm install --save-dev file:../filament/ui/vite-plugin
npm install --save-dev @tailwindcss/node@^4.1.0 tailwindcss@^4.1.0
npm install --save-exact @ui-sdk/core@0.1.0-beta.24 @ui-sdk/react@0.1.0-beta.24
npm install --save-exact @tiptap/core@3.35.1 @tiptap/extension-details@3.35.1 @tiptap/extension-highlight@3.35.1 @tiptap/extension-subscript@3.35.1 @tiptap/extension-superscript@3.35.1 @tiptap/extension-table@3.35.1 @tiptap/extension-text-align@3.35.1 @tiptap/pm@3.35.1 @tiptap/react@3.35.1 @tiptap/starter-kit@3.35.1
npm install dompurify@^3.5.1 marked@^18.4.2
npm install chart.js@^4.6.4 chartjs-adapter-luxon@^1.3.1 luxon@^3.7.2
```

### Copying the package on install

Add the plugin's `filament-ui` command to the `postinstall` script in `package.json`. It copies Filament's React components into `node_modules/@filament-hq/ui` after each installation:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui"
    }
}
```

Run `npm install` after adding the script. If your dependencies don't match Filament's requirements, the plugin prints the command that fixes them.

## Configuring the Vite plugin

Add `filament()` to your `vite.config.ts`, with the same `path` you passed to `filament-ui`, relative to the Vite root. Keep every application stylesheet your root view requests in `input` so Vite includes it in the production manifest:

```ts
import filament from '@filament-hq/ui-vite-plugin'
import inertia from '@inertiajs/vite'
import react from '@vitejs/plugin-react'
import laravel from 'laravel-vite-plugin'
import { defineConfig } from 'vite'

export default defineConfig({
    plugins: [
        filament({ path: '../filament/ui' }),
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
        }),
        inertia(),
        react(),
    ],
})
```

The plugin compiles Filament's CSS and adds the default theme to the build. If your own CSS uses Tailwind, keep your Tailwind plugin too.

Keep application stylesheets out of your JavaScript imports so they don't load on panel pages. In `resources/js/app.tsx`, [wrap your Inertia page resolver](pages-and-schemas#resolving-filaments-pages) with `createPageResolver()`.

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
