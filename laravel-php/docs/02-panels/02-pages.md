---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Add pages to a panel with [`pages()`](overview).

Use `content()` to compose a page from [schema components](../schemas/overview):

```php
use Filament\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Page::make('dashboard')
    ->content([
        Section::make('Welcome')
            ->description('Everything you need to run the site.')
            ->schema([
                Text::make('Choose a page from the navigation to get started.'),
            ]),
    ]);
```

Filament renders every page with its shared `filament/Page` frontend page, so you don't need to write a React page.

To [set the layout](../schemas/layouts#grid-system), pass a `Schema` to `content()` instead of an array, such as `Schema::make()->columns(2)->components([...])`.

## Defining a page in its own file

To define a page in its own class, extend `Page` and override its getters:

```php
namespace App\Filament\Pages;

use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

class Settings extends Page
{
    public function getTitle(): string
    {
        return 'Site settings';
    }

    public function getContent(): Schema
    {
        return Schema::make()
            ->components([
                Section::make('Workspace')
                    ->schema([
                        Text::make('Configure your workspace.'),
                    ]),
            ]);
    }
}
```

Register the class name in `pages()`, alongside any page instances:

```php
use App\Filament\Pages\Settings;
use Filament\Page;
use Filament\Panel;

Panel::make('admin')
    ->pages([
        Settings::class,
        Page::make('help'),
    ])
    ->register();
```

Filament resolves page classes through Laravel's container. You may also pass `Settings::make()` with fluent setters.

Registration reads the slug and content to add routes and check component keys, so keep them independent of the current request. Use [component callbacks](../forms/overview#field-callbacks) for content and visibility that depend on the request.

## Customizing the page title

The title shows in the browser tab, and is the default heading and [navigation label](navigation#customizing-the-page-navigation-label). It defaults to the slug as a headline, so `site-settings` becomes "Site Settings". To change it, use `title()`:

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

The heading at the top of the page defaults to the title. To change it, use `heading()`:

```php
use Filament\Page;

Page::make('dashboard')
    ->heading('Welcome back');
```

### Adding a page subheading

To add text below the heading, use `subheading()`:

```php
use Filament\Page;

Page::make('dashboard')
    ->subheading('Here is what changed since your last visit.');
```
