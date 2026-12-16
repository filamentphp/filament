---
title: Installation
---

## Introduction

This guide installs Filament into an existing [Laravel Rust](https://laravel.com/rust) application, then creates a panel.

> [!WARNING]
> Filament for Laravel Rust is unreleased and experimental, with no compatibility guarantees. Its crate and packages aren't published yet, so you install them from a checkout of the Filament repository.

## Checking the requirements

Filament for Laravel Rust needs:

- Laravel Rust 0.2 with the `inertia` feature
- Rust 1.99+
- An Inertia 3 frontend with React 19 and TypeScript, using `@inertiajs/react` 3.8+
- Node.js 22+

Keep your application's Inertia middleware in the `web` middleware group.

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

## Installing the frontend

Follow the [shared frontend setup](../../../ui/docs/01-overview.md#installing-the-frontend) to install the Vite plugin, Tailwind CSS, UI SDK, `dompurify` and `marked`, configure Vite and resolve Filament's Inertia pages.

### Loading the panel's theme

Replace the `vite_react_refresh()` and `vite()` calls in your root view's `<head>` with `filament_vite()`, passing your JavaScript entry point and any application stylesheets listed in your Vite inputs:

```html
{{ filament_vite("resources/js/app.tsx", app_styles=["resources/css/app.css"]) }}
{{ inertia_head }}
```

Panel pages load the panel's theme. Only pages outside the panel load your application's stylesheets. See [themes](../panels/themes) for custom themes and dark mode.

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
