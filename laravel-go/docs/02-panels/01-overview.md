---
title: Overview
---

## Introduction

A panel is a set of pages under one path, such as `/admin`, with a navigation that lists them. Create one with `NewPanel()`, passing its ID:

```go
import "github.com/filamentphp/filament-laravel-go"

func Panel() *filamentlaravel.Panel {
	return filamentlaravel.NewPanel("admin")
}
```

Register each panel as a package of your app:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	laravel "go.laravel.com"
)

laravel.Options{
	Packages: []laravel.Package{
		filamentlaravel.NewPanel("admin"),
		filamentlaravel.NewPanel("app"),
	},
}
```

A new panel is served at `/{id}`, with its ID as its brand name and one empty "Dashboard" page.

## Adding pages

You may set the panel's pages using the `Pages()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewPanel("admin").
	Pages(
		filamentlaravel.NewPage("dashboard").Title("Dashboard"),
		filamentlaravel.NewPage("settings").Title("Settings"),
	)
```

The pages appear in the navigation in this order, and the panel's own path redirects to the first. To learn how to fill a page with content, visit the [pages documentation](pages).

## Changing the path

A panel is served at its ID by default. You may serve it at another path using the `Path()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewPanel("app").
	Path("/")
```

The path gets a leading `/` and loses any trailing one, so `"app/"` serves the panel at `/app`.

## Setting the brand name

The name shown at the top of the panel is its ID by default. You may set another using the `BrandName()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewPanel("admin").
	BrandName("Acme Admin")
```

## Protecting a panel

Panels have no access control of their own. You may run middleware on every route of the panel, after your app's `web` middleware, using the `Middleware()` method. For example, to let only logged-in users in:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

filamentlaravel.NewPanel("app").
	Middleware(auth.Authenticate{})
```

> [!WARNING]
> The middleware protects the panel's pages and the requests their components make, not what each user may see or change inside the panel, which [authorizing users](../security/authorizing-users) explains.

## Using a custom theme

Panels load Filament's default theme. You may load your own using the `ViteTheme()` method. To learn how to write one, visit the [themes documentation](themes).

## Checking the panel's setup

When your app boots, each panel checks the setup of its pages, forms and fields, such as two fields with the same name or a component with methods but no key. If anything is wrong, `Register` returns every problem once, in definition order, each with its location, and the app stops:

```
panel "admin", page "settings", form "settings", field "owner": it has Default, which a multiple select doesn't support
```

This means mistakes show when you start the app, not when a user opens the page.

Components that only a `SchemaUsing()` callback returns can't be checked at startup, since they depend on the form's state. Problems with them, such as two components with the same key, fail the request instead.
