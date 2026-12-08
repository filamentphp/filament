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

## Protecting a panel

Panels have no access control of their own. Use `middleware()` to attach your application's middleware after Laravel's `web` middleware:

```php
use Filament\Laravel\Panel;

Panel::make('admin')
    ->middleware(['auth', 'can:access-admin'])
    ->register();
```

This protects page visits and the panel redirect. Middleware controls access to the panel; your application must also authorize the data each page exposes. Hiding content or omitting a navigation link does not replace authorization.

## Checking the panel's setup

Registration rejects duplicate panel IDs, page slugs and absolute component keys before adding routes. Callbacks are not evaluated at registration. Duplicate keys created by a `schema()` callback fail the request instead.

This is the panel and presentation foundation. Forms, component server methods, expressions, binding, persistence and the shared conformance runner are not implemented in Laravel PHP yet.
