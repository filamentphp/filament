---
title: Quickstart
---

## Introduction

This guide builds a settings page with a form that loads the site's name and support email, validates changes and saves them. It assumes you've [installed Filament](installation) and that your application already lets users sign in.

## Building the settings page

Replace the panel in your `src/filament.rs` with one that has a settings page:

```rust
use filament::Panel;
use laravel::auth::Authenticate;

pub fn panel() -> Panel {
    Panel::new("admin")
        .middleware(Authenticate)
        .pages([crate::filament::pages::settings::page()])
}
```

The form loads and saves a typed struct. Create `src/settings.rs` with the settings and the functions that load and save them, using `serde` with its `derive` feature:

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

Then create the page in `src/filament/pages/settings.rs`:

```rust
use filament::Page;
use filament::forms::{Form, TextInput};

use crate::settings::{Settings, load, save};

pub fn page() -> Page {
    Page::new("settings")
        .title("Settings")
        .content([Form::new("settings")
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

Declare `mod settings;` in `src/lib.rs`, `pub mod pages;` in `src/filament.rs` and `pub mod settings;` in `src/filament/pages.rs`.

The `Authenticate` middleware requires users to sign in. The panel's pages replace its default dashboard. The form's `fill_using()` loads the saved settings, and `submit_using()` saves the validated values. Each field's name matches a field in `Settings`, and an empty text input submits `null`, so `support_email` is an `Option`.

> [!WARNING]
> Every signed-in user can change these settings. To limit them to administrators, [check the user's permissions](../security/authorizing-users).

The cache keeps this example short, but it can lose entries. Use durable storage for settings you can't afford to lose.

## Trying the form

Sign in and visit `/admin/settings`. Submit the form without a site name, and Filament shows an error under the field without saving. Enter a name and submit again. Filament saves the settings, with `None` for an empty support email, and loads them back into the form.

## Next steps

- Add more [fields](../forms/overview#adding-fields), or group them in [sections](../schemas/sections).
- Make fields follow each other's values with [expressions](../schemas/expressions).
- Load and save models with [persistence](../forms/persistence).
