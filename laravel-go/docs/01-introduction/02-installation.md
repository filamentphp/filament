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

Follow the [shared frontend setup](../../../ui/docs/01-overview.md#installing-the-frontend) to install the Vite plugin, Tailwind CSS, UI SDK, `dompurify` and `marked`, configure Vite and resolve Filament's Inertia pages.

### Loading the panel's theme

Replace the `viteReactRefresh` and `vite` calls in your root view's `<head>` with `filamentVite`, passing your JavaScript entry point and any application stylesheets listed in your Vite inputs:

```html
{{filamentVite "resources/js/app.tsx" "resources/css/app.css"}}
```

Panel pages load the panel's theme. Only pages outside the panel load your application's stylesheets. See [themes](../panels/themes) for custom themes and dark mode.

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
