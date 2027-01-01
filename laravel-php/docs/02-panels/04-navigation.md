---
title: Navigation
---

## Introduction

Filament adds [pages](pages) to the panel's navigation using their titles as labels. [Simple pages](pages#using-a-simple-page) are hidden by default.

By default, Filament displays a sidebar on desktop. On small screens, the menu button opens the navigation in a drawer.

## Customizing the page navigation label

To change the page's label in the navigation without changing its title, use `navigationLabel()`:

```php
use Filament\Page;

Page::make('settings')
    ->navigationLabel('Preferences');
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

## Adding a badge to a navigation item

Use `navigationBadge()` to display text or a count beside a page. Pass `0` to show zero or `null` to remove the badge:

```php
use App\Models\Order;
use App\Models\User;
use Filament\Context;
use Filament\Page;

Page::make('orders')
    ->navigationBadge(static fn (Context $context, User $user): int => $context->newQuery(Order::class)
        ->where('assigned_to', $user->getAuthIdentifier())
        ->where('status', 'pending')
        ->count())
    ->navigationBadgeColor('warning')
    ->navigationBadgeTooltip('Outstanding orders');
```

Filament calculates the badge when it builds the navigation. On a page class, you may override `getNavigationBadge()`, `getNavigationBadgeColor()` and `getNavigationBadgeTooltip()` instead.

<DynamicSetting language="php" methods="navigationBadge() navigationBadgeColor() navigationBadgeTooltip()" expressions="none" />

### Refreshing badges when records change

Use `realtimeNavigationBadges()` to rebuild the navigation after a committed change to a resource's model. [Observe the model](../schemas/realtime#observing-model-changes) and pass each resource whose changes affect a badge:

```php
use App\Filament\Resources\Orders\OrderResource;
use Filament\Panel;

Panel::make('admin')
    ->realtimeNavigationBadges([OrderResource::class])
    ->register();
```

Filament recalculates the badges for each viewer. A viewer who can't view a resource's list doesn't receive its changes. You may pass a resource slug instead of its class.

Each resource needs a model, not a [data source](../resources/data-sources), and follows the [live list](../tables/overview#refreshing-live-lists) requirements, including a direct relationship to the tenant on tenant panels.

## Sorting navigation items

To move a page in the navigation, use `navigationSort()`. Items sort from the lowest number, and pages without a sort count as `-1`:

```php
use Filament\Page;

Page::make('settings')
    ->navigationSort(2);
```

## Grouping navigation items

To put pages under a label in the navigation, use `navigationGroup()`:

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

Items without a group come first. Groups follow the order of their first item, unless you [order them](#ordering-navigation-groups). Filament omits empty groups.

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

Groups you don't register come after the registered ones, in the order of their first item.

#### Collapsing navigation groups

Users can collapse sidebar groups by default. To start a group collapsed, use `collapsed()`. To keep a group open, use `collapsible(false)`:

```php
use Filament\Navigation\NavigationGroup;
use Filament\Panel;

Panel::make('admin')
    ->navigationGroups([
        NavigationGroup::make('Shop')
            ->collapsible(false),
        NavigationGroup::make('Settings')
            ->collapsed(),
    ])
    ->register();
```

Filament remembers group choices in the browser for each panel. In the expanded sidebar and mobile drawer, the group containing the current page stays open.

<DynamicSetting language="php" methods="collapsed() collapsible()" expressions="none" />

To keep groups open by default, use `collapsibleNavigationGroups(false)`:

```php
use Filament\Panel;

Panel::make('admin')
    ->collapsibleNavigationGroups(false)
    ->register();
```

`collapsed()` also sets `collapsible()` to the same value. Call `collapsible(null)` to inherit the panel setting again.

<DynamicSetting language="php" methods="collapsibleNavigationGroups()" expressions="none" />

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

To control which groups users can collapse and which start collapsed, implement `Filament\Contracts\Collapsible` on the enum and define `isCollapsible(): bool` and `isCollapsed(): bool`.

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

## Collapsing the sidebar on desktop

To let users collapse the sidebar to icons, use `sidebarCollapsibleOnDesktop()`. Filament remembers the choice in the browser for each panel:

```php
use Filament\Panel;

Panel::make('admin')
    ->sidebarCollapsibleOnDesktop()
    ->register();
```

The collapsed sidebar shows each item's icon, or its initials if it has no icon. If you set an [icon on a group](#customizing-navigation-groups), the group icon opens a dropdown of its items instead. Item icons appear in the dropdown rather than the expanded group.

To let users hide the entire sidebar instead, use `sidebarFullyCollapsibleOnDesktop()`:

```php
use Filament\Panel;

Panel::make('admin')
    ->sidebarFullyCollapsibleOnDesktop()
    ->register();
```

If both options are enabled, the icons remain visible. You may change the sidebar widths in your [theme](../../../ui/docs/08-themes.md#setting-density-shape-and-elevation).

<DynamicSetting language="php" methods="sidebarCollapsibleOnDesktop() sidebarFullyCollapsibleOnDesktop()" expressions="none" />

## Using top navigation

To display navigation in the topbar instead of the sidebar on desktop, use `topNavigation()`. Each group opens as a dropdown:

```php
use Filament\Panel;

Panel::make('app')
    ->topNavigation()
    ->register();
```

<DynamicSetting language="php" methods="topNavigation()" expressions="none" />

## Setting the sub-navigation position

[Resource record pages](../resources/overview#resource-sub-navigation) show their sub-navigation at the start of the page by default. To change the position for every page in the panel, use `subNavigationPosition()`. Use `SubNavigationPosition::End`, or `SubNavigationPosition::Top` to show it as tabs above the content:

```php
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Panel;

Panel::make('admin')
    ->subNavigationPosition(SubNavigationPosition::End)
    ->register();
```

<DynamicSetting language="php" methods="subNavigationPosition()" expressions="none" />

## Registering custom navigation items

Use `navigationItems()` to add relative, HTTP(S), `mailto:` or `tel:` links alongside your pages. Custom links open in the browser and come before pages with the same sort:

```php
use App\Models\User;
use Filament\Heroicon;
use Filament\Navigation\NavigationItem;
use Filament\Panel;

Panel::make('admin')
    ->navigationItems([
        NavigationItem::make('Help')
            ->url('https://example.org/help', shouldOpenInNewTab: true)
            ->icon(Heroicon::OutlinedQuestionMarkCircle)
            ->group('Support')
            ->sort(2)
            ->badge('New', 'success')
            ->badgeTooltip('Updated help center')
            ->visible(static fn (User $user): bool => $user->can('view-help'))
            ->extraAttributes(['data-track' => 'help']),
    ])
    ->register();
```

Use `hidden()` to hide a link even when `visible()` returns `true`. Use `openUrlInNewTab(false)` to open the link in the current tab again.

Calling `badge()` again replaces the badge and resets its color. Pass `null` to remove the badge. The color and `badgeTooltip()` callbacks can request the resolved text as `string $badge`.

<DynamicSetting language="php" methods="label() url() openUrlInNewTab() icon() activeIcon() group() sort() badge() badgeTooltip() visible() hidden() extraAttributes()" expressions="none" />

### Highlighting a custom navigation item

Use `activeWhen()` to mark a custom link as current. If the link points to a restricted page, set `visible()` separately to hide it from users who can't open that page:

```php
use Filament\Navigation\NavigationItem;
use Illuminate\Http\Request;

NavigationItem::make('Reports')
    ->url('/admin/reports')
    ->activeWhen(static fn (Request $request): bool => $request->is('admin/reports', 'admin/reports/*'));
```

## Nesting navigation items

Use `navigationParentItem()` to place a page under another item in the same group. You may use the parent's label, page slug, page class or custom `key()`:

```php
use Filament\Navigation\NavigationItem;
use Filament\Page;
use Filament\Panel;

Panel::make('admin')
    ->navigationItems([
        NavigationItem::make('Sales')
            ->key('sales'),
        NavigationItem::make('Export')
            ->parentItem('sales')
            ->url('/export'),
    ])
    ->pages([
        Page::make('orders')
            ->navigationParentItem('sales'),
    ])
    ->register();
```

You can also pass an array of `NavigationItem` objects to `childItems()` on a parent. Filament sorts both sets of children together and supports one level of nesting.

Opening a child highlights its parent. A parent without a URL opens its children. If the parent is missing or hidden, Filament omits its children from the navigation.

<DynamicSetting language="php" methods="navigationParentItem() parentItem() key()" expressions="none" />

## Disabling page navigation items

Use `registerNavigation(false)` to leave a page out of the navigation. **Hiding a link doesn't restrict access to the page.**

```php
use Filament\Page;

Page::make('audit-log')
    ->registerNavigation(false);
```

On a page class, you may override `shouldRegisterNavigation()` instead.

<DynamicSetting language="php" methods="registerNavigation()" expressions="none" />

## Authorizing access to a page

Use `authorizeAccess()` to restrict a page to users who have permission to open it. Filament checks access before showing the generated navigation item and on every page request, component call and form submission:

```php
use App\Models\User;
use Filament\Page;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

Page::make('reports')
    ->authorizeAccess(static fn (User $user): Response => Gate::forUser($user)->inspect('view-reports'));
```

Pass `Response::denyAsNotFound()` to return a 404, or `null` to remove the page restriction. [Panel access](overview#protecting-a-panel) still applies.

On a page class, you may override `getAccessAuthorizationResponse(): Response`. Use `canAccess()` to check whether the response allows access.

<DynamicSetting language="php" methods="authorizeAccess()" expressions="none" />
