---
title: Installation
---

## Introduction

This guide installs Filament into an existing Laravel application, then creates a panel.

> [!WARNING]
> Filament for Laravel PHP is unreleased and experimental, with no compatibility guarantees. Its packages aren't published yet, so you install them from a checkout of the Filament repository.

## Checking the requirements

Filament for Laravel PHP needs:

- PHP 8.4+ with the DOM, Filter, libxml, XMLReader and Zip extensions
- Laravel 13
- An Inertia 3 frontend with React 19 and TypeScript, using `@inertiajs/react` 3.8+
- Node.js 22+

Keep your application's Inertia middleware in the `web` middleware group. Filament's components send the asset version too, so after you deploy new assets, a browser still running the old ones reloads the page the next time a component calls the server. If a form has unsaved changes, it asks first when [unsaved changes alerts](../panels/overview#warning-about-unsaved-changes) are on, and otherwise keeps them and asks the user to reload.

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

Follow the [shared frontend setup](../../../ui/docs/01-overview.md#installing-the-frontend) to install the Vite plugin, Tailwind CSS, UI SDK, TipTap, `dompurify`, `marked`, `chart.js`, `chartjs-adapter-luxon` and `luxon`, configure Vite and resolve Filament's Inertia pages.

### Loading the panel's theme

Replace the `@viteReactRefresh` and `@vite` directives in your root view's `<head>` with `@filamentVite`, passing your JavaScript entry point and any application stylesheets listed in your Vite inputs:

```blade
@filamentVite('resources/js/app.tsx', appStyles: ['resources/css/app.css'])
@inertiaHead
```

Panel pages load the panel's theme. Only pages outside the panel load your application's stylesheets. See [themes](../panels/themes) for custom themes and dark mode.

For [right-to-left panels](../panels/localization#using-a-right-to-left-layout), set the language and direction on the root view's `<html>` element.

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
