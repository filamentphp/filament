---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Create one with `NewPage()`, passing its slug, and add it to a panel with [`WithPages()`](overview#adding-pages):

```go
import "github.com/filamentphp/filament-go"

func Settings() *filament.Page {
	return filament.NewPage("settings")
}
```

Keep each page in its own file in your panel's `pages` package, such as `filament/admin/pages/settings.go`, with a function named after the page that returns it.

## Setting the title

A page's title is its slug until you set one using the `WithTitle()` method. It's shown at the top of the page and in the panel's navigation:

```go
import "github.com/filamentphp/filament-go"

filament.NewPage("settings").
	WithTitle("Site settings")
```

## Adding content

You may set the components that make up the page's content using the `WithSchema()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewPage("dashboard").
	WithTitle("Dashboard").
	WithSchema(
		filament.NewSection("Welcome").
			WithDescription("Everything you need to run the site.").
			WithSchema(filament.NewText("Choose a page from the navigation to get started.")),
	)
```

A page can hold any [schema components](../schemas/overview), including [forms](../forms/overview):

```go
import "github.com/filamentphp/filament-go"

filament.NewPage("settings").WithSchema(
	filament.NewText("These settings apply to the whole site."),
	filament.NewForm("settings").WithSchema(filament.NewTextInput("site_name")),
)
```

The page itself is the root of its schema: it has no key and no methods, and the keys of the components inside it start from it.
