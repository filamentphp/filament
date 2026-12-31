---
title: Tabs
---

## Introduction

You may split a schema into tabs to show one group of components at a time:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;

Tabs::make('Settings')
    ->tabs([
        Tab::make('Profile')
            ->schema([
                TextInput::make('name'),
            ]),
        Tab::make('Billing')
            ->schema([
                TextInput::make('billing_email')
                    ->email(),
            ]),
    ]);
```

Switching tabs keeps field values and validation messages. Filament opens the tab containing the first error it reveals. Disabling the fields in a tab leaves its header usable.

Filament uses the group's label to name the tab list for screen readers. Use `hiddenLabel()` on an individual tab to hide its label visually.

Filament derives keys from fixed plain-text labels, such as `billing::tab` for `Billing`. Set a unique `key()` when Filament can't derive one or when keys repeat within a group.

<DynamicSetting language="php" methods="tabs()" expressions="none" />

<DynamicSetting language="php" methods="label() hiddenLabel()" expressions="browser" />

Use tabs for panels on the same page. Use links for navigation to other pages and list tabs for filtering records.

## Navigating tabs using the keyboard

Use the arrow keys to move between tabs, then Enter or Space to open one. Home and End move to the first and last tabs. To open a tab as soon as it receives focus, use `activateTabOnFocus()`:

```php
use Filament\Schemas\Components\Tabs;

Tabs::make('Settings')
    ->activateTabOnFocus();
```

<DynamicSetting language="php" methods="activateTabOnFocus()" expressions="browser" />

## Setting the default active tab

The first tab opens by default. Pass the position of another tab to `activeTab()`, counting from 1:

```php
use Filament\Schemas\Components\Tabs;

Tabs::make('Settings')
    ->activeTab(2);
```

<DynamicSetting language="php" methods="activeTab()" expressions="browser" />

## Setting a tab icon

Use `icon()` to put an icon before the label. To put it after the label instead, use `iconPosition()`:

```php
use Filament\Heroicon;
use Filament\IconPosition;
use Filament\Schemas\Components\Tabs\Tab;

Tab::make('Billing')
    ->icon(Heroicon::CreditCard)
    ->iconPosition(IconPosition::After);
```

<DynamicSetting language="php" methods="icon() iconPosition()" expressions="browser" />

## Setting a tab badge

Use `badge()` to show text or a number beside the label. The badge uses the primary color by default:

```php
use Filament\Schemas\Components\Tabs\Tab;

Tab::make('Invoices')
    ->badge(3)
    ->badgeColor('warning')
    ->badgeTooltip('Overdue invoices');
```

Use `badgeIcon()` and `badgeIconPosition()` to add an icon to the badge. The badge's color, icon, icon position and tooltip callbacks can request the resolved value as `?string $badge`.

<DynamicSetting language="php" methods="badge() badgeColor() badgeIcon() badgeIconPosition() badgeTooltip()" expressions="browser" />

### Lazy loading tab badges

Use `lazyLoadedBadge()` to calculate a badge in a separate request when the tab bar enters the viewport. Put the expensive work inside the callback:

```php
use App\Models\Project;
use Filament\Context;
use Filament\Schemas\Components\Tabs\Tab;

Tab::make('Projects')
    ->badge(static fn (Context $context): int => $context->newQuery(Project::class)
        ->where('needs_call', true)
        ->count())
    ->lazyLoadedBadge();
```

<DynamicSetting language="php" methods="lazyLoadedBadge()" expressions="none" />

## Lazy loading tab content

Pass a `Schema` with `lazyLoaded()` to defer a tab's content until it opens and comes into view. Fields still participate in validation and submission before the tab opens:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schema;
use Filament\Schemas\Components\Tabs\Tab;

Tab::make('Billing')
    ->schema(
        Schema::make()
            ->components([
                TextInput::make('billing_email')
                    ->required(),
            ])
            ->lazyLoaded(),
    );
```

Forms using `submitDirectly()` don't support [lazy loading](overview#lazy-loading-a-child-schema).

## Using grid columns within a tab

Use `columns()` on the tab to arrange its content in a [grid](layouts):

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs\Tab;

Tab::make('Profile')
    ->schema([
        TextInput::make('first_name'),
        TextInput::make('last_name'),
    ])
    ->columns(2);
```

## Disabling scrollable tabs

Horizontal tabs scroll when they don't fit. Use `scrollable(false)` to move the extra tabs into a menu and keep the selected tab visible:

```php
use Filament\Schemas\Components\Tabs;

Tabs::make('Settings')
    ->scrollable(false);
```

<DynamicSetting language="php" methods="scrollable()" expressions="browser" />

Use Tab to reach the **More tabs** menu. The arrow keys move between the tabs outside the menu.

## Using vertical tabs

Use `vertical()` to place the tabs beside the content:

```php
use Filament\Schemas\Components\Tabs;

Tabs::make('Settings')
    ->vertical();
```

<DynamicSetting language="php" methods="vertical()" expressions="browser" />

## Removing the styled container

Use `contained(false)` to remove the card around the tabs:

```php
use Filament\Schemas\Components\Tabs;

Tabs::make('Settings')
    ->contained(false);
```

<DynamicSetting language="php" methods="contained()" expressions="browser" />

## Persisting the current tab in the browser

Use `persistTab()` with a unique `id()` to remember the selected tab in local storage:

```php
use Filament\Schemas\Components\Tabs;

Tabs::make('Settings')
    ->id('account-settings')
    ->persistTab();
```

<DynamicSetting language="php" methods="persistTab()" expressions="browser" />

## Persisting the current tab in the URL's query string

Use `persistTabInQueryString()` to store the selected tab's key in the `tab` query parameter. Pass a different parameter name if the page has more than one group:

```php
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;

Tabs::make('Settings')
    ->tabs([
        Tab::make('Profile')
            ->key('profile'),
        Tab::make('Billing')
            ->key('billing'),
    ])
    ->persistTabInQueryString('settings');
```

Opening `?settings=billing` selects Billing even if the browser remembers a different tab. Pass `null` to disable query string persistence.

Use `persistTabInQueryString('settings', history: true)` to let users move between tabs with the browser's Back and Forward buttons.

<DynamicSetting language="php" methods="persistTabInQueryString()" expressions="browser" />
