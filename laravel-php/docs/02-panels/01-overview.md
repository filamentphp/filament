---
title: Overview
---

## Introduction

A panel groups pages under one path, with branding and navigation. Register your panels in the `boot()` method of an application service provider:

```php
use Filament\Laravel\Page;
use Filament\Laravel\Panel;
use Illuminate\Support\ServiceProvider;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Panel::make('admin')
            ->brandName('Acme Admin')
            ->pages([
                Page::make('dashboard')->title('Dashboard'),
                Page::make('settings')->title('Settings'),
            ])
            ->register();
    }
}
```

Add this provider to your application's `bootstrap/providers.php`. Panel routes support Laravel's `route:cache`; Filament keeps component objects and callbacks in the application container rather than serializing them into the route cache. Keep panel and page registration independent of the current user. Resolve request-dependent content through [component callbacks](../03-schemas/01-overview.md#resolving-settings-from-the-request).

A new panel uses `/{id}` as its path and its ID as its brand name, and starts with an empty "Dashboard" page. `pages()` replaces these pages. Navigation follows their configured order, and the panel path redirects to the first page. An empty page list registers no routes.

## Changing the path

Use `path()` to change the panel's path. Filament adds a leading slash and removes trailing slashes. A root panel is supported:

```php
use Filament\Laravel\Panel;

Panel::make('app')
    ->path('/')
    ->register();
```

Each panel needs its own ID and non-overlapping routes. Routes are named `filament.{id}` for the panel redirect and `filament.{id}.pages.{slug}` for pages.

## Calling component methods

Each page has separate `GET` and `POST` routes at the same URL, such as `/admin/settings`. The `GET` renders the Inertia page; the `POST` calls a component method and returns JSON. The POST route is named `filament.{id}.pages.{slug}.methods`, independently of the GET route's `filament.{id}.pages.{slug}` name.

Use the server-advertised `page.methodsUrl` for method requests. It includes the page's query string, so record resolvers can read the same query selectors on the subsequent POST. These selectors remain untrusted: resolve and authorize the record on every request. Form values, method arguments and changed fields belong in the JSON body, never in the URL. Do not derive the endpoint from `window.location` or append a suffix.

The shared frontend sends `Accept: application/json`, `Content-Type: application/json` and the CSRF token without `X-Inertia`. Method requests are not Inertia visits: JSON requests carrying `X-Inertia` fail with `400`, and non-JSON bodies fail with `415`. Both routes retain Laravel's `web` middleware and your panel middleware, including authentication and CSRF checks. Authentication failures use Laravel's JSON response when the request accepts JSON; your middleware may reject a request before Filament checks its body.

Method bodies are limited to 512 KiB, 64 nesting levels and 1,000 values, counting object members and list items recursively. Oversized bodies or value counts fail with `413`; excessive nesting fails with `400`. These POST checks do not apply to GET page rendering.

The previous `/methods` endpoint is not registered. Reload pages left open across this change so they receive the current `methodsUrl`.

## Protecting a panel

Panels have no access control of their own. Use `middleware()` to attach your application's middleware after Laravel's `web` middleware:

```php
use Filament\Laravel\Panel;

Panel::make('admin')
    ->middleware(['auth', 'can:access-admin'])
    ->register();
```

This protects page visits, component method requests and the panel redirect. Middleware controls access to the panel; your application must also authorize the data each page exposes. Hiding content or omitting a navigation link does not replace authorization.

## Checking the panel's setup

Registration rejects duplicate panel IDs, page slugs and absolute component keys before adding routes. Callbacks are not evaluated at registration. Duplicate keys created by a `schema()` callback fail the request instead.
