---
title: Installation
---

## Introduction

This guide installs Filament into an existing [Laravel Go](https://laravel.com/go) application, then creates a panel.

> [!WARNING]
> Filament for Laravel Go is unreleased and experimental, with no compatibility guarantees. Its module isn't published yet, so you install it from a checkout of the Filament repository.

## Checking the requirements

Filament for Laravel Go needs:

- Laravel Go 0.2
- Go 1.27+
- An Inertia 3 frontend with React 19 and TypeScript, using `@inertiajs/react` 3.8+
- Node.js 22+

Keep your application's Inertia middleware in the `web` middleware group. The examples use `app` as the module path. If yours differs, replace `app` in local imports with the `module` path from your `go.mod`.

## Installing Filament

Clone the [Filament repository](https://github.com/filamentphp/filament) beside your application:

```bash
git clone --branch 5.x https://github.com/filamentphp/filament.git ../filament
```

Load the Go module from the checkout with a `replace` directive, then require it:

```bash
go mod edit -replace github.com/filamentphp/filament-laravel-go=../filament/laravel-go/filament
go get github.com/filamentphp/filament-laravel-go@v0.0.0
```

## Installing the frontend

Install Filament's Vite plugin from the same checkout, with the Tailwind CSS, UI SDK and Markdown packages Filament needs:

```bash
npm install --save-dev file:../filament/ui/vite-plugin
npm install --save-dev @tailwindcss/node@^4.1.0 tailwindcss@^4.1.0
npm install --save-exact @ui-sdk/core@0.1.0-beta.24 @ui-sdk/react@0.1.0-beta.24
npm install dompurify@^3.5.1 marked@^18.4.2
```

Add the plugin's `filament-ui` command to the `postinstall` script in `package.json`. It copies Filament's React components into `node_modules/@filament-hq/ui` after each installation:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui"
    }
}
```

Run `npm install` after adding the script. If your dependencies don't match Filament's requirements, the plugin prints the command that fixes them.

### Configuring Vite

Add `filament()` to the plugins in your `vite.config.ts`, with the checkout's `ui` directory as its `path`, relative to the Vite root:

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

The plugin compiles Filament's CSS and adds the default theme to the build. If your own CSS uses Tailwind, keep your Tailwind plugin too.

### Resolving Filament's pages

Wrap your Inertia page resolver in `createPageResolver()` in `resources/js/app.tsx`. It resolves Filament's pages alongside your own:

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

### Loading the panel's theme

Replace the `viteReactRefresh` and `vite` calls in your root view's `<head>` with `filamentVite`, passing the root view's `.` and your JavaScript entry point:

```html
{{filamentVite . "resources/js/app.tsx"}}
```

It loads the current panel's theme, your entry point and Filament's page module. Keep application CSS out of your JavaScript imports, so it doesn't load on panel pages. Pass your application's stylesheets after the entry point, such as `{{filamentVite . "resources/js/app.tsx" "resources/css/app.css"}}`, and they load only outside a panel. The [themes documentation](../panels/themes) covers custom themes.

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

Create `filament/panel.go` in your application, and define a panel in it:

```go
package filament

import "github.com/filamentphp/filament-laravel-go"

func Panel() *filament.Panel {
	return filament.NewPanel("admin")
}
```

Register the panel as a package of your application in `bootstrap/app.go`. The example imports your application's `filament` package as `apppanel`, since the module's package is also `filament`:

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

Run `npm run dev`, which starts your Laravel Go server and Vite together, or build the assets with `npm run build`, then visit `/admin` to see the panel's dashboard.

> [!WARNING]
> Anyone can open a panel until you [protect it with middleware](../panels/overview#protecting-a-panel).

Next, build a settings page with the [quickstart](quickstart).
