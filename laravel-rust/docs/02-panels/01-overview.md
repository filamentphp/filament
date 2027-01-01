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

A new panel's path is `/{id}`, and it has one empty "Dashboard" page, which `pages()` replaces. Pages from [plugins](plugins) stay. The navigation lists pages in registration order unless they [set a sort](navigation#sorting-navigation-items).

The panel's home route redirects to the first page in the navigation, skipping custom links. If no pages are listed, Filament tries the first registered page the user can access, then the tenant profile. The home route returns a 403 if neither is available.

To add a crate's resources and pages to some of your panels, add its [plugin](plugins) to each.

## Changing the brand name

The brand name shows in the topbar and the browser tab. It defaults to `APP_NAME`. To change it, use `brand_name()`:

```rust
use filament::Panel;

Panel::new("admin")
    .brand_name("Acme Admin")
```

<DynamicSetting language="rust" methods="brand_name()" expressions="none" />

## Adding a logo

To show an image instead of the brand name, pass its URL to `brand_logo()`. The image's alternative text names the brand, and the brand name shows instead if the image fails to load:

```rust
use filament::Panel;

Panel::new("admin")
    .brand_logo("/images/logo.svg")
```

If you need a different logo in dark mode, pass it to `dark_mode_brand_logo()` in the same way:

```rust
use filament::Panel;

Panel::new("admin")
    .brand_logo("/images/logo.svg")
    .dark_mode_brand_logo("/images/logo-dark.svg")
```

<DynamicSetting language="rust" methods="brand_logo() dark_mode_brand_logo()" expressions="none" />

The logo is `1.5rem` high. To change its size, set `--fi-logo-height` in the [panel's theme](themes):

```css
:root {
    --fi-logo-height: 2rem;
}
```

## Adding a favicon

To give the panel its own favicon, pass its URL to `favicon()`. Other panels and pages keep the favicon from your application's root view:

```rust
use filament::Panel;

Panel::new("admin")
    .favicon("/images/favicon.png")
```

<DynamicSetting language="rust" methods="favicon()" expressions="none" />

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

To give the panel its own login page instead, enable [authentication](authentication).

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

## Configuring error notifications

When `APP_DEBUG` is off, Filament shows a notification instead of the error page when a visit, or a table or lazy-loaded content load, fails. A `419` response, such as an expired session, tells the user to reload the page. To turn error notifications off, use `error_notifications(false)`:

```rust
use filament::Panel;

Panel::new("admin")
    .error_notifications(false)
```

To customize the notification's text, pass a title and body to `register_error_notification()`. An empty body shows only the title. Tables and lazy-loaded content keep their own text unless you register text for the status code:

```rust
use filament::Panel;

Panel::new("admin")
    .register_error_notification("An error occurred", "Please try again later.")
```

To register text for a specific HTTP status code, such as `404`, use `register_error_notification_for()`:

```rust
use filament::Panel;

Panel::new("admin")
    .register_error_notification("An error occurred", "Please try again later.")
    .register_error_notification_for(
        404,
        "Record not found",
        "The record you are looking for does not exist.",
    )
```

To show nothing for a status code, such as `403`, use `hidden_error_notification()`. To keep the error page for a visit, and a table's or lazy-loaded content's own notification, use `disabled_error_notification()`:

```rust
use filament::Panel;

Panel::new("admin")
    .hidden_error_notification(403)
    .disabled_error_notification(503)
```

### Configuring a page's error notifications

A page has the same methods, which override the panel's for the same status code:

```rust
use filament::Page;

Page::new("reports")
    .register_error_notification_for(404, "Report not found", "")
    .hidden_error_notification(403)
```

## Warning about unsaved changes

You may ask users to confirm before they leave a page with unsaved changes. This applies to [create](../resources/creating-records) and [edit](../resources/editing-records) pages and to open [action modals](../actions/modals). To turn it on, use `unsaved_changes_alerts()`:

```rust
use filament::Panel;

Panel::new("admin")
    .unsaved_changes_alerts(true)
```

<DynamicSetting language="rust" methods="unsaved_changes_alerts()" expressions="none" />

Closing the tab or reloading the page shows the browser's own warning. The alert never saves a draft.

To change the alert for a single page, use `unsaved_data_changes_alert()` on the page. `false` turns it off on a create or edit page, and `true` turns it on for the forms on any other page:

```rust
use filament::Page;

Page::new("settings")
    .unsaved_data_changes_alert(true)
```

To change it for one action, see [asking before discarding edits](../actions/modals#asking-before-discarding-edits).

## Calling component methods

Each panel page has a `GET` route that renders it and a `POST` route at the same path that runs component methods, [direct submissions](pages#submitting-a-form-directly) and [uploads](../forms/upload-policies#understanding-request-and-validation-limits). The shared frontend calls it for you.

Use the supplied `methodsUrl` unchanged. On tenant and profile pages, its query string also identifies the account or tenant that opened the page.

A client of your own sends JSON to the page's `methodsUrl`, with the CSRF token and without the `X-Inertia` header, and names the component by its absolute key, with its form's key as `form`. The URL keeps the page's query string, which is untrusted, so resolve and authorize records from it on every request. A request body may be up to 512 KiB, with 64 levels of nesting and as many values as the app's `server.max_input_vars`, 1,000 by default.

If the form supplies an `editBaseline`, send it with each form write and [handle conflicts](../../../ui/docs/04-custom-fields.md#reviewing-concurrent-edits) before treating a response as a successful save. The baseline and the server's comparison tokens may bring the total request size up to 1 MiB.

For a direct submission, post the flat field values to `methodsUrl` with the CSRF token and the `X-Filament-Form` header set to `encodeURIComponent()` of the form's absolute key.

## Checking the panel's setup

When your app boots, it fails on a duplicate panel ID, page slug or component key, and on any other mistake in a panel's setup, listing each with its location:

```
panel "admin", page "settings", form "settings", field "owner": a select must configure remote options() and get_option_labels_using() together; the label callback validates chosen values
```

Filament evaluates request-dependent component callbacks when rendering the page, so a duplicate key returned by a `schema()` callback fails its request instead.
