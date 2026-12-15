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

You do not need to create a React page for each Go page. Filament renders the content using its shared `filament/Page` frontend page.

`Content()` accepts a `[]filament.Component`, which uses the default one-column layout, or a `*filament.Schema`, such as `filament.NewSchema([]filament.Component{...}).Columns(2)`. See [configuring the layout](../schemas/overview#setting-columns).

## Defining a page in its own file

Define a page in its own file with a function that returns it, such as `Settings()` in `filament/admin/pages/settings.go`:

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

Call the function in `Pages()`, and chain any setters the panel needs:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	Pages(
		Settings().
			NavigationGroup("Settings"),
		filament.NewPage("help"),
	)
```

Keep the slug stable and the content independent of the current request: registration resolves it to check component keys, before rendering a page. Use [component callbacks](../forms/overview#field-callbacks) for request-dependent content and visibility.

## Customizing the page title

By default, the title is the slug as a headline: `site-settings` becomes "Site Settings". Use `Title()` to change it:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("settings").
	Title("Site settings")
```

The title is shown in the browser tab, and is the default heading and navigation label.

## Customizing the page navigation label

Use `NavigationLabel()` to change the page's label in the navigation without changing its title:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("settings").
	NavigationLabel("Preferences")
```

## Customizing the page URL

The slug is the argument of `NewPage()`. Pass the URL segment you want:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("site-settings")
```

## Customizing the page heading

The heading at the top of the page is the title by default. Use `Heading()` to change it:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").
	Heading("Welcome back")
```

### Adding a page subheading

Use `Subheading()` to add text below the heading:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").
	Subheading("Here is what changed since your last visit.")
```

## Customizing a navigation item's icon

Use `NavigationIcon()` to show an icon beside the page's navigation label. It accepts a Heroicon constant or any [icon name](../../../ui/docs/10-icons.md):

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").
	NavigationIcon(filament.HeroiconOutlinedHome)
```

### Switching navigation item icon when it is active

Use `ActiveNavigationIcon()` to show a different icon while the page is open:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").
	NavigationIcon(filament.HeroiconOutlinedHome).
	ActiveNavigationIcon(filament.HeroiconHome)
```

## Sorting navigation items

Navigation items follow the order of `Pages()`. Use `NavigationSort()` to move a page. Items sort from the lowest number, and pages without a sort count as `-1`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("settings").
	NavigationSort(2)
```

## Grouping navigation items

Use `NavigationGroup()` to put pages under a label in the navigation. Each group opens as a dropdown of its pages:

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

In this example, we pass in a custom `Icon()` for the groups. A page's `NavigationGroup()` matches a group by its label. Each `NavigationGroups()` call adds its groups after those of earlier calls.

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

Use `RegisterNavigation(false)` to leave a page out of the navigation. It's still served at its URL, so protect it with [middleware](overview#protecting-a-panel) if needed:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("audit-log").
	RegisterNavigation(false)
```
