---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Add pages to a panel with [`Pages()`](overview).

Use `Content()` to compose a page from [schema components](../schemas/overview):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewPage("dashboard").
	Content([]filament.Component{
		schemas.NewSection("Welcome").
			Description("Everything you need to run the site.").
			Schema([]filament.Component{
				schemas.NewText("Choose a page from the navigation to get started."),
			}),
	})
```

Filament renders every page with its shared `filament/Page` frontend page, so you don't need to write a React page.

To [set the layout](../schemas/overview#setting-columns), pass a `*filament.Schema` to `Content()` instead of a slice, such as `filament.NewSchema(components...).Columns(2)`.

## Defining a page in its own file

To define a page in its own file, write a function that returns it, such as `Settings()` in `filament/admin/pages/settings.go`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Settings() *filament.Page {
	return filament.NewPage("settings").
		Title("Site settings").
		Content([]filament.Component{
			schemas.NewSection("Workspace").
				Schema([]filament.Component{
					schemas.NewText("Configure your workspace."),
				}),
		})
}
```

Call the function in `Pages()`, alongside any other pages. You may chain more setters on it there:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	Pages(
		Settings().
			NavigationGroup("Settings"),
		filament.NewPage("help"),
	)
```

Registration reads the slug and content to add routes and check component keys, so keep them independent of the current request. Use [component callbacks](../forms/overview#field-callbacks) for content and visibility that depend on the request.

## Customizing the page title

The title shows in the browser tab, and is the default heading and navigation label. It defaults to the slug as a headline, so `site-settings` becomes "Site Settings". To change it, use `Title()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("settings").
	Title("Site settings")
```

## Customizing the page navigation label

To change the page's label in the navigation without changing its title, use `NavigationLabel()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("settings").
	NavigationLabel("Preferences")
```

## Customizing the page URL

The slug is the argument of `NewPage()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("site-settings")
```

## Customizing the page heading

The heading at the top of the page defaults to the title. To change it, use `Heading()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").
	Heading("Welcome back")
```

### Adding a page subheading

To add text below the heading, use `Subheading()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").
	Subheading("Here is what changed since your last visit.")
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
