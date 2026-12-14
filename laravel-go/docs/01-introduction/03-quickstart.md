---
title: Quickstart
---

## Introduction

This guide builds a settings page: a form that loads the site's settings, lets a logged-in user change them, and saves them when the user submits. It assumes you've [installed Filament](installation) and that your app already lets users log in.

## Creating the panel

Update the panel in `filament/panel.go`. `Pages()` replaces the default dashboard with the settings page you'll build below. `auth.Authenticate` requires users to sign in.

> [!WARNING]
> This example lets every signed-in user change the same site settings. If only administrators should have access, [check their permissions](../security/authorizing-users) before using it in your application.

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

Keep the panel registration in `bootstrap/app.go` from the [installation guide](installation#creating-a-panel).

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
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/settings"
)

func Settings() *filament.Page {
	return filament.NewPage("settings").
		Title("Settings").
		Schema([]filament.Component{
			forms.NewForm("settings").
				FillUsing(func(ctx *filament.Context) (any, error) {
					return settings.Load(ctx)
				}).
				Schema([]filament.Component{
					forms.NewTextInput("site_name").
						Required(true).
						MaxLength(255),
					forms.NewTextInput("support_email").
						Email(),
				}).
				SubmitUsing(func(ctx *filament.Context, submitted settings.Settings) error {
					return settings.Save(ctx, submitted)
				}),
		})
}
```

Each field's name is the `json` name of its value in `Settings`. Sign in and visit `/admin/settings`. Try submitting without a site name. Filament shows the error under the field and skips `Save()`. Enter a name and submit again. Filament calls `Save()` with the validated settings, then calls `Load()` again to show the saved values.

## Next steps

- Learn what else a [form](../forms/overview) and its [fields](../forms/overview#adding-fields) can do.
- Make fields follow each other's values with [expressions](../schemas/expressions).
- Check what each user may change, as [authorizing users](../security/authorizing-users) explains.
