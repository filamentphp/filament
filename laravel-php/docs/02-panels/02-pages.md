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

Filament renders every page with its shared `filament/Page` frontend page, so you don't need to write a React page.

To [set the layout](../03-schemas/01-overview.md#setting-columns), pass a `Schema` to `content()` instead of an array, such as `Schema::make()->columns(2)->components([...])`.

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

Registration reads the slug and content to add routes and check component keys, so keep them independent of the current request. Use [component callbacks](../04-forms/01-overview.md#field-callbacks) for content and visibility that depend on the request.

## Customizing the page title

The title shows in the browser tab, and is the default heading and navigation label. It defaults to the slug as a headline, so `site-settings` becomes "Site Settings". To change it, use `title()`:

```php
use Filament\Page;

Page::make('settings')
    ->title('Site settings');
```

## Customizing the page navigation label

To change the page's label in the navigation without changing its title, use `navigationLabel()`:

```php
use Filament\Page;

Page::make('settings')
    ->navigationLabel('Preferences');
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

## Customizing a navigation item's icon

To show an icon beside the page's navigation label, use `navigationIcon()`. It accepts a `Heroicon` case or any [icon name](../../../ui/docs/10-icons.md):

```php
use Filament\Heroicon;
use Filament\Page;

Page::make('dashboard')
    ->navigationIcon(Heroicon::OutlinedHome);
```

### Switching navigation item icon when it is active

To show a different icon while the page is open, use `activeNavigationIcon()`:

```php
use Filament\Heroicon;
use Filament\Page;

Page::make('dashboard')
    ->navigationIcon(Heroicon::OutlinedHome)
    ->activeNavigationIcon(Heroicon::Home);
```

## Sorting navigation items

To move a page in the navigation, use `navigationSort()`. Items sort from the lowest number, and pages without a sort count as `-1`:

```php
use Filament\Page;

Page::make('settings')
    ->navigationSort(2);
```

## Grouping navigation items

To put pages under a label in the navigation, use `navigationGroup()`. Each group opens as a dropdown of its pages:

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

If some pages set their group as a string, pass the enum class to `navigationGroups()`. A string that matches a case's name then uses that case's label, icon and position:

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

To leave a page out of the navigation, use `registerNavigation(false)`. It's still served at its URL, so protect it with [middleware](01-overview.md#protecting-a-panel) if needed:

```php
use Filament\Page;

Page::make('audit-log')
    ->registerNavigation(false);
```
