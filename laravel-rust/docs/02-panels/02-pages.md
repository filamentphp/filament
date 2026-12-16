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

Filament renders every page with its shared `filament/Page` frontend page, so you don't need to write a React page.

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

## Customizing the page URL

The slug is the argument of `Page::new()`:

```rust
use filament::Page;

Page::new("site-settings")
```

## Customizing the page heading

The heading at the top of the page defaults to the title. To change it, use `heading()`:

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
