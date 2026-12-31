---
title: Navigation
---

## Introduction

Filament adds [pages](pages) to the panel's navigation using their titles as labels. [Simple pages](pages#using-a-simple-page) are hidden by default.

By default, Filament displays a sidebar on desktop. On small screens, the menu button opens the navigation in a drawer.

## Customizing the page navigation label

To change the page's label in the navigation without changing its title, use `NavigationLabel()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("settings").
	NavigationLabel("Preferences")
```

## Customizing a navigation item's icon

To show an icon beside the page's navigation label, use `NavigationIcon()`. It accepts a Heroicon constant or any [icon name](../../../ui/docs/10-icons.md):

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").
	NavigationIcon(filament.HeroiconOutlinedHome)
```

### Switching navigation item icon when it is active

To show a different icon while the page is open, use `ActiveNavigationIcon()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").
	NavigationIcon(filament.HeroiconOutlinedHome).
	ActiveNavigationIcon(filament.HeroiconHome)
```

## Adding a badge to a navigation item

Use `NavigationBadge()` to display text or a count beside a page. Pass `0` to show zero or call `WithoutNavigationBadge()` to remove the badge:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/models"
)

filament.NewPage("orders").
	NavigationBadge(func(ctx *filament.Context) (int, error) {
		orders, err := ctx.NewQuery[models.Order]()
		if err != nil {
			return 0, err
		}

		return orders.
			WhereEq("assigned_to", auth.ID(ctx)).
			WhereEq("status", "pending").
			Count(ctx)
	}).
	NavigationBadgeColor(filament.ColorWarning).
	NavigationBadgeTooltip("Outstanding orders")
```

Filament calculates the badge when it builds the navigation. Blank text hides the badge.

<DynamicSetting language="go" methods="NavigationBadge() NavigationBadgeColor() NavigationBadgeTooltip()" expressions="none" />

### Refreshing badges when records change

Use `RealtimeNavigationBadges()` to rebuild the navigation after a committed change to a resource's model. [Observe the model](../schemas/realtime#observing-model-changes) and pass the slug of each resource whose changes affect a badge:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	RealtimeNavigationBadges("orders")
```

Filament recalculates the badges for each viewer. A viewer who can't view a resource's list doesn't receive its changes.

Each resource needs a model, not a [data source](../resources/data-sources), and follows the [live list](../tables/overview#refreshing-live-lists) requirements, including a direct relationship to the tenant on tenant panels.

## Sorting navigation items

To move a page in the navigation, use `NavigationSort()`. Items sort from the lowest number, and pages without a sort count as `-1`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("settings").
	NavigationSort(2)
```

## Grouping navigation items

To put pages under a label in the navigation, use `NavigationGroup()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	Pages(
		filament.NewPage("dashboard"),
		filament.NewPage("users").
			NavigationGroup("Settings"),
		filament.NewPage("billing").
			NavigationGroup("Settings"),
	)
```

Items without a group come first. Groups follow the order of their first item, unless you [order them](#ordering-navigation-groups). Filament omits empty groups.

### Customizing navigation groups

You may customize navigation groups by calling `NavigationGroups()` on the panel, and passing `NewNavigationGroup()` groups in order:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	NavigationGroups(
		filament.NewNavigationGroup("Shop").
			Icon(filament.HeroiconOutlinedShoppingCart),
		filament.NewNavigationGroup("Blog").
			Icon(filament.HeroiconOutlinedPencil),
		filament.NewNavigationGroup("Settings").
			Icon(filament.HeroiconOutlinedCog6Tooth),
	)
```

In this example, we pass in a custom `Icon()` for the groups. A page's `NavigationGroup()` matches a group by its label.

#### Ordering navigation groups

By using `NavigationGroups()`, you are defining a new order for the navigation groups. If you just want to reorder the groups, pass groups without an icon in the new order:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	NavigationGroups(
		filament.NewNavigationGroup("Shop"),
		filament.NewNavigationGroup("Blog"),
		filament.NewNavigationGroup("Settings"),
	)
```

Groups you don't register come after the registered ones, in the order of their first item.

## Registering custom navigation items

Use `NavigationItems()` to add relative, HTTP(S), `mailto:` or `tel:` links alongside your pages. Custom links open in the browser and come before pages with the same sort:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/models"
)

filament.NewPanel("admin").
	NavigationItems(
		filament.NewNavigationItem("Help").
			URL("https://example.org/help").
			OpenURLInNewTab(true).
			Icon(filament.HeroiconOutlinedQuestionMarkCircle).
			Group("Support").
			Sort(2).
			Badge("New").
			BadgeColor(filament.ColorSuccess).
			BadgeTooltip("Updated help center").
			Visible(func(ctx *filament.Context) (bool, error) {
				user := auth.User[models.User](ctx)
				return user != nil && user.IsAdmin, nil
			}).
			ExtraAttributes(map[string]string{"data-track": "help"}),
	)
```

Use `Hidden()` to hide a link even when `Visible()` returns `true`. Use `OpenURLInNewTab(false)` to open the link in the current tab again.

`Badge()` replaces the badge and clears its color. `BadgeColor()` and `BadgeTooltip()` callbacks may take the badge text as a second `string` argument. Use `WithoutBadge()` to remove the badge.

<DynamicSetting language="go" methods="Label() URL() OpenURLInNewTab() Icon() ActiveIcon() Group() Sort() Badge() BadgeColor() BadgeTooltip() Visible() Hidden() ExtraAttributes() MergeExtraAttributes()" expressions="none" />

### Highlighting a custom navigation item

Use `ActiveWhen()` to mark a custom link as current. If the link points to a restricted page, set `Visible()` separately to hide it from users who can't open that page:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewNavigationItem("Reports").
	URL("/admin/reports").
	ActiveWhen(func(ctx *filament.Context) (bool, error) {
		return ctx.Request().RouteIs("filament.admin.pages.reports*"), nil
	})
```

## Nesting navigation items

Use `NavigationParentItem()` to place a page under another item in the same group. You may use the parent's label, page slug or custom `Key()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	NavigationItems(
		filament.NewNavigationItem("Sales").
			Key("sales"),
		filament.NewNavigationItem("Export").
			ParentItem("sales").
			URL("/export"),
	).
	Pages(
		filament.NewPage("orders").
			NavigationParentItem("sales"),
	)
```

You can also pass `NavigationItem` objects to `ChildItems()` on a parent. Filament sorts both sets of children together and supports one level of nesting.

Opening a child highlights its parent. A parent without a URL opens its children. If the parent is missing or hidden, Filament omits its children from the navigation.

<DynamicSetting language="go" methods="NavigationParentItem() ParentItem() Key()" expressions="none" />

#### Collapsing navigation groups

Users can collapse sidebar groups by default. To start a group collapsed, use `Collapsed(true)`. To keep a group open, use `Collapsible(false)`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	NavigationGroups(
		filament.NewNavigationGroup("Shop").
			Collapsible(false),
		filament.NewNavigationGroup("Settings").
			Collapsed(true),
	)
```

Filament remembers group choices in the browser for each panel. In the expanded sidebar and mobile drawer, the group containing the current page stays open.

<DynamicSetting language="go" methods="Collapsed() Collapsible()" expressions="none" />

To keep groups open by default, use `CollapsibleNavigationGroups(false)`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	CollapsibleNavigationGroups(false)
```

`Collapsed()` also sets `Collapsible()` to the same value. Call `WithoutCollapsible()` to inherit the panel setting again.

<DynamicSetting language="go" methods="CollapsibleNavigationGroups()" expressions="none" />

## Collapsing the sidebar on desktop

To let users collapse the sidebar to icons, use `SidebarCollapsibleOnDesktop(true)`. Filament remembers the choice in the browser for each panel:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	SidebarCollapsibleOnDesktop(true)
```

The collapsed sidebar shows each item's icon, or its initials if it has no icon. If you set an [icon on a group](#customizing-navigation-groups), the group icon opens a dropdown of its items instead. Item icons appear in the dropdown rather than the expanded group.

To let users hide the entire sidebar instead, use `SidebarFullyCollapsibleOnDesktop(true)`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	SidebarFullyCollapsibleOnDesktop(true)
```

If both options are enabled, the icons remain visible. You may change the sidebar widths in your [theme](../../../ui/docs/08-themes.md#setting-density-shape-and-elevation).

<DynamicSetting language="go" methods="SidebarCollapsibleOnDesktop() SidebarFullyCollapsibleOnDesktop()" expressions="none" />

## Using top navigation

To display navigation in the topbar instead of the sidebar on desktop, use `TopNavigation(true)`. Each group opens as a dropdown:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("app").
	TopNavigation(true)
```

<DynamicSetting language="go" methods="TopNavigation()" expressions="none" />

## Setting the sub-navigation position

[Resource record pages](../resources/overview#resource-sub-navigation) show their sub-navigation at the start of the page by default. To change the position for every page in the panel, use `SubNavigationPosition()`. Use `filament.SubNavigationPositionEnd`, or `filament.SubNavigationPositionTop` to show it as tabs above the content:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	SubNavigationPosition(filament.SubNavigationPositionEnd)
```

<DynamicSetting language="go" methods="SubNavigationPosition()" expressions="none" />

## Disabling page navigation items

Use `RegisterNavigation(false)` to leave a page out of the navigation. **Hiding a link doesn't restrict access to the page.**

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("audit-log").
	RegisterNavigation(false)
```

<DynamicSetting language="go" methods="RegisterNavigation()" expressions="none" />

## Authorizing access to a page

Use `AuthorizeAccess()` to restrict a page to users who have permission to open it. Filament checks access before showing the generated navigation item and on every page request, component call and form submission:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/models"
)

filament.NewPage("reports").
	AuthorizeAccess(func(ctx *filament.Context) error {
		user := auth.User[models.User](ctx)
		return auth.Allow(user != nil && user.IsAdmin)
	})
```

Pass `auth.DenyAsNotFound()` to return a 404, or call `WithoutAuthorizeAccess()` to remove the page restriction. [Panel access](overview#protecting-a-panel) and resource access still apply.

Use `AccessAuthorization(ctx)` to get the page's own decision or `CanAccess(ctx)` to check whether it allows access. `CanAccess(ctx)` returns `false, nil` for an `*auth.Denial` and preserves other errors.

You may also use `AuthorizeAccess()` on [account pages](authentication) and [tenant pages](tenancy). Filament omits the profile action when the user can't open the profile page.

<DynamicSetting language="go" methods="AuthorizeAccess()" expressions="none" />
