---
title: Overview
---

## Introduction

A panel groups pages under one path, with branding and navigation. Create one with `NewPanel()`, passing its ID, and register it as a package of your app:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	laravel "go.laravel.com"
)

laravel.Options{
	Packages: []laravel.Package{
		filament.NewPanel("admin").
			BrandName("Acme Admin").
			Pages(
				filament.NewPage("dashboard"),
				filament.NewPage("settings"),
			),
	},
}
```

Build panels and pages once, independent of the current user. Resolve request-dependent content through [component callbacks](../forms/overview#field-callbacks).

A new panel uses `/{id}` as its path and starts with an empty "Dashboard" page. `Pages()` replaces these pages. The navigation follows the pages' order unless they [set a sort](pages#sorting-navigation-items), and the panel path redirects to its first item. An empty page list registers no page routes or redirect.

## Changing the brand name

The brand name is shown in the topbar and the browser tab. It's your application's name, from `config.App.Name` (`APP_NAME`), by default. Use `BrandName()` to change it:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	BrandName("Acme Admin")
```

## Changing the path

Use `Path()` to change the panel's path. Filament adds a leading slash and removes trailing slashes. A root panel is supported:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("app").
	Path("/")
```

Each panel needs its own ID and non-overlapping routes. Routes are named `filament.{id}.home` for the panel redirect and `filament.{id}.pages.{slug}` for pages.

## Protecting a panel

Panels inherit your app's `web` middleware group, including your application's changes to it. Keep your application's Inertia middleware in this group. Filament does not install a second copy of Laravel Go's middleware stack.

Panels have no access control of their own. Use `Middleware()` to append your application's middleware to the panel's group:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

filament.NewPanel("admin").
	Middleware(auth.Authenticate{})
```

This protects page visits, component method requests, uploads and the panel redirect. Middleware controls access to the panel; your application must also [authorize the data each page exposes](../security/authorizing-users). Hiding content or omitting a navigation link does not replace authorization.

### Replacing the middleware group

If a panel needs a different base stack, pass a fully configured native `web.Stack` to `MiddlewareGroup()`. For example, a panel function can receive the group your application's bootstrap code builds:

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

This replaces the inherited `web` group for this panel only. Global middleware still runs, followed by your replacement group and panel additions. Repeated `MiddlewareGroup()` calls replace the group; repeated `Middleware()` calls append additions. An empty or `nil` stack removes the inherited group. Middleware instances and their services remain shared.

You own the replacement stack, including cookie handling, sessions, request-forgery protection and your application's Inertia integration. Retain any authentication/session-loading middleware your application needs, and configure panel access separately: `auth.Authenticate` checks access, it does not load the signed-in user. Reuse your application's configured middleware instances and services rather than rebuilding a second stack with different session storage. A replacement `middleware.StartSession` needs the intended `session.Store`; its zero value only works with `SESSION_DRIVER=cookie` and encrypted cookies. A separate group does not isolate session cookies: configure cookie names, paths and domains for your deployment if isolation is required.

## Calling component methods

Each page has separate `GET` and `POST` routes at the same URL, such as `/admin/settings`. The `GET` renders the Inertia page; the `POST` calls a component method or handles an [upload](../forms/uploads) identified by `X-Filament-Upload`. The POST route is named `filament.{id}.pages.{slug}.methods`.

Use the server-provided `page.methodsUrl` for method requests. It includes the page's query string, so record resolvers can read the same selectors on subsequent requests. Resolve and authorize records on every request; these selectors remain untrusted. Form values, method arguments and changed fields belong in the JSON body, not the URL. Do not derive the endpoint from `window.location` or append a suffix.

For a component inside a form, include the form's absolute key as `form` alongside the absolute `component` key. Filament checks that the component belongs to that form, and a component that doesn't returns `404`. If you omit `form`, Filament looks for an exact page component first, then the longest matching form prefix. Include `form` to distinguish dotted keys that share a prefix. The shared frontend does this automatically.

For component methods, the shared frontend sends `Accept: application/json`, `Content-Type: application/json` and the CSRF token without `X-Inertia`. These are not Inertia visits: JSON requests carrying `X-Inertia` fail with `400`, and non-JSON bodies fail with `415`. Both routes use the panel's middleware, including any configured authentication and CSRF checks. Authentication failures use Laravel Go's JSON response when the request accepts JSON; middleware may reject a request before Filament checks its body.

Method bodies are limited to 512 KiB, with Laravel Go's native nesting and value-count limits (64 nesting levels and 1,000 values by default). Oversized bodies or value counts fail with `413`; excessive nesting fails with `400`. These POST checks do not apply to GET page rendering.

## Checking the panel's setup

When your app starts, registration rejects duplicate page slugs and absolute component keys, and other configuration mistakes, before adding routes. The app stops with every problem and its location. Two panels with the same ID also stop the app, because their route names collide:

```
panel "admin", page "settings", form "settings", field "owner": it searches the server, so it needs ResolveOptionsUsing, which resolves and validates chosen values
```

Callbacks are not evaluated at registration. Duplicate keys created by a `Schema()` callback fail the request instead.
