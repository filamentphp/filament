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

To [set the layout](../schemas/layouts#grid-system), pass a `*filament.Schema` to `Content()` instead of a slice, such as `filament.NewSchema(components...).Columns(2)`.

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

The title shows in the browser tab, and is the default heading and [navigation label](navigation#customizing-the-page-navigation-label). It defaults to the slug as a headline, so `site-settings` becomes "Site Settings". To change it, use `Title()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("settings").
	Title("Site settings")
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
