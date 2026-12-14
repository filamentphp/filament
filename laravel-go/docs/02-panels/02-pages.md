---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Create one with `NewPage()`, passing its slug, and add it to a panel with [`Pages()`](overview#adding-pages):

```go
import "github.com/filamentphp/filament-laravel-go"

func Settings() *filament.Page {
	return filament.NewPage("settings")
}
```

Keep each page in its own file in your panel's `pages` package, such as `filament/admin/pages/settings.go`, with a function named after the page that returns it.

## Setting the title

A page's title is its slug until you set one using the `Title()` method. It's shown at the top of the page and in the panel's navigation:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("settings").
	Title("Site settings")
```

## Adding content

You may set the components that make up the page's content using the `Schema()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewPage("dashboard").
	Title("Dashboard").
	Schema([]filament.Component{
		schemas.NewSection("Welcome").
			Description("Everything you need to run the site.").
			Schema([]filament.Component{schemas.NewText("Choose a page from the navigation to get started.")}),
	})
```

A page can hold any [schema components](../schemas/overview), including [forms](../forms/overview):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewPage("settings").
	Schema([]filament.Component{
		schemas.NewText("These settings apply to the whole site."),
		forms.NewForm("settings").
			Schema([]filament.Component{
				forms.NewTextInput("site_name"),
			}),
	})
```

The page has no component key or methods. Component keys start from the page's schema.
