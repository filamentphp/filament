---
title: Overview
---

## Introduction

A panel is a set of pages under one path, such as `/admin`, with a navigation that lists them. Create one with `NewPanel()`, passing its ID:

```go
import "github.com/filamentphp/filament-go"

func Panel() *filament.Panel {
	return filament.NewPanel("admin")
}
```

Register each panel as a package of your app:

```go
import (
	"github.com/filamentphp/filament-go"
	laravel "go.laravel.com"
)

laravel.Options{
	Packages: []laravel.Package{
		filament.NewPanel("admin"),
		filament.NewPanel("app"),
	},
}
```

A new panel is served at `/{id}`, with its ID as its brand name and one empty "Dashboard" page.

## Adding pages

You may set the panel's pages using the `WithPages()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewPanel("admin").
	WithPages(
		filament.NewPage("dashboard").WithTitle("Dashboard"),
		filament.NewPage("settings").WithTitle("Settings"),
	)
```

The pages appear in the navigation in this order, and the panel's own path redirects to the first. To learn how to fill a page with content, visit the [pages documentation](pages).

## Changing the path

A panel is served at its ID by default. You may serve it at another path using the `WithPath()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewPanel("app").
	WithPath("/")
```

The path gets a leading `/` and loses any trailing one, so `"app/"` serves the panel at `/app`.

## Setting the brand name

The name shown at the top of the panel is its ID by default. You may set another using the `WithBrandName()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewPanel("admin").
	WithBrandName("Acme Admin")
```

## Protecting a panel

Panels have no access control of their own. You may run middleware on every route of the panel, after your app's `web` middleware, using the `WithMiddleware()` method. For example, to let only logged-in users in:

```go
import (
	"github.com/filamentphp/filament-go"
	"go.laravel.com/auth"
)

filament.NewPanel("app").
	WithMiddleware(auth.Authenticate{})
```

> [!WARNING]
> The middleware protects the panel's pages and the requests their components make, such as a select's search. It doesn't decide what each user may see or change inside the panel: check that in your callbacks, from the request in `ctx`, as the [forms documentation](../forms/overview#authorizing-users) explains.

## Using a custom theme

Panels load Filament's default theme. You may load your own using the `WithViteTheme()` method. To learn how to write one, visit the [themes documentation](themes).

## Checking the panel's setup

When your app boots, each panel checks the setup of its pages, forms and fields, such as two fields with the same name or a component with methods but no key. If anything is wrong, `Register` returns every problem once, in definition order, each with its location, and the app stops:

```
panel "admin", page "settings", form "settings", field "owner": it has WithDefault, which a multiple select doesn't support
```

Components that only a `WithSchemaUsing()` callback returns can't be checked at startup, since they depend on the form's state. Problems with them, such as two components with the same key, fail the request instead.
