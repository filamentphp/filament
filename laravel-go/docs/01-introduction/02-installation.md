---
title: Installation
---

## Introduction

Filament for Laravel Go has two halves: the `github.com/filamentphp/filament-laravel-go` module, which your app's Go code uses to describe its panels, and Filament's React components, which your app's Vite build bundles. This guide installs both into an existing [Laravel Go](https://laravel.com/go) app, then creates a panel.

## Requirements

Filament for Laravel Go needs:

- A [Laravel Go](https://laravel.com/go) application with an Inertia + React + TypeScript frontend
- Go 1.27 or later
- Node.js 22 or later

## Installing the module

Add the `github.com/filamentphp/filament-laravel-go` module to your app. Its package is `filamentlaravel`:

```bash
go get github.com/filamentphp/filament-laravel-go
```

## Installing the frontend

Filament's React components are the `@filament-hq/ui` package, in the `ui` directory of the [Filament repository](https://github.com/filamentphp/filament). The `@filament-hq/ui-vite-plugin` package copies them into your app's `node_modules`. Neither is published yet, so check out the Filament repository beside your app, and install the plugin from it, along with the versions of UI SDK that Filament needs:

```bash
npm install --save-dev file:../filament/ui/vite-plugin
npm install --save-dev @tailwindcss/node@^4.1.0 tailwindcss@^4.1.0
npm install @ui-sdk/core@0.1.0-beta.24 @ui-sdk/react@0.1.0-beta.24
```

Filament also needs React 19 and Inertia 3, which a Laravel React app already has.

Then copy the components on every `npm install`, by adding the plugin's `filament-ui` command to the `postinstall` script in `package.json`:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui"
    }
}
```

If the versions your app installed don't match the ones Filament needs, the plugin fails with the `npm install` command that fixes them.

### Configuring Vite

Add the plugin to `vite.config.ts`, with the same `path`, relative to the Vite root. It copies the components again on each Vite run, and adds Filament's default theme to the build:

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
            input: ['resources/js/app.tsx'],
        }),
        inertia(),
        react(),
    ],
})
```

### Resolving Filament's pages

Filament's pages are Inertia pages that the package provides. Pass `createPageResolver()` your own page resolver, and it resolves Filament's pages itself:

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react'

const pages = import.meta.glob<{ default: ResolvedComponent }>('./pages/**/*.tsx')

void createInertiaApp({
    resolve: createPageResolver(async (name) => (await pages[`./pages/${name}.tsx`]()).default),
})
```

A panel's pages load the panel's theme instead of your app's CSS, so a visit between one of your app's pages and a panel page, or between two panels, reloads the page in full.

### Loading the panel's theme in the root view

On a panel page, the root view receives a `filament` value with the panel's `theme` and Filament's `page` file. Load them with Vite in place of your app's CSS and page file:

```html
{{vite .Data.filament.theme "resources/js/app.tsx" .Data.filament.page}}
```

When your app has pages of its own, load `.Data.filament.theme` and `.Data.filament.page` only when `.Data.filament` is set, and your own CSS and page otherwise.

### Supporting dark mode

Filament's components follow the `dark` class on `<html>`, as Classic's do. To follow the user's operating system, set it in an inline script in the root view's `<head>`, before the first paint:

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

## Creating a panel

Keep your Filament code in `filament/`, with one definition per file. With one panel, define it in `filament/panel.go`, with its pages in package `filament/pages`:

```go
package filament

import "github.com/filamentphp/filament-laravel-go"

func Panel() *filamentlaravel.Panel {
	return filamentlaravel.NewPanel("admin")
}
```

With several panels, give each its own package, such as `filament/admin` with `Panel()` in `panel.go`, and its pages in `filament/admin/pages`. Code that the panels share, such as custom components, gets its own package under `filament/`.

Register each panel as a package of your app in `bootstrap/app.go`:

```go
import (
	laravel "go.laravel.com"

	apppanel "app/filament"
)

laravel.Options{
	Packages: []laravel.Package{
		apppanel.Panel(),
	},
}
```

The example imports your app's `filament` package as `apppanel`; the dependency's package is `filamentlaravel`.

Visit `/admin` to see the panel's dashboard. To add your own pages, visit the [pages documentation](../panels/pages).

> [!WARNING]
> Panels have no access control of their own, so anyone can open them until you [add middleware](../panels/overview#protecting-a-panel) that checks the user.
