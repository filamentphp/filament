---
title: Quickstart
---

## Introduction

This guide builds a settings page: a form that loads the site's settings, lets a logged-in user change them, and saves them when the user submits. It assumes you've [installed Filament](installation) and that your app already lets users log in.

The [`laravel-go/demo`](https://github.com/filamentphp/filament/tree/5.x/laravel-go/demo) app contains a working example.

## Creating the panel

Define the panel in `filament/panel.go`, and protect it with your app's `auth.Authenticate` middleware, so only logged-in users can open it:

```go
package filament

import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/filament/pages"
)

func Panel() *filament.Panel {
	return filament.NewPanel("admin").
		Middleware(auth.Authenticate{}).
		Pages(pages.Settings())
}
```

Register the panel in `bootstrap/app.go`, as the [installation guide](installation#creating-a-panel) explains.

## Loading and saving the settings

The form loads its values from a struct, and passes the submitted values back as one. Keep the settings wherever your app keeps its data. This example keeps them in the cache, in package `app/settings`:

```go
package settings

import (
	"context"
	"time"

	"go.laravel.com/cache"
)

const cacheKey = "site.settings"

type Settings struct {
	SiteName     string  `json:"site_name"`
	SupportEmail *string `json:"support_email"`
}

func Load(ctx context.Context) (Settings, error) {
	settings, _, err := cache.Get[Settings](ctx, cacheKey)

	return settings, err
}

func Save(ctx context.Context, settings Settings) error {
	return cache.Put(ctx, cacheKey, settings, 10*365*24*time.Hour)
}
```

An empty text input submits `null`, so the optional `SupportEmail` field is a pointer.

> [!NOTE]
> Cache entries can expire or be evicted. Use durable storage for settings you cannot afford to lose.

## Building the page

Create the page in `filament/pages/settings.go`, with a [form](../forms/overview) that fills from `Load()` and submits to `Save()`:

```go
package pages

import (
	"github.com/filamentphp/filament-laravel-go"

	"app/settings"
)

func Settings() *filament.Page {
	return filament.NewPage("settings").
		Title("Settings").
		Schema([]filament.Component{
			filament.NewForm("settings").
				FillUsing(func(ctx *filament.Context) (any, error) {
					return settings.Load(ctx)
				}).
				Schema([]filament.Component{
					filament.NewTextInput("site_name").
						Required(true).
						MaxLength(255),
					filament.NewTextInput("support_email").
						Email(),
				}).
				SubmitUsing(func(ctx *filament.Context, submitted settings.Settings) error {
					return settings.Save(ctx, submitted)
				}),
		})
}
```

Each field's name is the `json` name of its value in `Settings`. Visit `/admin/settings` to see the form, filled with the current settings. When the user submits, Filament validates the values, shows any errors under their fields, and otherwise calls `Save()`.

## Next steps

- Learn what else a [form](../forms/overview) and its [fields](../forms/overview#form-fields) can do.
- Make fields follow each other's values with [expressions](../schemas/expressions).
- Check what each user may change, as [authorizing users](../security/authorizing-users) explains.
