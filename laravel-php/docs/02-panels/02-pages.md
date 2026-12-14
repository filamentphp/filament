---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Its slug is also its title until you set `title()`. Add pages to a panel with [`pages()`](01-overview.md).

Use `schema()` to compose a page from [schema components](../03-schemas/01-overview.md):

```php
use Filament\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Page::make('dashboard')
    ->title('Dashboard')
    ->schema([
        Section::make('Welcome')
            ->description('Everything you need to run the site.')
            ->schema([
                Text::make('Choose a page from the navigation to get started.'),
            ]),
    ]);
```

You do not need to create a React page for each PHP page. Filament renders the schema using its shared `filament/Page` frontend page.

## Defining a page class

Extend `Page` and override its getters to define a page in its own PHP class. Routing, navigation, schema validation and rendering use these getters, just as they do for an inline page:

```php
namespace App\Filament\Pages;

use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

class Settings extends Page
{
    public function getSlug(): string
    {
        return 'site-settings';
    }

    public function getTitle(): string
    {
        return 'Site settings';
    }

    public function getSchema(): Schema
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

Register the class name in `pages()`. You can mix page classes and instances:

```php
use App\Filament\Pages\Settings;
use Filament\Page;
use Filament\Panel;

Panel::make('admin')
    ->pages([
        Settings::class,
        Page::make('help')
            ->title('Help'),
    ])
    ->register();
```

Filament resolves page classes through Laravel's container. You can also pass `Settings::make()` or an instance you resolve yourself. Overridden getters take precedence over fluent setters, unless the override calls the parent getter.

Return a `Schema` to configure the page's immediate layout, for example `Schema::make()->columns(2)->components([...])`. The fluent `schema()` setter accepts either a `Schema` or an array, which uses the default one-column layout. See [configuring the layout](../03-schemas/01-overview.md#configuring-the-layout).

Without a slug argument or a `getSlug()` override, the slug is the kebab-case class name: `SiteSettings` becomes `site-settings`. The default title is the resolved slug. You can override only the getters you need and keep the fluent setters for the rest.

Keep the slug stable and `getSchema()` independent of the current request: registration calls it to validate component keys, before rendering a page. Use [component callbacks](../03-schemas/01-overview.md#resolving-settings-from-the-request) for request-dependent content and visibility.
