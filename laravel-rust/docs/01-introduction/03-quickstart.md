---
title: Quickstart
---

## Introduction

This guide builds a settings page: a form that loads the site's settings, lets a logged-in user change them, and saves them when the user submits. It assumes you've [installed Filament](installation) and that your app already lets users log in.

The [`laravel-rust/demo`](https://github.com/filamentphp/filament/tree/5.x/laravel-rust/demo) app in the Filament repository is a working reference for Filament for Laravel Rust covering everything here, and more.

## Creating the panel

Define the panel in `src/filament.rs`, and protect it with your app's `Authenticate` middleware, so only logged-in users can open it:

```rust
use filament_laravel::Panel;
use laravel::auth::Authenticate;

pub fn panel() -> Panel {
    Panel::new("admin")
        .middleware(Authenticate)
        .pages([crate::filament::pages::settings::page()])
}
```

Declare the `pages` module in `src/filament.rs` and the `settings` module in `src/filament/pages.rs`, and register the panel in `src/app.rs`, as the [installation guide](installation#creating-a-panel) explains.

## Loading and saving the settings

The form loads its values from a struct, and passes the submitted values back as one. Keep the settings wherever your app keeps its data. This example keeps them in the cache, in `src/settings.rs`:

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

An empty text input submits `null`, so `support_email`, which isn't required, is an `Option`.

## Building the page

Create the page in `src/filament/pages/settings.rs`, with a [form](../forms/overview) that fills from `load()` and submits to `save()`:

```rust
use filament_laravel::Page;
use filament_laravel::forms::{Form, TextInput};

use crate::settings::{Settings, load, save};

pub fn page() -> Page {
    Page::new("settings")
        .title("Settings")
        .schema([Form::new("settings")
            .fill_using(|_| load())
            .submit_using(|_, settings: Settings| save(settings))
            .schema([
                TextInput::new("site_name")
                    .required(true)
                    .max_length(255),
                TextInput::new("support_email")
                    .email(),
            ])])
}
```

Each field's name is the name of its value in `Settings`. Visit `/admin/settings` to see the form, filled with the current settings. When the user submits, Filament validates the values, shows any errors under their fields, and otherwise calls `save()`.

## Next steps

- Learn what else a [form](../forms/overview) and its [fields](../forms/overview#form-fields) can do.
- Make fields follow each other's values with [expressions](../schemas/expressions).
- Check what each user may change, as [authorizing users](../security/authorizing-users) explains.
