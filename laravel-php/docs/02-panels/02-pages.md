---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Add pages to a panel with [`pages()`](01-overview.md).

Use `content()` to compose a page from [schema components](../03-schemas/01-overview.md):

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

You do not need to create a React page for each PHP page. Filament renders the content using its shared `filament/Page` frontend page.

`content()` accepts an array, which uses the default one-column layout, or a `Schema`, such as `Schema::make()->columns(2)->components([...])`. See [configuring the layout](../03-schemas/01-overview.md#setting-columns).

## Defining a page class

Extend `Page` and override its getters to define a page in its own PHP class. Routing, navigation, validation and rendering use these getters, just as they do for an inline page:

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

Register the class name in `pages()`. You can mix page classes and instances:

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

Filament resolves page classes through Laravel's container. You can also pass `Settings::make()` with fluent setters. Overridden getters take precedence over fluent setters, unless the override calls the parent getter.

Keep the slug stable and `getContent()` independent of the current request: registration calls it to validate component keys, before rendering a page. Use [component callbacks](../04-forms/01-overview.md#field-callbacks) for request-dependent content and visibility.

## Customizing the page title

By default, the title is the slug as a headline: `site-settings` becomes "Site Settings". Use `title()` to change it:

```php
use Filament\Page;

Page::make('settings')
    ->title('Site settings');
```

The title is shown in the browser tab, and is the default heading and navigation label.

## Customizing the page navigation label

Use `navigationLabel()` to change the page's label in the navigation without changing its title:

```php
use Filament\Page;

Page::make('settings')
    ->navigationLabel('Preferences');
```

## Customizing the page URL

The slug is the first argument of `make()`. In a page class without a slug argument, it's the kebab-case class name: `SiteSettings` becomes `site-settings`. Override `getSlug()` to change it:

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

The heading at the top of the page is the title by default. Use `heading()` to change it:

```php
use Filament\Page;

Page::make('dashboard')
    ->heading('Welcome back');
```

### Adding a page subheading

Use `subheading()` to add text below the heading:

```php
use Filament\Page;

Page::make('dashboard')
    ->subheading('Here is what changed since your last visit.');
```

## Customizing a navigation item's icon

Use `navigationIcon()` to show an icon beside the page's navigation label. It accepts a `Heroicon` case or any [icon name](../../../ui/docs/10-icons.md):

```php
use Filament\Heroicon;
use Filament\Page;

Page::make('dashboard')
    ->navigationIcon(Heroicon::OutlinedHome);
```

### Switching navigation item icon when it is active

Use `activeNavigationIcon()` to show a different icon while the page is open:

```php
use Filament\Heroicon;
use Filament\Page;

Page::make('dashboard')
    ->navigationIcon(Heroicon::OutlinedHome)
    ->activeNavigationIcon(Heroicon::Home);
```

## Sorting navigation items

Navigation items follow the order of `pages()`. Use `navigationSort()` to move a page. Items sort from the lowest number, and pages without a sort count as `-1`:

```php
use Filament\Page;

Page::make('settings')
    ->navigationSort(2);
```

## Grouping navigation items

Use `navigationGroup()` to put pages under a label in the navigation. Each group opens as a dropdown of its pages:

```php
use Filament\Page;
use Filament\Panel;

Panel::make('admin')
    ->pages([
        Page::make('dashboard'),
        Page::make('users')
            ->navigationGroup('Settings'),
        Page::make('billing')
            ->navigationGroup('Settings'),
    ])
    ->register();
```

Pages without a group come first. Groups follow the order of their first page.

## Disabling page navigation items

Use `registerNavigation(false)` to leave a page out of the navigation. It's still served at its URL, so protect it with [middleware](01-overview.md#protecting-a-panel) if needed:

```php
use Filament\Page;

Page::make('audit-log')
    ->registerNavigation(false);
```
