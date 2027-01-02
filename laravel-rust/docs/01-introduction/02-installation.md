---
title: Installation
---

## Introduction

This guide installs Filament into an existing [Laravel Rust](https://laravel.com/rust) application, then creates a panel.

> [!WARNING]
> Filament for Laravel Rust is unreleased and experimental, with no compatibility guarantees. Its crate and packages aren't published yet, so you install them from a checkout of the Filament repository.

## Checking the requirements

Filament for Laravel Rust needs:

- Laravel Rust 0.7 with the `inertia` feature
- Rust 1.99+
- An Inertia 3 frontend with React 19 and TypeScript, using `@inertiajs/react` 3.8+
- Node.js 22+

Keep your application's Inertia middleware in the `web` middleware group. Filament's components send the asset version too, so after you deploy new assets, a browser still running the old ones reloads the page the next time a component calls the server. If a form has unsaved changes, it asks first when [unsaved changes alerts](../panels/overview#warning-about-unsaved-changes) are on, and otherwise keeps them and asks the user to reload.

## Installing Filament

Clone the [Filament repository](https://github.com/filamentphp/filament) beside your application:

```bash
git clone --branch 5.x https://github.com/filamentphp/filament.git ../filament
```

Add the checkout's `filament-laravel` crate to the `[dependencies]` section of your application's `Cargo.toml`. You import it as `filament`:

```toml
[dependencies]
filament-laravel = { path = "../filament/laravel-rust/filament" }
```

Enable optional features as you need them. `database` adds model-backed features such as resources, `agents` adds [agents](../panels/agents) and includes `database`, and `s3` adds direct uploads to S3:

```toml
[dependencies]
filament-laravel = { path = "../filament/laravel-rust/filament", features = ["agents"] }
```

## Preserving form input

Laravel trims strings and converts empty strings to `null` before Filament receives them. This includes passwords in `state.password` and inside repeaters. A field's raw value is the value Filament receives, before [field cleanup](../forms/text-input#stripping-characters).

If your application only serves panels, remove these two defaults in the `with_middleware()` callback in `src/app.rs`. Keep your other middleware:

```rust
use laravel::http::MiddlewareConfig;
use laravel::http::middleware::{ConvertEmptyStringsToNull, TrimStrings};

fn preserve_form_input(middleware: &mut MiddlewareConfig) {
    middleware.remove::<TrimStrings>();
    middleware.remove::<ConvertEmptyStringsToNull>();
}
```

> [!WARNING]
> Removing middleware affects every route. If your application also serves other routes, keep the defaults and add only the exact paths you need to each exception list. `state.members.first.name` matches only the item keyed `first`. Neither `state.*` nor `state.members.*.name` matches generated item keys. You can't preserve all such values with these exceptions.

For example, to keep spaces in a password and a known member's name, and preserve empty strings for both, use these settings instead. Include your existing exceptions in each list, since `replace()` replaces earlier settings. Laravel still exempts top-level password fields from trimming.

```rust
use laravel::http::MiddlewareConfig;
use laravel::http::middleware::{ConvertEmptyStringsToNull, TrimStrings};

fn preserve_selected_input(middleware: &mut MiddlewareConfig) {
    let paths = ["state.password", "state.members.first.name"];
    middleware.replace(TrimStrings::except(paths));
    middleware.replace(ConvertEmptyStringsToNull::except(paths));
}
```

## Installing the frontend

Follow the [shared frontend setup](../../../ui/docs/01-overview.md#installing-the-frontend) to install the Vite plugin, Tailwind CSS, UI SDK, TipTap, `dompurify`, `marked`, `chart.js`, `chartjs-adapter-luxon` and `luxon`, configure Vite and resolve Filament's Inertia pages.

### Loading the panel's theme

Replace the `vite_react_refresh()` and `vite()` calls in your root view's `<head>` with `filament_vite()`, passing your JavaScript entry point and any application stylesheets listed in your Vite inputs:

```html
{{ filament_vite("resources/js/app.tsx", app_styles=["resources/css/app.css"]) }}
{{ inertia_head }}
```

Panel pages load the panel's theme. Only pages outside the panel load your application's stylesheets. See [themes](../panels/themes) for custom themes and dark mode.

For [right-to-left panels](../panels/localization#using-a-right-to-left-layout), set the language and direction on the root view's `<html>` element.

## Creating a panel

Create `src/filament.rs`, declare `pub mod filament;` in `src/lib.rs`, and define a panel in it:

```rust
use filament::Panel;

pub fn panel() -> Panel {
    Panel::new("admin")
}
```

Register the panel as a service provider in `src/app.rs`:

```rust
use laravel::Application;

Application::configure()
    .with_providers(|providers| {
        providers.add(crate::filament::panel());
    });
```

Run `npm run dev`, which starts a new Laravel Rust application's server, queue worker and Vite together, or build the assets with `npm run build`, then visit `/admin` to see the panel's dashboard.

> [!WARNING]
> Anyone can open a panel until you [protect it with middleware](../panels/overview#protecting-a-panel).

Next, build a settings page with the [quickstart](quickstart).
