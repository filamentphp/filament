---
title: Overview
---

## Introduction

A panel is a set of pages under one path, such as `/admin`, with a navigation that lists them. Create one with `Panel::new()`, passing its ID:

```rust
use filament::Panel;

pub fn panel() -> Panel {
    Panel::new("admin")
}
```

Register each panel as a service provider of your app:

```rust
use filament::Panel;
use laravel::Application;

Application::configure()
    .with_providers(|providers| {
        providers
            .add(Panel::new("admin"))
            .add(Panel::new("app"));
    });
```

A new panel is served at `/{id}`, with its ID as its brand name and one empty "Dashboard" page.

## Adding pages

You may set the panel's pages using the `pages()` method:

```rust
use filament::{Page, Panel};

Panel::new("admin")
    .pages([
        Page::new("dashboard")
            .title("Dashboard"),
        Page::new("settings")
            .title("Settings"),
    ])
```

The pages appear in the navigation in this order, and the panel's own path redirects to the first. To learn how to fill a page with content, visit the [pages documentation](pages).

## Changing the path

A panel is served at its ID by default. You may serve it at another path using the `path()` method:

```rust
use filament::Panel;

Panel::new("app")
    .path("/")
```

The path gets a leading `/` and loses any trailing one, so `"app/"` serves the panel at `/app`.

## Calling component methods

Each page has `GET` and `POST` routes at the same URL, such as `/admin/settings`. The `GET` renders the page; the `POST` calls a component method and returns JSON. Requests with the `X-Filament-Upload` header instead perform [upload operations](../forms/uploads#understanding-request-and-validation-limits) on that same `POST` route.

The shared frontend uses `page.methodsUrl` for method requests. If you build your own integration, use this URL rather than deriving it from `window.location` or appending a suffix. It preserves the page's query string. Query selectors remain untrusted: resolve and authorize records on every request. Send form values, method arguments and changed fields in the JSON body, not the URL.

For a component inside a form, send the owning form's absolute `form` key alongside the absolute `component` key. For example, `{ "form": "files", "component": "files.archive.rows", "method": "add", "state": { "rows": [] } }` addresses `archive.rows` inside `files`, even if the page also has a `files.archive` form. Filament only looks inside the specified form. A nonexistent or unrelated form or a component it doesn't contain returns `404`. The form itself may use the same key for `form` and `component`.

Omit `form` for page components. With an omitted or empty `form`, an exact page component wins; otherwise Filament uses the longest matching form key followed by a `.`. The same rules apply to uploads.

The shared frontend sends `Accept: application/json`, `Content-Type: application/json` and the CSRF token without `X-Inertia`. Method requests are not Inertia visits: JSON requests carrying `X-Inertia` fail with `400`, and non-JSON bodies fail with `415`. Both routes use the panel's middleware group and additions, including any configured authentication and CSRF checks. Authentication failures use Laravel Rust's JSON response when the request accepts JSON; your middleware may reject a request before Filament checks its body.

Method bodies are limited to 512 KiB, 64 nesting levels and the app's `server.max_input_vars` value count (1,000 by default), counting object members and list items recursively. Oversized bodies or value counts fail with `413`; excessive nesting fails with `400`. The 512 KiB limit belongs only to the POST route, not GET page rendering.

## Setting the brand name

The name shown at the top of the panel is its ID by default. You may set another using the `brand_name()` method:

```rust
use filament::Panel;

Panel::new("admin")
    .brand_name("Acme Admin")
```

## Protecting a panel

Panels inherit your app's `web` middleware group, including your application's changes to it. Keep your application's Inertia middleware in this group. Filament does not install a second copy of Laravel Rust's middleware stack.

Panels have no access control of their own. You may append middleware to every route of the panel using the `middleware()` method. For example, to let only logged-in users in:

```rust
use filament::Panel;
use laravel::auth::Authenticate;

Panel::new("app")
    .middleware(Authenticate)
```

> [!WARNING]
> The middleware protects the panel's pages and the requests their components make, not what each user may see or change inside the panel, which [authorizing users](../security/authorizing-users) explains.

### Replacing the middleware group

If a panel needs a different base stack, pass a fully configured native `MiddlewareGroup` to `middleware_group()`. For example, a panel factory can receive the group your application's bootstrap code builds:

```rust
use filament::Panel;
use laravel::auth::Authenticate;
use laravel::http::MiddlewareGroup;

pub fn staff_panel(group: MiddlewareGroup) -> Panel {
    Panel::new("staff")
        .middleware_group(group)
        .middleware(Authenticate)
}
```

This replaces the inherited `web` group for this panel only. Global middleware still runs, followed by your replacement group and panel additions in order. Repeated `middleware_group()` calls replace the group; repeated `middleware()` calls append additions, regardless of which setter you call first. An empty group explicitly removes the inherited group rather than restoring the default.

> [!WARNING]
> You own the replacement stack, including cookie handling, sessions, request-forgery protection and your application's Inertia integration. Retain any authentication session-loading middleware your application needs, and configure panel access separately. `Authenticate` checks access; it does not replace middleware that loads the signed-in user. Reuse your application's configured middleware instances and services rather than rebuilding a second stack with different session storage. A separate group does not isolate session cookies: configure cookie names, paths and domains for your deployment if isolation is required.

## Using a custom theme

Panels load Filament's default theme. You may load your own using the `vite_theme()` method. To learn how to write one, visit the [themes documentation](themes).

## Checking the panel's setup

When your app boots, each panel checks the setup of its pages, forms and fields, such as two fields with the same name, a form without a key, or a component with methods but no key. If anything is wrong, the app stops and lists every problem once, in definition order, each with its location:

```
panel "admin", page "settings", form "settings", field "owner": it searches the server, so it needs resolve_options_using(), which resolves and validates chosen values
```

This means mistakes show when you start the app, not when a user opens the page.

Components that only a `schema()` callback returns can't be checked at startup, since they depend on the form's state. Problems with them, such as two components with the same key, fail the request instead.
