---
title: User menu
---

## Introduction

The user menu shows the signed-in user's name and avatar in the topbar. It holds a link to their [profile](authentication#enabling-a-profile-page), the [theme switcher](themes#dark-mode) and, when the panel has [sign-in](authentication), the sign-out action. Panels show it once they know their user type, through `login::<User>()` or `can_access_panel::<User>()`.

Each menu item is an [action](../actions/overview). To add items, pass actions to `user_menu_items()`:

```rust
use filament::actions::Action;
use filament::{Heroicon, Panel};

use crate::models::User;

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .user_menu_items([
        Action::new("settings")
            .url("/app/settings")
            .icon(Heroicon::Cog6Tooth),
    ])
```

Menu items are links, so each action needs a `url()` and no modal. Filament checks this when the application starts.

## Grouping user menu items

To separate items into groups with a divider between them, pass a list of groups:

```rust
use filament::actions::Action;
use filament::{Heroicon, Panel};

use crate::models::User;

fn menu(panel: Panel<User>) -> Panel<User> {
    panel.user_menu_items([
        vec![
            Action::new("settings")
                .url("/app/settings")
                .icon(Heroicon::Cog6Tooth),
            Action::new("billing")
                .url("/app/billing")
                .icon(Heroicon::Banknotes),
        ],
        vec![
            Action::new("documentation")
                .url("https://filamentphp.com/docs")
                .icon(Heroicon::BookOpen),
        ],
    ])
}
```

Calling `user_menu_items()` again adds items to the last group, or adds new groups when you pass a list of groups.

## Sorting user menu items

Items appear in the order you register them. Use `sort()` to move an item. The profile link always comes first and the sign-out action last. An item with a negative sort appears before the others:

```rust
use filament::actions::Action;
use filament::Panel;

use crate::models::User;

fn menu(panel: Panel<User>) -> Panel<User> {
    panel.user_menu_items([
        Action::new("status")
            .url("/app/status")
            .sort(-2),
    ])
}
```

## Customizing the profile link

To customize the link to the user's profile, add `Action::profile()` to the menu and change it:

```rust
use filament::actions::Action;
use filament::Panel;

use crate::models::User;

fn menu(panel: Panel<User>) -> Panel<User> {
    panel
        .profile((User::name, User::email))
        .user_menu_items([
            Action::profile()
                .label("My account"),
        ])
}
```

The profile link appears only when the user can access the [profile page](authentication#enabling-a-profile-page), and not on that page itself.

## Customizing the logout link

To customize the sign-out action, add `Action::logout()` to the menu and change it:

```rust
use filament::actions::Action;
use filament::Panel;

use crate::models::User;

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .user_menu_items([
        Action::logout()
            .label("Log out"),
    ])
```

The sign-out action is added to the last group. To place it yourself, add `Action::logout()` to another group. Keep its default URL and POST method to sign out through the panel.

## Conditionally hiding user menu items

You may hide an item with `visible()` or `hidden()`. Hiding an item only removes it from the menu, so the page it links to still needs its own [access checks](navigation#authorizing-access-to-a-page):

```rust
use filament::actions::Action;
use filament::Context;
use laravel::OrAbort;

use crate::models::User;

Action::new("payments")
    .url("/app/payments")
    .visible(|context: Context| async move {
        Ok(context.request().user::<User>().await?.or_abort(401)?.can_view_orders)
    })
```

## Sending a `POST` HTTP request from a user menu item

To send a `POST` request when the user chooses an item, use `post_to_url(true)`:

```rust
use filament::actions::Action;

Action::new("lockSession")
    .url("/lock-session")
    .post_to_url(true)
```

## Setting the user's name and avatar

When the panel has a [profile page](authentication#enabling-a-profile-page) or [registration](authentication#enabling-registration), the menu shows the user model's `name`, or its `email` when the name is empty, and the image at its `avatar_url`. Without them, it shows the user's ID. Without an image, the menu shows the user's initials.

To choose the plain-text name or image URL, pass a callback that receives the user to `user_name_using()` or `user_avatar_url_using()`:

```rust
use filament::Panel;

use crate::models::User;

fn menu(panel: Panel<User>) -> Panel<User> {
    panel
        .user_name_using(|user: &User| format!("{} ({})", user.name, user.email))
        .user_avatar_url_using(|user: &User| Some(format!("/avatars/{}.png", user.id)))
}
```

Return `None` from `user_avatar_url_using()` to show the user's initials.

## Moving the user menu to the sidebar

To show the user menu at the foot of the sidebar, pass `UserMenuPosition::Sidebar` to `user_menu_position()`:

```rust
use filament::{Panel, UserMenuPosition};

use crate::models::User;

fn menu(panel: Panel<User>) -> Panel<User> {
    panel.user_menu_position(UserMenuPosition::Sidebar)
}
```

When the panel shows no sidebar, such as with [top navigation](navigation#using-top-navigation), the menu stays in the topbar.

## Disabling the user menu

To remove the user menu, pass `false` to `user_menu()`:

```rust
use filament::Panel;

use crate::models::User;

fn menu(panel: Panel<User>) -> Panel<User> {
    panel.user_menu(false)
}
```

<DynamicSetting language="rust" methods="user_menu() user_menu_position()" expressions="server" />
