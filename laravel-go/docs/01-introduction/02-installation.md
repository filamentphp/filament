---
title: Installation
---

## Introduction

This guide installs Filament's Go module and React components into an existing [Laravel Go](https://laravel.com/go) app, then creates a panel.

> [!WARNING]
> Filament for Laravel Go is unreleased and experimental, with no compatibility or production-readiness guarantees. Use the same checkout for the Go module and the frontend.

## Checking the requirements

Filament for Laravel Go needs:

- A [Laravel Go](https://laravel.com/go) 0.2 application with an Inertia + React + TypeScript frontend
- Go 1.27 or later
- Node.js 22 or later

Keep your application's Inertia middleware in the `web` middleware group. The examples use `app` as the module path. If yours differs, replace `app` in local imports with the `module` path from your `go.mod`.

## Installing the module

From your application's root, clone the [Filament repository](https://github.com/filamentphp/filament) beside your app. Use a `replace` directive to load the Go module from that checkout:

```bash
git clone --branch 5.x https://github.com/filamentphp/filament.git ../filament
go mod edit -replace github.com/filamentphp/filament-laravel-go=../filament/laravel-go/filament
go get github.com/filamentphp/filament-laravel-go@v0.0.0
```

Import the root package, `filament`, for panels, pages and shared types such as `filament.Schema` and `filament.Component`. The same module provides `forms` for forms and fields, `infolists` for read-only entries and `schemas` for layout and content components.

## Installing the frontend

The `@filament-hq/ui-vite-plugin` package copies Filament's React components into `node_modules/@filament-hq/ui`. Install the plugin from the same checkout and pin both UI SDK packages to the versions Filament needs:

```bash
npm install --save-dev file:../filament/ui/vite-plugin
npm install --save-dev @tailwindcss/node@^4.1.0 tailwindcss@^4.1.0
npm install --save-exact @ui-sdk/core@0.1.0-beta.24 @ui-sdk/react@0.1.0-beta.24
```

Filament also needs React 19, `react-dom` 19 and `@inertiajs/react` 3.8 or later within version 3. Check your app's installed versions before continuing.

Then copy the components on every `npm install`, by adding the plugin's `filament-ui` command to the `postinstall` script in `package.json`:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui"
    }
}
```

Run `npm install` after adding the script. If the installed dependencies do not match Filament's requirements, the plugin reports the command that fixes them.

### Configuring Vite

Add `filament()` to your existing `vite.config.ts`, with the same `path`, relative to the Vite root. This example assumes you already use the Laravel, Inertia and React Vite plugins. Keep your other plugins and inputs, including any Tailwind plugin for your application's CSS:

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

In `resources/js/app.tsx`, wrap your existing Inertia page resolver in `createPageResolver()`. It resolves Filament's pages alongside your own:

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react'

const pages = import.meta.glob<{ default: ResolvedComponent }>(
    './pages/**/*.tsx',
)

void createInertiaApp({
    resolve: createPageResolver(
        async (name) => (await pages[`./pages/${name}.tsx`]()).default,
    ),
})
```

A panel's pages load the panel's theme instead of your app's CSS, so a visit between one of your app's pages and a panel page, or between two panels, reloads the page in full.

### Loading the panel's theme in the root view

Use `filamentVite` once in your root view's `<head>`, passing the root view's `.` and your application's JavaScript entry point:

```html
{{filamentVite . "resources/js/app.tsx"}}
```

The helper loads the current panel's theme, your entry point and Filament's page module. If your application has non-panel pages with their own CSS, pass those stylesheets too. They load only outside a panel:

```html
{{filamentVite . "resources/js/app.tsx" "resources/css/app.css"}}
```

Keep application CSS out of JavaScript imports so it does not also load on panel pages. Add your application stylesheets and custom panel themes to Vite's `input` array; the Filament plugin adds the default theme automatically.

Replace the root view's `viteReactRefresh` and `vite` calls with `filamentVite` to avoid loading entries twice. It uses Laravel Go's Vite integration for development refresh, production assets, CSP nonces and integrity hashes. Keep the Inertia head and body placeholders and your application's bootstrap. Add any CSP nonce required by your own inline scripts separately.

### Supporting dark mode

Filament's components follow the `dark` class on `<html>`. To follow the user's operating system, set it in an inline script in the root view's `<head>`, before the first paint:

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

func Panel() *filament.Panel {
	return filament.NewPanel("admin")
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

The example imports your app's `filament` package as `apppanel`; the dependency's package is `filament`.

In a new Laravel Go application, `npm run dev` starts the server, queue worker and Vite together. If the server is already running, use `npm run dev:vite` to start just Vite, or build the assets with `npm run build`. Visit `/admin` to see the panel's dashboard.

> [!WARNING]
> Panels have no access control of their own, so anyone can open them until you [add middleware](../panels/overview#protecting-a-panel) that checks the user.

Next, build a settings page with the [quickstart](quickstart), or learn how to [add pages](../panels/pages) to the panel.
