---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Create one with `NewPage()`, passing its slug, and add it to a panel with [`Pages()`](overview#adding-pages):

```go
import "github.com/filamentphp/filament-laravel-go"

func Settings() *filamentlaravel.Page {
	return filamentlaravel.NewPage("settings")
}
```

Keep each page in its own file in your panel's `pages` package, such as `filament/admin/pages/settings.go`, with a function named after the page that returns it.

## Setting the title

A page's title is its slug until you set one using the `Title()` method. It's shown at the top of the page and in the panel's navigation:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewPage("settings").
	Title("Site settings")
```

## Adding content

You may set the components that make up the page's content using the `Schema()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewPage("dashboard").
	Title("Dashboard").
	Schema([]filamentlaravel.Component{
		filamentlaravel.NewSection("Welcome").
			Description("Everything you need to run the site.").
			Schema([]filamentlaravel.Component{filamentlaravel.NewText("Choose a page from the navigation to get started.")}),
	})
```

A page can hold any [schema components](../schemas/overview), including [forms](../forms/overview):

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewPage("settings").Schema([]filamentlaravel.Component{
	filamentlaravel.NewText("These settings apply to the whole site."),
	filamentlaravel.NewForm("settings").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("site_name")}),
})
```

The page itself is the root of its schema: it has no key and no methods, and the keys of the components inside it start from it.
