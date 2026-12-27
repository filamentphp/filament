---
title: Quickstart
---

## Introduction

This guide builds a settings page with a form that loads the site's name and support email, validates changes and saves them. It assumes you've [installed Filament](installation) and that your application already lets users sign in.

## Building the settings page

Replace the panel in `filament/panel.go` with one that has a settings page:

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

The form loads and saves a typed struct. Keep the settings in package `app/settings`, with functions that load and save them:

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

Then create the page in `filament/pages/settings.go`:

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
		Content([]filament.Component{
			forms.NewForm("settings").
				FillUsing(func(ctx *filament.Context) (settings.Settings, error) {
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

The `auth.Authenticate` middleware requires users to sign in. The panel's pages replace its default dashboard. The form's `FillUsing()` loads the saved settings, and `SubmitUsing()` saves the validated values. Each field's name matches the `json` name of a field in `Settings`, and the optional support email is a pointer because an empty text input submits `null`.

> [!WARNING]
> Every signed-in user can change these settings. To limit them to administrators, [check the user's permissions](../security/authorizing-users).

The cache keeps this example short, but it can lose entries. Use durable storage for settings you can't afford to lose.

## Trying the form

Sign in and visit `/admin/settings`. Submit the form without a site name, and Filament shows an error under the field without saving. Enter a name and submit again. Filament saves the settings, with `null` for an empty support email, and loads them back into the form.

## Next steps

- Add more [fields](../forms/overview#adding-fields), or group them in [sections](../schemas/sections).
- Make fields follow each other's values with [expressions](../schemas/expressions).
- Load and save Laravel Go models with [persistence](../forms/persistence).
