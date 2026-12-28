---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Add pages to a panel with [`pages()`](overview).

Use `content()` to compose a page from [schema components](../schemas/overview):

```rust
use filament::Page;
use filament::schemas::{Section, Text};

Page::new("dashboard")
    .content([Section::new("Welcome")
        .description("Everything you need to run the site.")
        .schema([Text::new("Choose a page from the navigation to get started.")])])
```

Filament renders pages registered through `pages()` with `filament/Page`, so you don't need to write a React page.

To [set the layout](../schemas/layouts#grid-system), pass a `Schema` to `content()` instead of a list, such as `Schema::new([...]).columns(2)`. Components of different types, such as a text and a [form](../forms/overview), [share a list as a tuple](../schemas/overview#sharing-a-state-path-between-fields):

```rust
use filament::Page;
use filament::forms::{Form, TextInput};
use filament::schemas::Text;

Page::new("settings")
    .content((
        Text::new("These settings apply to the whole site."),
        Form::new("settings")
            .schema([TextInput::new("site_name")]),
    ))
```

## Using a simple page

Use `Page::simple()` to fill the screen without the panel navigation or page header. Add it alongside other pages in `pages()`:

```rust
use filament::schemas::{Center, SimpleHeader};
use filament::{Page, Panel, Width};

Panel::new("admin")
    .pages([
        Page::new("dashboard"),
        Page::simple("welcome")
            .content([
                Center::new()
                    .max_width(Width::Medium)
                    .schema([
                        SimpleHeader::new("Welcome to your workspace"),
                    ]),
            ]),
    ])
```

Simple pages use the same middleware, access checks, forms and actions as other pages. To link to a simple page from the panel navigation, call `register_navigation(true)` on it.

The title sets the browser title. Instead of `heading()` and `subheading()`, use a [simple header](../schemas/layouts#adding-a-simple-header) and its child schema to place the heading and subheading.

`Page::simple()` returns a `Page`, so you may also define it in its own module. Register [authentication pages](authentication) through `login::<User>()` and the other authentication methods instead of `pages()`.

## Submitting a form directly

Use `submit_directly(true)` on a form to send its fields only when the user submits it. Filament validates and transforms the fields, then saves the record using [model persistence](../forms/persistence) or calls `submit_using()` before redirecting to the same page with its query string:

```rust
use filament::Page;
use filament::forms::{Form, TextInput};
use serde::Deserialize;

#[derive(Deserialize)]
struct Preferences {
    project_name: String,
}

Page::new("project-preferences")
    .content([
        Form::new("preferences")
            .submit_directly(true)
            .schema([
                TextInput::new("project_name")
                    .required(true),
            ])
            .submit_using(|context, data: Preferences| async move {
                context.request().session()?.put("project_name", data.project_name);
                Ok(())
            }),
    ])
```

You may place multiple direct and ordinary forms on the same page. If validation fails, Filament returns the errors without flashing the directly submitted values to the session.

If the response is lost or the redirect fails, the submission may already have completed. Filament asks the user to check the result and blocks that form until the page reloads.

By default, Inertia sends only the first error per field after the redirect. To [show every validation message](../forms/validation#showing-every-validation-message) on a direct form, call `show_all_validation_messages(true)` on the field and return `config.all_errors(true)` from `configure()` in your `HandleInertiaRequests` middleware.

Only page forms support direct submission. Use ordinary forms in mounted surfaces such as modals.

Direct forms don't support [conflict protection](../forms/persistence#resolving-concurrent-edits), live updates, component methods or submit action arguments. Use fixed options for selects. Use an ordinary form for components with uploads and fields with item schemas, such as repeaters.

## Defining a page in its own module

To define a page in its own module, write a function that returns it, such as in `src/filament/pages/settings.rs`:

```rust
use filament::Page;
use filament::schemas::{Section, Text};

pub fn page() -> Page {
    Page::new("settings")
        .title("Site settings")
        .content([Section::new("Workspace")
            .schema([Text::new("Configure your workspace.")])])
}
```

Pass its result to `pages()`, alongside any other pages. You may chain more setters on it there:

```rust
use filament::{Page, Panel};

Panel::new("admin")
    .pages([
        crate::filament::pages::settings::page()
            .navigation_group("Settings"),
        Page::new("help"),
    ])
```

The panel reads the slug and content when the app starts, to add routes and check component keys, so keep them independent of the current request. Use [component callbacks](../forms/overview#field-callbacks) for content and visibility that depend on the request.

## Customizing the page title

The title shows in the browser tab, and is the default heading and [navigation label](navigation#customizing-the-page-navigation-label). It defaults to the slug as a headline, so `site-settings` becomes "Site Settings". To change it, use `title()`:

```rust
use filament::Page;

Page::new("settings")
    .title("Site settings")
```

Choose a title that identifies the page even if you set a different heading. When a user navigates within a panel, Filament announces the new page's title to screen readers and focuses the main content unless the page has already set focus.

## Customizing the page URL

The slug is the argument of `Page::new()`:

```rust
use filament::Page;

Page::new("site-settings")
```

## Customizing the page heading

On pages with a panel header, the heading defaults to the title. To change it, use `heading()`:

```rust
use filament::Page;

Page::new("dashboard")
    .heading("Welcome back")
```

### Adding a page subheading

To add text below the heading, use `subheading()`:

```rust
use filament::Page;

Page::new("dashboard")
    .subheading("Here is what changed since your last visit.")
```

## Customizing the page header

To place actions beside the heading, use `header_actions()`:

```rust
use filament::actions::Action;
use filament::Page;

Page::new("dashboard")
    .header_actions([
        Action::new("reports")
            .url("/admin/reports"),
    ])
```

To replace the heading, subheading and actions together, pass a schema to `header()`. An empty schema restores the default header. [Simple pages](#using-a-simple-page) use their own header in the content instead.
