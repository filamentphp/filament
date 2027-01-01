---
title: User menu
---

## Introduction

The user menu shows the signed-in user's name and avatar in the topbar. It holds a link to their [profile](authentication#enabling-a-profile-page), the [theme switcher](themes#dark-mode) and, when the panel has [sign-in](authentication), the sign-out action. Panels show it once they know their user type, through `Login[User]()` or `CanAccessPanel[User]()`.

Each menu item is an [action](../actions/overview). To add items, pass actions to `UserMenuItems()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"

	"app/models"
)

filament.NewPanel("app").
	Login[models.User]().
	CanAccessPanel(true).
	UserMenuItems(
		actions.NewAction("settings").
			URL("/app/settings").
			Icon(filament.HeroiconCog6Tooth),
	)
```

Menu items are links, so each action needs a `URL()` and no modal.

## Grouping user menu items

To separate items into groups with a divider between them, pass slices of actions:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewPanel("app").
	UserMenuItems(
		[]*actions.Action{
			actions.NewAction("settings").
				URL("/app/settings").
				Icon(filament.HeroiconCog6Tooth),
			actions.NewAction("billing").
				URL("/app/billing").
				Icon(filament.HeroiconBanknotes),
		},
		[]*actions.Action{
			actions.NewAction("documentation").
				URL("https://filamentphp.com/docs").
				Icon(filament.HeroiconBookOpen),
		},
	)
```

Calling `UserMenuItems()` again adds actions to the last group, or adds new groups when you pass slices.

## Sorting user menu items

Items appear in the order you register them. Use `Sort()` to move an item. The profile link always comes first and the sign-out action last. An item with a negative sort appears before the others:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewPanel("app").
	UserMenuItems(
		actions.NewAction("status").
			URL("/app/status").
			Sort(-2),
	)
```

## Customizing the profile link

To customize the link to the user's profile, pass `filament.ProfileAction()` to `UserMenuItems()` and configure it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Profile().
	UserMenuItems(
		filament.ProfileAction().
			Label("My account"),
	)
```

The profile link appears only when the user can access the [profile page](authentication#enabling-a-profile-page), and not on that page itself.

## Customizing the logout link

To customize the sign-out action, pass `filament.LogoutAction()` to `UserMenuItems()` and configure it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	Login[models.User]().
	CanAccessPanel(true).
	UserMenuItems(
		filament.LogoutAction().
			Label("Log out"),
	)
```

The sign-out action is added to the last group. To place it yourself, pass it in another group. Keep its default URL and POST method to sign out through the panel.

## Conditionally hiding user menu items

You may hide an item with `Visible()` or `Hidden()`. Hiding an item only removes it from the menu, so the page it links to still needs its own [access checks](navigation#authorizing-access-to-a-page):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

actions.NewAction("payments").
	URL("/app/payments").
	Visible(func(ctx *filament.Context) (bool, error) {
		return auth.User[models.User](ctx).IsAdmin, nil
	})
```

## Sending a `POST` HTTP request from a user menu item

To send a `POST` request when the user chooses an item, use `PostToURL(true)`:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("lockSession").
	URL("/lock-session").
	PostToURL(true)
```

## Setting the user's name and avatar

The menu shows the user's `name` column and the image in their `avatar_url` column. Without an image, it shows their initials.

To choose the name, implement `filament.HasName` on your user model:

```go
import "github.com/filamentphp/filament-laravel-go"

type User struct {
	ID        int64
	FirstName string
	LastName  string
}

var _ filament.HasName = (*User)(nil)

func (u *User) GetFilamentName() string { return u.FirstName + " " + u.LastName }
```

To choose the avatar, implement `filament.HasAvatar`. Return an empty string to show the initials:

```go
import "github.com/filamentphp/filament-laravel-go"

type User struct {
	ID         int64
	AvatarPath string
}

var _ filament.HasAvatar = (*User)(nil)

func (u *User) GetFilamentAvatarURL() string {
	if u.AvatarPath == "" {
		return ""
	}

	return "/storage/" + u.AvatarPath
}
```

## Moving the user menu to the sidebar

To show the user menu at the foot of the sidebar, use `UserMenuPosition()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("app").
	UserMenuPosition(filament.UserMenuPositionSidebar)
```

When the panel shows no sidebar, such as with [top navigation](navigation#using-top-navigation), the menu stays in the topbar.

<DynamicSetting language="go" methods="UserMenuPosition()" expressions="none" />

## Disabling the user menu

To remove the user menu, pass `false` to `UserMenu()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("app").
	UserMenu(false)
```

<DynamicSetting language="go" methods="UserMenu()" expressions="none" />
