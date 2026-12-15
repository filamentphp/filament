---
title: Overview
---

## Introduction

A panel groups pages under one path, with branding and navigation. Register each panel as a service provider of your app:

```rust
use filament::{Page, Panel};
use laravel::Application;

Application::configure()
    .with_providers(|providers| {
        providers.add(
            Panel::new("admin")
                .brand_name("Acme Admin")
                .pages([
                    Page::new("dashboard"),
                    Page::new("settings"),
                ]),
        );
    });
```

Keep panel and page registration independent of the current user. Resolve request-dependent content through [component callbacks](../forms/overview#field-callbacks).

A new panel uses `/{id}` as its path and starts with an empty "Dashboard" page. `pages()` replaces these pages. The navigation follows the pages' order unless they [set a sort](pages#sorting-navigation-items), and the panel path redirects to its first item. An empty page list registers no page routes or redirect.

## Changing the brand name

The brand name is shown in the topbar and the browser tab. It's your app's name, from `APP_NAME`, by default. Use `brand_name()` to change it:

```rust
use filament::Panel;

Panel::new("admin")
    .brand_name("Acme Admin")
```

## Changing the path

Use `path()` to change the panel's path. Filament adds a leading slash and removes trailing slashes. A root panel is supported:

```rust
use filament::Panel;

Panel::new("app")
    .path("/")
```

Each panel needs its own ID and non-overlapping routes.

## Protecting a panel

Panels inherit your app's `web` middleware group, including your application's changes to it. Keep your application's Inertia middleware in this group. Filament does not install a second copy of Laravel Rust's middleware stack.

Panels have no access control of their own. Use `middleware()` to append your application's middleware to the panel's group, such as `Authenticate` to let only logged-in users in:

```rust
use filament::Panel;
use laravel::auth::Authenticate;

Panel::new("app")
    .middleware(Authenticate)
```

This protects page visits, component method requests, uploads and the panel redirect. Middleware controls access to the panel; your callbacks must also [authorize the data](../security/authorizing-users) each page exposes. Hiding content or omitting a navigation link does not replace authorization.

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

You own the replacement stack, including cookie handling, sessions, request-forgery protection and your application's Inertia integration. Retain any authentication session-loading middleware your application needs, and configure panel access separately. `Authenticate` checks access; it does not replace middleware that loads the signed-in user. Reuse your application's configured middleware instances and services rather than rebuilding a second stack with different session storage. A separate group does not isolate session cookies: configure cookie names, paths and domains for your deployment if isolation is required.

## Calling component methods

Each page has `GET` and `POST` routes at the same URL, such as `/admin/settings`. The `GET` renders the Inertia page; the `POST` calls a component method and returns JSON. Requests with the `X-Filament-Upload` header instead perform [upload operations](../forms/upload-policies#understanding-request-and-validation-limits) on that same `POST` route.

Use the server-provided `page.methodsUrl` for method requests. It includes the page's query string, so record resolvers can read the same selectors on subsequent requests. Resolve and authorize records on every request; these selectors remain untrusted. Form values, method arguments and changed fields belong in the JSON body, not the URL. Do not derive the endpoint from `window.location` or append a suffix.

For a component inside a form, include the form's absolute key as `form` alongside the absolute `component` key. For example, `{ "form": "files", "component": "files.archive.rows", "method": "add", "state": { "rows": [] } }` addresses `archive.rows` inside `files`, even if the page also has a `files.archive` form. Filament only looks inside that form: a nonexistent or unrelated form, or a component it doesn't contain, returns `404`. If you omit `form`, Filament looks for an exact page component first, then the longest matching form key followed by a `.`. The same rules apply to uploads. The shared frontend does this automatically.

For component methods, the shared frontend sends `Accept: application/json`, `Content-Type: application/json` and the CSRF token without `X-Inertia`. These are not Inertia visits: JSON requests carrying `X-Inertia` fail with `400`, and non-JSON bodies fail with `415`. Both routes use the panel's middleware group and additions, including any configured authentication and CSRF checks. Authentication failures use Laravel Rust's JSON response when the request accepts JSON; your middleware may reject a request before Filament checks its body.

Method bodies are limited to 512 KiB, 64 nesting levels and the app's `server.max_input_vars` value count (1,000 by default), counting object members and list items recursively. Oversized bodies or value counts fail with `413`; excessive nesting fails with `400`. These POST checks do not apply to GET page rendering.

## Checking the panel's setup

When your app boots, it rejects duplicate panel IDs, and each panel checks the setup of its pages, forms and fields, such as duplicate page slugs, two fields with the same name, a form without a key, or a component with methods but no key. If anything is wrong, the app stops and lists every problem once, in definition order, each with its location:

```
panel "admin", page "settings", form "settings", field "owner": a select must configure get_search_results_using() and get_option_labels_using() together; the label callback validates chosen values
```

Callbacks are not evaluated at startup. Components that only a `schema()` callback returns can't be checked until a request, so problems with them, such as two components with the same key, fail the request instead.
