---
title: Overview
---

## Introduction

A panel is a set of pages under one path, such as `/admin`, with a navigation that lists them. Create one with `NewPanel()`, passing its ID:

```go
import "github.com/filamentphp/filament-laravel-go"

func Panel() *filament.Panel {
	return filament.NewPanel("admin")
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
		filament.NewPanel("admin"),
		filament.NewPanel("app"),
	},
}
```

A new panel is served at `/{id}`, with its ID as its brand name and one empty "Dashboard" page.

## Adding pages

You may set the panel's pages using the `Pages()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	Pages(
		filament.NewPage("dashboard").
			Title("Dashboard"),
		filament.NewPage("settings").
			Title("Settings"),
	)
```

The pages appear in the navigation in this order, and the panel's own path redirects to the first. To learn how to fill a page with content, visit the [pages documentation](pages).

## Changing the path

A panel is served at its ID by default. You may serve it at another path using the `Path()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("app").
	Path("/")
```

The path gets a leading `/` and loses any trailing one, so `"app/"` serves the panel at `/app`.

## Calling component methods

Each page has `GET` and `POST` routes at the same URL, such as `/admin/settings`. The `GET` renders the page; the `POST` calls a component method and returns JSON. Their route names are `filament.{id}.pages.{slug}` and `filament.{id}.pages.{slug}.methods` respectively.

Use the server-advertised `page.methodsUrl` for method requests. It includes the page's query string, so record resolvers can read the same query selectors on the subsequent POST. These selectors remain untrusted: resolve and authorize the record on every request. Form values, method arguments and changed fields belong in the JSON body, never in the URL. Do not derive the endpoint from `window.location` or append a suffix.

For a component inside a form, send the owning form's absolute key as `form` alongside the absolute `component` key. For example, `{"form":"files","component":"files.archive.rows","method":"add","state":{"rows":[]}}` targets `archive.rows` in `files`, even if the page also has a form called `files.archive`. Filament only looks inside the named form. A missing form or a component that doesn't belong to it returns `404`. If you omit `form` or send an empty string, Filament first looks for an exact page component, then for the longest matching form key followed by a dot.

The shared frontend sends `Accept: application/json`, `Content-Type: application/json` and the CSRF token without `X-Inertia`. Method requests are not Inertia visits: JSON requests carrying `X-Inertia` fail with `400`, and non-JSON bodies fail with `415`. Both routes use the panel's middleware group and additions, including any configured authentication and CSRF checks. Authentication failures use Laravel Go's JSON response when the request accepts JSON; your middleware may reject a request before Filament checks its body.

Method bodies are limited to 512 KiB, with Laravel Go's native nesting and value-count limits (64 nesting levels and 1,000 values by default). Oversized bodies or value counts fail with `413`; excessive nesting fails with `400`. The 512 KiB limit belongs only to the POST route, not GET page rendering.

## Setting the brand name

The name shown at the top of the panel is its ID by default. You may set another using the `BrandName()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	BrandName("Acme Admin")
```

## Protecting a panel

Panels inherit your app's `web` middleware group, including your application's changes to it. Keep your application's Inertia middleware in this group. Filament does not install a second copy of Laravel Go's middleware stack.

Panels have no access control of their own. You may append middleware to every route of the panel using the `Middleware()` method. For example, to let only logged-in users in:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

filament.NewPanel("app").
	Middleware(auth.Authenticate{})
```

> [!WARNING]
> The middleware protects the panel's pages and the requests their components make, not what each user may see or change inside the panel, which [authorizing users](../security/authorizing-users) explains.

### Replacing the middleware group

If a panel needs a different base stack, pass a fully configured native `web.Stack` to `MiddlewareGroup()`. For example, a panel factory can receive the group your application's bootstrap code builds:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/web"
)

func StaffPanel(group web.Stack) *filament.Panel {
	return filament.NewPanel("staff").
		MiddlewareGroup(group).
		Middleware(auth.Authenticate{})
}
```

Global middleware still runs, followed by your replacement group and panel additions. Each `MiddlewareGroup()` call replaces the group; each `Middleware()` call appends additions. An empty or `nil` stack removes the inherited group. Middleware instances and their services remain shared.

> [!WARNING]
> You own the replacement stack, including cookie handling, sessions, request-forgery protection and your application's Inertia integration. Retain any authentication session-loading middleware your application needs, and configure panel access separately. `auth.Authenticate` checks access; it does not replace middleware that loads the signed-in user. Reuse your application's configured middleware instances and services rather than rebuilding a second stack with different session storage. In particular, a replacement `middleware.StartSession` needs the intended `session.Store`; its zero value only works with `SESSION_DRIVER=cookie` and encrypted cookies. A separate group does not isolate session cookies: configure cookie names, paths and domains for your deployment if isolation is required.

## Using a custom theme

Panels load Filament's default theme. You may load your own using the `ViteTheme()` method. To learn how to write one, visit the [themes documentation](themes).

## Checking the panel's setup

When your app boots, each panel checks its configuration, such as duplicate component keys or a component with methods but no key. If anything is wrong, `Register()` reports the problems with their locations and the app stops:

```
panel "admin", page "settings", form "settings", field "owner": it searches the server, so it needs ResolveOptionsUsing, which resolves and validates chosen values
```

This means mistakes show when you start the app, not when a user opens the page.

Components that only a `Schema()` callback returns can't be checked at startup, since they depend on the form's state. Problems with them, such as two components with the same key, fail the request instead.
