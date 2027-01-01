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

A new panel's path is `/{id}`, and it has one empty "Dashboard" page, which `Pages()` replaces. Pages from [plugins](plugins) stay. The navigation lists pages in registration order unless they [set a sort](navigation#sorting-navigation-items).

The panel's home route redirects to the first page in the navigation, skipping custom links. If no pages are listed, Filament tries the first registered page the user can access, then the tenant profile. The home route returns a 403 if neither is available.

To add a module's resources and pages to some of your panels, add its [plugin](plugins) to each.

## Changing the brand name

The brand name shows in the topbar and the browser tab. It defaults to `config.App.Name` (`APP_NAME`). To change it, use `BrandName()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	BrandName("Acme Admin")
```

<DynamicSetting language="go" methods="BrandName()" expressions="none" />

## Adding a logo

To show an image instead of the brand name, pass its URL to `BrandLogo()`. The image's alternative text names the brand, and the brand name shows instead if the image fails to load:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	BrandLogo("/images/logo.svg")
```

If you need a different logo in dark mode, pass it to `DarkModeBrandLogo()` in the same way:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	BrandLogo("/images/logo.svg").
	DarkModeBrandLogo("/images/logo-dark.svg")
```

<DynamicSetting language="go" methods="BrandLogo() DarkModeBrandLogo()" expressions="none" />

The logo is `1.5rem` high. To change its size, set `--fi-logo-height` in the [panel's theme](themes):

```css
:root {
    --fi-logo-height: 2rem;
}
```

## Adding a favicon

To give the panel its own favicon, pass its URL to `Favicon()`. Other panels and pages keep the favicon from your application's root view:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	Favicon("/images/favicon.png")
```

<DynamicSetting language="go" methods="Favicon()" expressions="none" />

## Changing the path

To change the panel's path, use `Path()`. A panel may use the root path, `/`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("app").
	Path("/")
```

Each panel needs its own ID and path. Its routes are named `filament.{id}.home` for the redirect and `filament.{id}.pages.{slug}` for each page.

## Protecting a panel

A panel uses your app's `web` middleware group, which must include your Inertia middleware. You may enable [Filament's authentication pages](authentication) or keep your application's sign-in flow and use `Middleware()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

filament.NewPanel("admin").
	Middleware(auth.Authenticate{})
```

`auth.Authenticate{}` checks the request's guard on every panel request. For session authentication, keep `auth.Session[models.User]{}` in `web` after session startup. [Authorize the data](../security/authorizing-users) each page shows separately.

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

The group replaces `web` for this panel only, so it needs what `web` provided: cookies, sessions, the authentication guard, request forgery protection and your Inertia middleware. A replacement `middleware.StartSession` needs your `session.Store`. It doesn't isolate the panel's session cookie; set the cookie's name, path or domain for that.

## Configuring error notifications

When `APP_DEBUG` is off, Filament shows a notification instead of the error page when a visit, or a table or lazy-loaded content load, fails. A `419` response, such as an expired session, tells the user to reload the page. To turn error notifications off, use `ErrorNotifications(false)`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	ErrorNotifications(false)
```

To customize the notification's text, pass a title and body to `RegisterErrorNotification()`. An empty body shows only the title. Tables and lazy-loaded content keep their own text unless you register text for the status code:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	RegisterErrorNotification("An error occurred", "Please try again later.")
```

To register text for a specific HTTP status code, such as `404`, use `RegisterErrorNotificationFor()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	RegisterErrorNotification("An error occurred", "Please try again later.").
	RegisterErrorNotificationFor(404, "Record not found", "The record you are looking for does not exist.")
```

To show nothing for a status code, such as `403`, use `HiddenErrorNotification()`. To keep the error page for a visit, and a table's or lazy-loaded content's own notification, use `DisabledErrorNotification()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	HiddenErrorNotification(403).
	DisabledErrorNotification(503)
```

### Configuring a page's error notifications

A page has the same methods, which override the panel's for the same status code:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("reports").
	RegisterErrorNotificationFor(404, "Report not found", "").
	HiddenErrorNotification(403)
```

## Warning about unsaved changes

You may ask users to confirm before they leave a page with unsaved changes. This applies to [create](../resources/creating-records) and [edit](../resources/editing-records) pages and to open [action modals](../actions/modals). To turn it on, use `UnsavedChangesAlerts()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	UnsavedChangesAlerts(true)
```

<DynamicSetting language="go" methods="UnsavedChangesAlerts()" expressions="none" />

Closing the tab or reloading the page shows the browser's own warning. The alert never saves a draft.

To change the alert for a single page, use `UnsavedDataChangesAlert()` on the page. `false` turns it off on a create or edit page, and `true` turns it on for the forms on any other page:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("settings").
	UnsavedDataChangesAlert(true)
```

To change it for one action, see [asking before discarding edits](../actions/modals#asking-before-discarding-edits).

## Calling component methods

Each panel page has a `GET` route that renders it and a `POST` route at the same path that runs component methods, [direct submissions](pages#submitting-a-form-directly) and [uploads](../forms/upload-policies#understanding-request-and-validation-limits). The shared frontend calls it for you.

Use the supplied `methodsUrl` unchanged. On tenant and profile pages, its query string also identifies the account or tenant that opened the page.

A client of your own sends JSON to the page's `methodsUrl`, with the CSRF token and without the `X-Inertia` header, and names the component by its absolute key, with its form's key as `form`. The URL keeps the page's query string, which is untrusted, so resolve and authorize records from it on every request. A request body may be up to 512 KiB, with 64 levels of nesting and 1,000 values.

If the form supplies an `editBaseline`, send it with each form write and [handle conflicts](../../../ui/docs/04-custom-fields.md#reviewing-concurrent-edits) before treating a response as a successful save. The baseline and the server's comparison tokens may bring the total request size up to 1 MiB.

For a direct submission, post the flat field values to `methodsUrl` with the CSRF token and the `X-Filament-Form` header set to `encodeURIComponent()` of the form's absolute key.

## Checking the panel's setup

When your app starts, it fails on a duplicate panel ID, page slug or component key, and on any other mistake in a panel's setup, listing each with its location:

```
panel "admin", page "settings", form "settings", field "owner": it must configure remote Options and GetOptionLabelsUsing together; the label callback validates chosen values
```

Filament evaluates request-dependent component callbacks when rendering the page, so a duplicate key returned by a `Schema()` callback fails its request instead.
