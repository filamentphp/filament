---
title: Installation
---

## Introduction

This guide installs Filament into an existing Laravel application, then creates a panel.

> [!WARNING]
> Filament for Laravel PHP is unreleased and experimental, with no compatibility guarantees. Its packages aren't published yet, so you install them from a checkout of the Filament repository.

## Checking the requirements

Filament for Laravel PHP needs:

- PHP 8.4+
- Laravel 13
- An Inertia 3 frontend with React 19 and TypeScript, using `@inertiajs/react` 3.8+
- Node.js 22+

Keep your application's Inertia middleware in the `web` middleware group.

## Installing Filament

Clone the [Filament repository](https://github.com/filamentphp/filament) beside your application:

```bash
git clone --branch 5.x https://github.com/filamentphp/filament.git ../filament
```

Add the checkout as a path repository in your application's `composer.json`:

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

Install Filament's Vite plugin from the same checkout, with the Tailwind CSS, UI SDK and Markdown packages Filament needs:

```bash
npm install --save-dev file:../filament/ui/vite-plugin
npm install --save-dev @tailwindcss/node@^4.1.0 tailwindcss@^4.1.0
npm install --save-exact @ui-sdk/core@0.1.0-beta.24 @ui-sdk/react@0.1.0-beta.24
npm install dompurify@^3.5.1 marked@^18.4.2
```

Add the plugin's `filament-ui` command to the `postinstall` script in `package.json`. It copies Filament's React components into `node_modules/@filament-hq/ui` after each installation:

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui"
    }
}
```

Run `npm install` after adding the script. If your dependencies don't match Filament's requirements, the plugin prints the command that fixes them.

### Configuring Vite

Add `filament()` to the plugins in your `vite.config.ts`, with the checkout's `ui` directory as its `path`, relative to the Vite root:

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

The plugin compiles Filament's CSS and adds the default theme to the build. If your own CSS uses Tailwind, keep your Tailwind plugin too.

### Resolving Filament's pages

Wrap your Inertia page resolver in `createPageResolver()` in `resources/js/app.tsx`. It resolves Filament's pages alongside your own:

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

Replace the `@viteReactRefresh` and `@vite` directives in your root view's `<head>` with `@filamentVite`, passing your JavaScript entry point:

```blade
@filamentVite('resources/js/app.tsx')
@inertiaHead
```

It loads the current panel's theme, your entry point and Filament's page module. Keep application CSS out of your JavaScript imports, so it doesn't load on panel pages. The [themes documentation](../panels/themes) covers application stylesheets, custom themes and dark mode.

## Creating a panel

Create a service provider with `php artisan make:provider FilamentServiceProvider`, and register a panel in its `boot()` method:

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

Check that the provider is listed in `bootstrap/providers.php`. Run `npm run dev` alongside your Laravel server, or build the assets with `npm run build`, then visit `/admin` to see the panel's dashboard.

> [!WARNING]
> Anyone can open a panel until you [protect it with middleware](../panels/overview#protecting-a-panel).

Next, build a settings page with the [quickstart](quickstart).
