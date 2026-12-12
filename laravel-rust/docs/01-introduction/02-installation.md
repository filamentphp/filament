---
title: Installation
---

## Introduction

This guide installs the `filament-laravel` crate and Filament's React components into an existing [Laravel Rust](https://laravel.com/rust) application, then creates a panel.

> [!WARNING]
> Filament for Laravel Rust is unreleased and experimental, with no compatibility or production-readiness guarantees. Use the same checkout for the crate and the frontend.

## Checking the requirements

Filament for Laravel Rust needs:

- A [Laravel Rust](https://laravel.com/rust) 0.2 application with the `inertia` feature and an Inertia + React + TypeScript frontend
- Rust 1.99 or later
- Node.js 22 or later

Keep your application's Inertia middleware in the `web` middleware group.

## Installing the crate

From your application's root, clone the [Filament repository](https://github.com/filamentphp/filament) beside your application:

```bash
git clone --branch 5.x https://github.com/filamentphp/filament.git ../filament
```

Add `filament-laravel` to the `[dependencies]` section of `Cargo.toml`. You import the crate as `filament`:

```toml
[dependencies]
filament-laravel = { path = "../filament/laravel-rust/filament" }
```

## Installing the frontend

Filament's React components are the `@filament-hq/ui` package, in the repository's `ui` directory. The `@filament-hq/ui-vite-plugin` package copies them into your app's `node_modules`. Neither is published yet. Install the plugin from the same checkout, along with the versions of UI SDK that Filament needs:

```bash
npm install --save-dev file:../filament/ui/vite-plugin
npm install --save-dev @tailwindcss/node@^4.1.0 tailwindcss@^4.1.0
npm install --save-exact @ui-sdk/core@0.1.0-beta.24 @ui-sdk/react@0.1.0-beta.24
```

Filament also needs React 19, `react-dom` 19 and `@inertiajs/react` 3.8 or later within Inertia 3. Check your application's installed versions before continuing.

Then copy the components on every `npm install`, by adding the plugin's `filament-ui` command to the `postinstall` script in `package.json`:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui"
    }
}
```

Run `npm install` after adding the script. If the installed dependencies do not match Filament's requirements, the plugin reports the command that fixes them.

### Configuring Vite

Add `filament()` to your existing `vite.config.ts`, with the same `path`, relative to the Vite root. This example assumes you already use the Laravel, Inertia and React Vite plugins. Keep your other plugins and inputs, including any Tailwind plugin for your application's CSS:

```ts
import filament from '@filament-hq/ui-vite-plugin'
import inertia from '@inertiajs/vite'
import react from '@vitejs/plugin-react'
import laravel from 'laravel-vite-plugin'
import { defineConfig } from 'vite'

export default defineConfig({
    plugins: [
        filament({ path: '../filament/ui' }),
        laravel({
            input: ['resources/js/app.tsx'],
        }),
        inertia(),
        react(),
    ],
})
```

### Resolving Filament's pages

In `resources/js/app.tsx`, wrap your existing Inertia page resolver in `createPageResolver()`. It resolves Filament's pages alongside your own:

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react'

const pages = import.meta.glob<{ default: ResolvedComponent }>(
    './pages/**/*.tsx',
)

void createInertiaApp({
    resolve: createPageResolver(
        async (name) => (await pages[`./pages/${name}.tsx`]()).default,
    ),
})
```

A panel's pages load the panel's theme instead of your app's CSS, so a visit between one of your app's pages and a panel page, or between two panels, reloads the page in full.

### Loading the panel's theme in the root view

Use `filament_vite()` once in your root view's `<head>`, passing your application's JavaScript entry point:

```html
{{ filament_vite("resources/js/app.tsx") }}
```

The helper loads the current panel's theme, your entry point and Filament's page module. If your application has non-panel pages with their own CSS, pass those stylesheets too. They load only outside a panel:

```html
{{ filament_vite("resources/js/app.tsx", app_styles=["resources/css/app.css"]) }}
```

Keep application CSS out of JavaScript imports so it does not also load on panel pages. Add your application stylesheets and custom panel themes to Vite's `input` array; the Filament plugin adds the default theme automatically.

The helper uses Laravel's Vite integration, including React Refresh and backend reload in development, production manifest assets, CSP nonces and manifest integrity hashes. Replace your root's `vite_react_refresh()` and `vite()` calls with it rather than loading the same entries twice. Keep the native Inertia head and body placeholders and your application's bootstrap. Add any CSP nonce required by your own inline scripts separately.

### Supporting dark mode

Filament's components follow the `dark` class on `<html>`. To follow the user's operating system, set it in an inline script in the root view's `<head>`, before the first paint:

```html
<script>
    (() => {
        const query = matchMedia('(prefers-color-scheme: dark)')
        const apply = () => document.documentElement.classList.toggle('dark', query.matches)

        apply()
        query.addEventListener('change', apply)
    })()
</script>
```

## Creating a panel

Keep your Filament code in `src/filament/`, with one definition per file. With one panel, define it in `src/filament.rs`, with its pages in `src/filament/pages/`:

```rust
use filament::Panel;

pub fn panel() -> Panel {
    Panel::new("admin")
}
```

Declare `pub mod filament;` in `src/lib.rs`. Refer to your app's module as `crate::filament`; the dependency is imported as `filament`. With several panels, give each its own module, such as `src/filament/admin.rs`, with its pages in `src/filament/admin/pages/`, and keep code that the panels share, such as custom components, directly in `src/filament/`.

Register each panel as a service provider in `src/app.rs`:

```rust
use laravel::Application;

Application::configure()
    .with_providers(|providers| {
        providers.add(crate::filament::panel());
    });
```

In a new Laravel Rust application, `npm run dev` starts the server, queue worker and Vite together. If the server is already running, use `npm run dev:vite` to start just Vite, or build the assets with `npm run build`. Visit `/admin` to see the panel's dashboard.

> [!WARNING]
> Panels have no access control of their own, so anyone can open them until you [add middleware](../panels/overview#protecting-a-panel) that checks the user.

Next, build a settings page with the [quickstart](quickstart), or learn how to [add pages](../panels/pages) to the panel.
