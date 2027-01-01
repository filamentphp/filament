---
title: User menu
---

## Introduction

The user menu shows the signed-in user's name and avatar in the topbar. It holds a link to their [profile](authentication#enabling-a-profile-page), the [theme switcher](themes#dark-mode) and, when the panel has [sign-in](authentication), the sign-out action.

Each menu item is an [action](../actions/overview). To add items, pass actions to `userMenuItems()`:

```php
use Filament\Actions\Action;
use Filament\Heroicon;
use Filament\Panel;

Panel::make('app')
    ->userMenuItems([
        Action::make('settings')
            ->url('/app/settings')
            ->icon(Heroicon::Cog6Tooth),
    ])
    ->register();
```

Menu items are links, so each action needs a `url()` and no modal.

## Grouping user menu items

To separate items into groups with a divider between them, pass an array of arrays:

```php
use Filament\Actions\Action;
use Filament\Heroicon;
use Filament\Panel;

Panel::make('app')
    ->userMenuItems([
        [
            Action::make('settings')
                ->url('/app/settings')
                ->icon(Heroicon::Cog6Tooth),
            Action::make('billing')
                ->url('/app/billing')
                ->icon(Heroicon::Banknotes),
        ],
        [
            Action::make('documentation')
                ->url('https://filamentphp.com/docs')
                ->icon(Heroicon::BookOpen),
        ],
    ])
    ->register();
```

Calling `userMenuItems()` again adds items to the last group, or adds new groups when you pass arrays.

## Sorting user menu items

Items appear in the order you register them. Use `sort()` to move an item. The profile link always comes first and the sign-out action last. An item with a negative sort appears before the others:

```php
use Filament\Actions\Action;
use Filament\Panel;

Panel::make('app')
    ->userMenuItems([
        Action::make('status')
            ->url('/app/status')
            ->sort(-2),
    ])
    ->register();
```

## Customizing the profile link

To customize the link to the user's profile, register an item with the `profile` key and pass a function that receives the `$action`:

```php
use Filament\Actions\Action;
use Filament\Panel;

Panel::make('app')
    ->profile()
    ->userMenuItems([
        'profile' => static fn (Action $action): Action => $action->label('My account'),
    ])
    ->register();
```

The profile link appears only when the user can access the [profile page](authentication#enabling-a-profile-page), and not on that page itself.

## Customizing the logout link

To customize the sign-out action, register an item with the `logout` key and pass a function that receives the `$action`:

```php
use Filament\Actions\Action;
use Filament\Panel;

Panel::make('app')
    ->login()
    ->canAccessPanel(true)
    ->userMenuItems([
        'logout' => static fn (Action $action): Action => $action->label('Log out'),
    ])
    ->register();
```

The sign-out action is added to the last group. To place it yourself, register the `logout` key in another group. Keep its default URL and POST method to sign out through the panel.

## Conditionally hiding user menu items

You may hide an item with `visible()` or `hidden()`. Hiding an item only removes it from the menu, so the page it links to still needs its own [access checks](navigation#authorizing-access-to-a-page):

```php
use App\Models\User;
use Filament\Actions\Action;
use Illuminate\Container\Attributes\CurrentUser;

Action::make('payments')
    ->url('/app/payments')
    ->visible(static fn (#[CurrentUser] User $user): bool => $user->can('view-payments'));
```

## Sending a `POST` HTTP request from a user menu item

To send a `POST` request when the user chooses an item, use `postToUrl()`:

```php
use Filament\Actions\Action;

Action::make('lockSession')
    ->url('/lock-session')
    ->postToUrl();
```

## Setting the user's name and avatar

The menu shows the user's `name` and the image at their `avatar_url`, or their initials without one. Implement these contracts on your user model to choose the plain-text name or image URL:

```php
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasName;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable implements HasName, HasAvatar
{
    public function getFilamentName(): string
    {
        return $this->getAttribute('display_name');
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->getAttribute('photo_url');
    }
}
```

## Moving the user menu to the sidebar

To show the user menu at the foot of the sidebar, pass a `position` to `userMenu()`:

```php
use Filament\Panel;
use Filament\UserMenuPosition;

Panel::make('app')
    ->userMenu(position: UserMenuPosition::Sidebar)
    ->register();
```

When the panel shows no sidebar, such as with [top navigation](navigation#using-top-navigation), the menu stays in the topbar.

## Disabling the user menu

To remove the user menu, pass `false` to `userMenu()`:

```php
use Filament\Panel;

Panel::make('app')
    ->userMenu(false)
    ->register();
```

<DynamicSetting language="php" methods="userMenu()" expressions="none" />
