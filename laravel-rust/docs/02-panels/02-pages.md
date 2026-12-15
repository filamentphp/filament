---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Create one with `Page::new()`, passing its slug, and add it to a panel with [`pages()`](overview#adding-pages):

```rust
use filament::Page;

pub fn page() -> Page {
    Page::new("settings")
}
```

Keep each page in its own file in your panel's `pages` module, such as `src/filament/admin/pages/settings.rs`, with a `pub fn page()` that returns it.

## Setting the title

A page's title is its slug until you set one using the `title()` method. It's shown at the top of the page and in the panel's navigation:

```rust
use filament::Page;

Page::new("settings")
    .title("Site settings")
```

## Adding content

You may set the components that make up the page's content using the `schema()` method:

```rust
use filament::Page;
use filament::schemas::{Section, Text};

Page::new("dashboard")
    .title("Dashboard")
    .schema([Section::new("Welcome")
        .description("Everything you need to run the site.")
        .schema([Text::new("Choose a page from the navigation to get started.")])])
```

A page can hold any [schema components](../schemas/overview), including [forms](../forms/overview), [mixed in one list](../schemas/overview#sharing-a-state-path-between-fields):

```rust
use filament::Page;
use filament::forms::{Form, TextInput};
use filament::schemas::{Component, Text};

Page::new("settings")
    .schema([
        Component::from(Text::new("These settings apply to the whole site.")),
        Component::from(
            Form::new("settings")
                .schema([TextInput::new("site_name")]),
        ),
    ])
```

The page has no component key or methods. Its schema is the root for its components' [keys](../schemas/overview#setting-component-keys).
