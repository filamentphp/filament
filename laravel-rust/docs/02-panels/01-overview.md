---
title: Overview
---

## Introduction

A panel is a set of pages under one path, such as `/admin`, with a navigation that lists them. Create one with `Panel::new()`, passing its ID:

```rust
use filament_laravel::Panel;

pub fn panel() -> Panel {
    Panel::new("admin")
}
```

Register each panel as a service provider of your app:

```rust
use laravel::Application;

Application::configure().with_providers(|providers| {
    providers
        .add(filament_laravel::Panel::new("admin"))
        .add(filament_laravel::Panel::new("app"));
});
```

A new panel is served at `/{id}`, with its ID as its brand name and one empty "Dashboard" page.

## Adding pages

You may set the panel's pages using the `pages()` method:

```rust
use filament_laravel::{Page, Panel};

Panel::new("admin")
    .pages([
        Page::new("dashboard").title("Dashboard"),
        Page::new("settings").title("Settings"),
    ])
```

The pages appear in the navigation in this order, and the panel's own path redirects to the first. To learn how to fill a page with content, visit the [pages documentation](pages).

## Changing the path

A panel is served at its ID by default. You may serve it at another path using the `path()` method:

```rust
use filament_laravel::Panel;

Panel::new("app")
    .path("/")
```

The path gets a leading `/` and loses any trailing one, so `"app/"` serves the panel at `/app`.

## Setting the brand name

The name shown at the top of the panel is its ID by default. You may set another using the `brand_name()` method:

```rust
use filament_laravel::Panel;

Panel::new("admin")
    .brand_name("Acme Admin")
```

## Protecting a panel

Panels have no access control of their own. You may run middleware on every route of the panel, after your app's `web` middleware, using the `middleware()` method. For example, to let only logged-in users in:

```rust
use filament_laravel::Panel;
use laravel::auth::Authenticate;

Panel::new("app")
    .middleware(Authenticate)
```

> [!WARNING]
> The middleware protects the panel's pages and the requests their components make, not what each user may see or change inside the panel, which [authorizing users](../security/authorizing-users) explains.

## Using a custom theme

Panels load Filament's default theme. You may load your own using the `vite_theme()` method. To learn how to write one, visit the [themes documentation](themes).

## Checking the panel's setup

When your app boots, each panel checks the setup of its pages, forms and fields, such as two fields with the same name, a form without a key, or a component with methods but no key. If anything is wrong, the app stops and lists every problem once, in definition order, each with its location:

```
panel "admin", page "settings", form "settings", field "owner": it has default(), which a multiple select doesn't support
```

This means mistakes show when you start the app, not when a user opens the page.

Components that only a `schema_using()` callback returns can't be checked at startup, since they depend on the form's state. Problems with them, such as two components with the same key, fail the request instead.
