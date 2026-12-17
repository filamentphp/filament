---
title: Pages
---

## Introduction

A page has its own URL and navigation item on a [panel](overview). Filament renders your [schema](../schemas/overview) with its shared `filament/Page` frontend page, so you don't need to write a React page.

## Defining a page class

Create `app/Filament/Pages/Dashboard.php` and extend `Page`. In `configureContent()`, add components to the schema Filament supplies and return it:

```php
namespace App\Filament\Pages;

use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

class Dashboard extends Page
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Welcome')
                    ->schema([
                        Text::make('Choose a page from the navigation to get started.'),
                    ]),
            ]);
    }
}
```

Register the class in `pages()`. Filament infers the slug `dashboard` from `Dashboard`, so the page is available at `/admin/dashboard`:

```php
use App\Filament\Pages\Dashboard;
use Filament\Panel;

Panel::make('admin')
    ->pages([Dashboard::class])
    ->register();
```

Filament resolves page classes through Laravel's container. To customize a page for one panel, you may pass an instance such as `Dashboard::make()->navigationLabel('Home')`.

Registration reads the slug and content to add routes and check component keys, so keep them independent of the current request. Use [component callbacks](../forms/overview#field-callbacks) for content and visibility that depend on the request.

## Defining a page inline

For a simple page, you may pass `Page::make()` alongside page classes. Use `content()` to supply an array of components or a `Schema` with a [custom layout](../schemas/layouts#grid-system):

```php
use App\Filament\Pages\Dashboard;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Text;

Panel::make('admin')
    ->pages([
        Dashboard::class,
        Page::make('help')
            ->content([
                Text::make('Contact your workspace administrator for help.'),
            ]),
    ])
    ->register();
```

On a page class, `configureContent()` receives the schema you pass to `content()`. Calling `components()` replaces its components. To keep them, include `...$schema->getComponents()` in the array.

## Customizing the page title

The title shows in the browser tab and is the default heading and [navigation label](navigation#customizing-the-page-navigation-label). It defaults to the slug as a headline, so `site-settings` becomes "Site Settings". Override `getTitle()` on your page class or use `title()` on an instance:

```php
use Filament\Page;

Page::make('settings')
    ->title('Site settings');
```

## Customizing the page URL

The slug is the first argument of `make()`. A page class defaults to its class name in kebab case, so `SiteSettings` becomes `site-settings`. To change it, override `getSlug()`:

```php
use Filament\Page;

class Settings extends Page
{
    public function getSlug(): string
    {
        return 'site-settings';
    }
}
```

## Customizing the page heading

The heading at the top of the page defaults to the title. Override `getHeading()` on your page class or use `heading()` on an instance:

```php
use Filament\Page;

Page::make('dashboard')
    ->heading('Welcome back');
```

### Adding a page subheading

To add text below the heading, override `getSubheading()` on your page class or use `subheading()` on an instance:

```php
use Filament\Page;

Page::make('dashboard')
    ->subheading('Here is what changed since your last visit.');
```
