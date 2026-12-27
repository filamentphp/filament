---
title: Navigation
---

## Introduction

Filament adds [pages](pages) to the panel's navigation using their titles as labels. [Simple pages](pages#using-a-simple-page) are hidden by default.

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

To put pages under a label in the navigation, use `NavigationGroup()`. Each group opens as a dropdown of its pages:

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

## Disabling page navigation items

To leave a page out of the navigation, use `RegisterNavigation(false)`. It's still served at its URL, so protect it with [middleware](overview#protecting-a-panel) if needed:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("audit-log").
	RegisterNavigation(false)
```
