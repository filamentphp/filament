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

Register the same panels for every user, and work out anything that depends on the request in [component callbacks](../forms/overview#field-callbacks).

A new panel's path is `/{id}`, and it has one empty "Dashboard" page, which `pages()` replaces. The navigation lists the pages in order, unless they [set a sort](navigation#sorting-navigation-items), and the panel's path redirects to the first one.

## Changing the brand name

The brand name shows in the topbar and the browser tab. It defaults to `APP_NAME`. To change it, use `brand_name()`:

```rust
use filament::Panel;

Panel::new("admin")
    .brand_name("Acme Admin")
```

## Changing the path

To change the panel's path, use `path()`. A panel may use the root path, `/`:

```rust
use filament::Panel;

Panel::new("app")
    .path("/")
```

Each panel needs its own ID and path.

## Protecting a panel

A panel uses your app's `web` middleware group, which must include your Inertia middleware. To add middleware, such as authentication, use `middleware()`:

```rust
use filament::Panel;
use laravel::auth::Authenticate;

Panel::new("app")
    .middleware(Authenticate)
```

Middleware runs on every request to the panel, but it doesn't authorize the data a page shows. [Authorize that too](../security/authorizing-users).

### Replacing the middleware group

To use a different middleware group, pass a native `MiddlewareGroup` to `middleware_group()`, such as one your app's bootstrap code builds:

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

The group replaces `web` for this panel only, so it needs what `web` provided: cookies, sessions, request forgery protection and your Inertia middleware. It doesn't isolate the panel's session cookie; set the cookie's name, path or domain for that.

## Calling component methods

Each page has a `GET` route that renders it and a `POST` route at the same URL that runs component methods and [uploads](../forms/upload-policies#understanding-request-and-validation-limits). The shared frontend calls it for you.

A client of your own sends JSON to the page's `methodsUrl`, with the CSRF token and without the `X-Inertia` header, and names the component by its absolute key, with its form's key as `form`. The URL keeps the page's query string, which is untrusted, so resolve and authorize records from it on every request. A request body may be up to 512 KiB, with 64 levels of nesting and as many values as the app's `server.max_input_vars`, 1,000 by default.

If the form supplies an `editBaseline`, send it with each form write and [handle conflicts](../../../ui/docs/04-custom-fields.md#reviewing-concurrent-edits) before treating a response as a successful save. The baseline and any choices you submit count towards the request limits.

## Checking the panel's setup

When your app boots, it fails on a duplicate panel ID, page slug or component key, and on any other mistake in a panel's setup, listing each with its location:

```
panel "admin", page "settings", form "settings", field "owner": a select must configure get_search_results_using() and get_option_labels_using() together; the label callback validates chosen values
```

Callbacks don't run at startup, so a duplicate key that a `schema()` callback returns fails its request instead.
