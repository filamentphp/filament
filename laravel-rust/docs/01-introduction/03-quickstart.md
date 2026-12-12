---
title: Quickstart
---

## Introduction

This guide builds a settings page: a form that loads the site's settings, lets a logged-in user change them, and saves them when the user submits. It assumes you've [installed Filament](installation) and that your app already lets users log in.

## Creating the panel

Update the panel in `src/filament.rs`. `pages()` replaces the default dashboard with the settings page you'll build below. `Authenticate` requires users to sign in.

> [!WARNING]
> This example lets every signed-in user change the same site settings. If only administrators should have access, [check their permissions](../security/authorizing-users) before using it in your application.

```rust
use filament::Panel;
use laravel::auth::Authenticate;

pub fn panel() -> Panel {
    Panel::new("admin")
        .middleware(Authenticate)
        .pages([crate::filament::pages::settings::page()])
}
```

Add `pub mod pages;` to `src/filament.rs` and `pub mod settings;` to `src/filament/pages.rs`. Keep the panel registration in `src/app.rs` from the [installation guide](installation#creating-a-panel).

## Loading and saving the settings

The form loads its values from a struct and passes the submitted values back as one. This example uses the cache and requires `serde` with its `derive` feature. Create `src/settings.rs`:

```rust
use laravel::cache;
use laravel::time::ToSpan;
use serde::{Deserialize, Serialize};

const CACHE_KEY: &str = "site.settings";

#[derive(Default, Deserialize, Serialize)]
pub struct Settings {
    site_name: String,
    support_email: Option<String>,
}

pub async fn load() -> laravel::Result<Settings> {
    Ok(cache::get(CACHE_KEY).await?.unwrap_or_default())
}

pub async fn save(settings: Settings) -> laravel::Result<()> {
    cache::put(CACHE_KEY, settings, 10.years()).await
}
```

Declare `mod settings;` in `src/lib.rs`. An empty text input submits `null`, so `support_email`, which isn't required, is an `Option`.

> [!NOTE]
> Cache entries can expire or be evicted. Use durable storage for settings you cannot afford to lose.

## Building the page

Create the page in `src/filament/pages/settings.rs`, with a [form](../forms/overview) that fills from `load()` and submits to `save()`:

```rust
use filament::Page;
use filament::forms::{Form, TextInput};

use crate::settings::{Settings, load, save};

pub fn page() -> Page {
    Page::new("settings")
        .title("Settings")
        .schema([Form::new("settings")
            .fill_using(|_| load())
            .schema([
                TextInput::new("site_name")
                    .required(true)
                    .max_length(255),
                TextInput::new("support_email")
                    .email(),
            ])
            .submit_using(|_, settings: Settings| save(settings))])
}
```

Each field's name matches a field in `Settings`. Sign in and visit `/admin/settings`. Try submitting without a site name. Filament shows the error under the field and skips `save()`. Enter a name and submit again. Filament calls `save()` with the validated settings, then calls `load()` again to show the saved values.

## Continuing with Filament

- Learn what else a [form](../forms/overview) and its [fields](../forms/overview#adding-fields) can do.
- Make fields follow each other's values with [expressions](../schemas/expressions).
- Check what each user may change, as [authorizing users](../security/authorizing-users) explains.
