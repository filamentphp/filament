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

Register the same panels for every user, and work out anything that depends on the request in [component callbacks](../forms/overview#field-callbacks).

A new panel's path is `/{id}`, and it has one empty "Dashboard" page, which `Pages()` replaces. The navigation lists the pages in order, unless they [set a sort](navigation#sorting-navigation-items), and the panel's path redirects to the first one.

## Changing the brand name

The brand name shows in the topbar and the browser tab. It defaults to `config.App.Name` (`APP_NAME`). To change it, use `BrandName()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	BrandName("Acme Admin")
```

## Changing the path

To change the panel's path, use `Path()`. A panel may use the root path, `/`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("app").
	Path("/")
```

Each panel needs its own ID and path. Its routes are named `filament.{id}.home` for the redirect and `filament.{id}.pages.{slug}` for each page.

## Protecting a panel

A panel uses your app's `web` middleware group, which must include your Inertia middleware. To add middleware, such as authentication, use `Middleware()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

filament.NewPanel("admin").
	Middleware(auth.Authenticate{})
```

Middleware runs on every request to the panel, but it doesn't authorize the data a page shows. [Authorize that too](../security/authorizing-users).

### Replacing the middleware group

To use a different middleware group, pass a native `web.Stack` to `MiddlewareGroup()`, such as one your app's bootstrap code builds:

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

The group replaces `web` for this panel only, so it needs what `web` provided: cookies, sessions, request forgery protection and your Inertia middleware. A replacement `middleware.StartSession` needs your `session.Store`. It doesn't isolate the panel's session cookie; set the cookie's name, path or domain for that.

## Calling component methods

Each page has a `GET` route that renders it and a `POST` route at the same URL, named `filament.{id}.pages.{slug}.methods`, that runs component methods and [uploads](../forms/upload-policies#understanding-request-and-validation-limits). The shared frontend calls it for you.

A client of your own sends JSON to the page's `methodsUrl`, with the CSRF token and without the `X-Inertia` header, and names the component by its absolute key, with its form's key as `form`. The URL keeps the page's query string, which is untrusted, so resolve and authorize records from it on every request. A request body may be up to 512 KiB, with 64 levels of nesting and 1,000 values.

If the form supplies an `editBaseline`, send it with each form write and [handle conflicts](../../../ui/docs/04-custom-fields.md#reviewing-concurrent-edits) before treating a response as a successful save. The baseline and any choices you submit count towards the request limits.

## Checking the panel's setup

When your app starts, it fails on a duplicate panel ID, page slug or component key, and on any other mistake in a panel's setup, listing each with its location:

```
panel "admin", page "settings", form "settings", field "owner": it must configure GetSearchResultsUsing and GetOptionLabelsUsing together; the label callback validates chosen values
```

Callbacks don't run at startup, so a duplicate key that a `Schema()` callback returns fails its request instead.
