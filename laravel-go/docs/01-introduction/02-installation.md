---
title: Installation
---

## Introduction

This guide installs Filament into an existing [Laravel Go](https://laravel.com/go) application, then creates a panel.

> [!WARNING]
> Filament for Laravel Go is unreleased and experimental, with no compatibility guarantees. Its module isn't published yet, so you install it from a checkout of the Filament repository.

## Checking the requirements

Filament for Laravel Go needs:

- Laravel Go 0.7
- Go 1.27+
- An Inertia 3 frontend with React 19 and TypeScript, using `@inertiajs/react` 3.8+
- Node.js 22+

Keep your application's Inertia middleware in the `web` middleware group. Filament's components send the asset version too, so after you deploy new assets, a browser still running the old ones reloads the page the next time a component calls the server. If a form has unsaved changes, it asks first when [unsaved changes alerts](../panels/overview#warning-about-unsaved-changes) are on, and otherwise keeps them and asks the user to reload. Filament compares the version with a hash of Vite's build manifest, the default version of `inertia.Middleware`, so leave the middleware's `Version` unset: Filament can't read a custom version, and every component call would fail. The examples use `app` as the module path. If yours differs, replace `app` in local imports with the `module` path from your `go.mod`.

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

## Preserving form input

Laravel trims strings and converts empty strings to `nil` before Filament receives them. It skips trimming fields named `password`, `password_confirmation` or `current_password` at any depth. A field's raw value is the value Filament receives, before [field cleanup](../forms/text-input#stripping-characters).

If your application only serves panels, remove these two defaults in the `Middleware` callback in `bootstrap/app.go`. Keep your other middleware:

```go
import (
    laravel "go.laravel.com"
    "go.laravel.com/middleware"
)

func preserveFormInput(stack *laravel.Middleware) {
    stack.Remove(middleware.TrimStrings{}, middleware.ConvertEmptyStrings{})
}
```

> [!WARNING]
> Removing middleware affects every route. If your application also serves other routes, keep the defaults and add only the exact paths you need to each exception list. `state.members.first.name` matches only the item keyed `first`. Neither `state.*` nor `state.members.*.name` matches generated item keys. You can't preserve all such values with these exceptions.

For example, to keep spaces in a known member's name and preserve empty strings for that name and a password, use these settings instead. Include your existing exceptions in each list, since `Replace()` replaces earlier settings. Laravel still exempts password fields from trimming.

```go
import (
    laravel "go.laravel.com"
    "go.laravel.com/middleware"
)

func preserveSelectedInput(stack *laravel.Middleware) {
    stack.Replace(middleware.TrimStrings{Except: []string{"state.members.first.name"}})
    stack.Replace(middleware.ConvertEmptyStrings{Except: []string{"state.password", "state.members.first.name"}})
}
```

## Installing the frontend

Follow the [shared frontend setup](../../../ui/docs/01-overview.md#installing-the-frontend) to install the Vite plugin, Tailwind CSS, UI SDK, TipTap, `dompurify`, `marked`, `chart.js`, `chartjs-adapter-luxon` and `luxon`, configure Vite and resolve Filament's Inertia pages.

### Loading the panel's theme

Replace the `viteReactRefresh` and `vite` calls in your root view's `<head>` with `filamentVite`, passing your JavaScript entry point and any application stylesheets listed in your Vite inputs:

```html
{{filamentVite "resources/js/app.tsx" "resources/css/app.css"}}
```

Panel pages load the panel's theme. Only pages outside the panel load your application's stylesheets. See [themes](../panels/themes) for custom themes and dark mode.

For [right-to-left panels](../panels/localization#using-a-right-to-left-layout), set the language and direction on the root view's `<html>` element.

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
