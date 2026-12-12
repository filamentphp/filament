---
title: Installation
---

## Introduction

This guide installs Filament into an existing Laravel application with an Inertia + React + TypeScript frontend, then creates a panel.

> [!WARNING]
> This implementation is unreleased and experimental, with no compatibility or production-readiness guarantees. Its packages are not published yet, so installation uses local source dependencies.

## Checking the requirements

Filament for Laravel PHP needs:

- PHP 8.4 or later
- Laravel 13
- Inertia Laravel 3, with `@inertiajs/react` 3.8 or later within Inertia 3
- React 19 and `react-dom` 19
- Node.js 22 or later

Keep your application's Inertia middleware in Laravel's `web` middleware group, and retain its root view and application bootstrap.

## Installing the package

Clone the [Filament repository](https://github.com/filamentphp/filament) beside your application:

```bash
git clone --branch 5.x https://github.com/filamentphp/filament.git ../filament
```

Add a path repository to your application's `composer.json`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../filament/laravel-php/filament",
            "options": {
                "versions": {
                    "filament/laravel": "dev-main"
                }
            }
        }
    ]
}
```

Then install the package. Laravel discovers its service provider automatically:

```bash
composer require filament/laravel:dev-main
```

## Installing the frontend

Install the Filament Vite plugin from the same checkout and pin both UI SDK packages to the versions Filament needs:

```bash
npm install --save-dev file:../filament/ui/vite-plugin
npm install --save-dev @tailwindcss/node@^4.1.0 tailwindcss@^4.1.0
npm install --save-exact @ui-sdk/core@0.1.0-beta.24 @ui-sdk/react@0.1.0-beta.24
```

Add the `filament-ui` command to your application's `postinstall` script in `package.json`. It copies the React components into `node_modules/@filament-hq/ui` after each installation:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui"
    }
}
```

Run `npm install` after adding the script. If the installed dependencies do not match Filament's requirements, the plugin reports the command that fixes them.

### Configuring Vite

Add `filament()` to your existing `vite.config.ts`. Its `path` is relative to the Vite root. This example assumes you already use the Laravel, Inertia and React Vite plugins. Keep your other plugins and inputs:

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

The plugin copies the components on each Vite run, compiles their CSS and adds Filament's default theme to the build. If your own CSS uses Tailwind, configure its Vite plugin separately.

### Resolving Filament's pages

Pass your application's page resolver to `createPageResolver()` in `resources/js/app.tsx`. It resolves Filament's pages alongside your own:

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

### Loading the panel's theme

Use `@filamentVite()` once in your Blade root view's `<head>`, replacing its `@viteReactRefresh` and `@vite` calls:

```blade
@filamentVite('resources/js/app.tsx')
@inertiaHead
```

Keep `@inertia` in the body. The directive loads the current panel's theme, your JavaScript entry point and Filament's page module. Keep application CSS out of JavaScript imports so it does not also load on panel pages. See [themes](../02-panels/03-themes.md) for application stylesheets, custom themes and dark mode.

## Creating a panel

Create an application service provider with `php artisan make:provider FilamentServiceProvider`, and register your panel in its `boot()` method:

```php
namespace App\Providers;

use Filament\Panel;
use Illuminate\Support\ServiceProvider;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Panel::make('admin')
            ->register();
    }
}
```

Ensure the provider is listed in `bootstrap/providers.php`. Run `npm run dev` alongside your Laravel server, or build assets with `npm run build`, then visit `/admin` to see the panel's dashboard.

> [!WARNING]
> Panels have no access control of their own. [Protect the panel with middleware](../02-panels/01-overview.md#protecting-a-panel) before exposing private data.

Next, build a settings page with the [quickstart](03-quickstart.md), or learn how to [add pages](../02-panels/02-pages.md) to the panel.
