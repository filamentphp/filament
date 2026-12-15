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

## Defining a page in its own file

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

Pages without a group come first. Groups follow the order of their first page, unless you [order them](#ordering-navigation-groups).

### Customizing navigation groups

You may customize navigation groups by calling `navigationGroups()` on the panel, and passing `NavigationGroup` objects in order:

```php
use Filament\Heroicon;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;

Panel::make('admin')
    ->navigationGroups([
        NavigationGroup::make()
            ->label('Shop')
            ->icon(Heroicon::OutlinedShoppingCart),
        NavigationGroup::make()
            ->label('Blog')
            ->icon(Heroicon::OutlinedPencil),
        NavigationGroup::make()
            ->label('Settings')
            ->icon(Heroicon::OutlinedCog6Tooth),
    ])
    // ...
    ->register();
```

In this example, we pass in a custom `icon()` for the groups. A page's `navigationGroup()` matches a group by its label.

To keep a short identifier on your pages while showing a different label, key the group by the identifier:

```php
use Filament\Navigation\NavigationGroup;
use Filament\Page;
use Filament\Panel;

Panel::make('admin')
    ->navigationGroups([
        'shop' => NavigationGroup::make('Online shop'),
    ])
    ->pages([
        Page::make('orders')
            ->navigationGroup('shop'),
    ])
    ->register();
```

#### Ordering navigation groups

By using `navigationGroups()`, you are defining a new order for the navigation groups. If you just want to reorder the groups and not define an entire `NavigationGroup` object, you may just pass the labels of the groups in the new order:

```php
use Filament\Panel;

Panel::make('admin')
    ->navigationGroups([
        'Shop',
        'Blog',
        'Settings',
    ])
    // ...
    ->register();
```

Groups you don't register come after the registered ones, in the order of their first page.

### Registering navigation groups with an enum

You can use an enum class to register navigation groups, which allows you to control their labels, icons, and order in a single place, without needing to register them on the panel.

To do this, you can create an enum class with cases for each group, and pass a case to a page's `navigationGroup()`:

```php
use Filament\Page;

enum NavigationGroup
{
    case Shop;

    case Blog;

    case Settings;
}

Page::make('orders')
    ->navigationGroup(NavigationGroup::Shop);
```

The order that the cases are defined in will control the order of the navigation groups.

You can also implement the `HasLabel` interface on the enum class, to define a custom label for each group:

```php
use Filament\Contracts\HasLabel;

enum NavigationGroup implements HasLabel
{
    case Shop;

    case Blog;

    case Settings;

    public function getLabel(): string
    {
        return match ($this) {
            self::Shop => 'Online shop',
            self::Blog => 'Blog',
            self::Settings => 'Settings',
        };
    }
}
```

You can also implement the `HasIcon` interface on the enum class, to define a custom icon for each group:

```php
use Filament\Contracts\HasIcon;
use Filament\Heroicon;

enum NavigationGroup implements HasIcon
{
    case Shop;

    case Blog;

    case Settings;

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Shop => Heroicon::OutlinedShoppingCart,
            self::Blog => Heroicon::OutlinedPencil,
            self::Settings => Heroicon::OutlinedCog6Tooth,
        };
    }
}
```

If some pages set their group as a string instead, pass the enum class to `navigationGroups()`, so a string that matches a case's name uses that case's label, icon and position:

```php
use Filament\Page;
use Filament\Panel;

enum NavigationGroup
{
    case Shop;

    case Blog;
}

Panel::make('admin')
    ->navigationGroups(NavigationGroup::class)
    ->pages([
        Page::make('orders')
            ->navigationGroup('Shop'),
    ])
    ->register();
```

## Disabling page navigation items

Use `registerNavigation(false)` to leave a page out of the navigation. It's still served at its URL, so protect it with [middleware](01-overview.md#protecting-a-panel) if needed:

```php
use Filament\Page;

Page::make('audit-log')
    ->registerNavigation(false);
```
