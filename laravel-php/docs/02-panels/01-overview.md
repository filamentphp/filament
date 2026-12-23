---
title: Overview
---

## Introduction

A panel groups [pages](pages) under one path, with branding and navigation. Register your panel in the `boot()` method of an application service provider. This example uses the `Settings` page from the [quickstart](../introduction/quickstart):

```php
namespace App\Providers;

use App\Filament\Pages\Settings;
use Filament\Panel;
use Illuminate\Support\ServiceProvider;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Panel::make('admin')
            ->brandName('Acme Admin')
            ->middleware(['auth'])
            ->pages([Settings::class])
            ->register();
    }
}
```

Add the provider to `bootstrap/providers.php`. Register the same panels for every user, and work out anything that depends on the request in [component callbacks](../forms/overview#field-callbacks).

A new panel's path is `/{id}`, and it has one empty "Dashboard" page, which `pages()` replaces. Pages from [plugins](plugins) stay. The navigation lists pages in registration order unless they [set a sort](navigation#sorting-navigation-items).

The panel's path redirects to the first page in the navigation. If all pages are hidden from navigation, it redirects to the first registered page.

You may also [register resource classes](../resources/overview#registering-a-resource-on-a-panel) with `resources()`. Each resource describes the records you can read through this panel without adding a page or navigation item.

To add a package's resources and pages to some of your panels, add its [plugin](plugins) to each.

If users belong to more than one organization, you may [enable tenancy](tenancy) to scope each page to the organization in its URL.

## Changing the brand name

The brand name shows in the topbar and the browser tab. It defaults to `config('app.name')`. To change it, use `brandName()`:

```php
use Filament\Panel;

Panel::make('admin')
    ->brandName('Acme Admin')
    ->register();
```

## Changing the path

To change the panel's path, use `path()`. A panel may use the root path, `/`:

```php
use Filament\Panel;

Panel::make('app')
    ->path('/')
    ->register();
```

Each panel needs its own ID and path. Its routes are named `filament.{id}.home` for the redirect and `filament.{id}.pages.{slug}` for each page.

## Protecting a panel

To give a panel its own login page, [enable authentication](authentication). If your application already signs users in, you can use its middleware instead.

A panel uses your application's `web` middleware group, which must include your Inertia middleware. To add middleware, such as authentication, use `middleware()`:

```php
use Filament\Panel;

Panel::make('admin')
    ->middleware(['auth', 'can:access-admin'])
    ->register();
```

Middleware runs on every request to the panel, but it doesn't authorize the data a page shows. [Authorize that too](../security/authorizing-users).

### Replacing the middleware group

To use a different middleware group, define it in `bootstrap/app.php` and select it with `middlewareGroup()`:

```php
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// In the application builder in `bootstrap/app.php`:
->withMiddleware(static function (Middleware $middleware): void {
    $middleware->group('staff-web', [
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        SubstituteBindings::class,
        HandleInertiaRequests::class,
    ]);
})
```

```php
use Filament\Panel;

Panel::make('staff')
    ->middlewareGroup('staff-web')
    ->middleware(['auth', 'can:access-staff'])
    ->register();
```

The group replaces `web` for this panel only, so it needs what `web` provided: cookies, sessions, request forgery protection and your Inertia middleware. It doesn't isolate the panel's session cookie; set the cookie's name, path or domain for that.

## Calling component methods

Each ordinary panel page has a `GET` route that renders it and a `POST` route at the same path, named `filament.{id}.pages.{slug}.methods`, that runs component methods, [direct submissions](pages#submitting-a-form-directly) and [uploads](../forms/upload-policies#understanding-request-and-validation-limits). The shared frontend calls it for you.

Use the supplied `methodsUrl` unchanged. On tenant and profile pages, its query string also identifies the account or tenant that opened the page.

A client of your own sends JSON to the page's `methodsUrl`, with the CSRF token and without the `X-Inertia` header, and names the component by its absolute key, with its form's key as `form`. The URL keeps the page's query string, which is untrusted, so resolve and authorize records from it on every request. A request body may be up to 512 KiB, with 64 levels of nesting and 1,000 values.

If the form supplies an `editBaseline`, send it with each form write and [handle conflicts](../../../ui/docs/04-custom-fields.md#reviewing-concurrent-edits) before treating a response as a successful save. The baseline and the server's comparison tokens may bring the total request size up to 1 MiB.

For a direct submission, post the flat field values to `methodsUrl` with the CSRF token and the `X-Filament-Form` header set to `encodeURIComponent()` of the form's absolute key.

## Checking the panel's setup

Registering a panel fails on a duplicate panel ID, page slug or component key. Filament evaluates request-dependent component callbacks when rendering the page, so a duplicate key returned by a `schema()` callback fails its request instead.
