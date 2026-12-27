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

Pages without a group come first. Groups follow the order of their first page, unless you [order them](#ordering-navigation-groups).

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

Groups you don't register come after the registered ones, in the order of their first page.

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

## Disabling page navigation items

To leave a page out of the navigation, use `RegisterNavigation(false)`. It's still served at its URL, so protect it with [middleware](overview#protecting-a-panel) if needed:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("audit-log").
	RegisterNavigation(false)
```
