---
title: Plugins
---

## Introduction

A plugin bundles a Go module's resources, pages and components for the panels that use it. Installing the module doesn't enable the plugin anywhere. You add it to each panel that should use it, and configure it separately in each.

A module may also offer its components on their own, such as a [custom field](../forms/custom-fields#shipping-a-custom-field-in-a-package), which you use directly in your schemas without a plugin.

## Creating a plugin type

A plugin type implements `filament.Plugin`. Its `Register()` method configures the panel when you add the plugin, such as registering [resources](../resources/overview) and [pages](pages). The type identifies the plugin, so declare it in your module. Add a `New()` function that returns the plugin, so apps can configure it fluently:

```go
package billing

import "github.com/filamentphp/filament-laravel-go"

type Plugin struct{}

var _ filament.Plugin = (*Plugin)(nil)

func New() *Plugin {
	return &Plugin{}
}

func (p *Plugin) Register(panel *filament.Panel) {
	panel.
		Resources(Invoices()).
		Pages(Revenue())
}
```

Registering a plugin keeps the panel's own resources and pages. Inside `Register()`, `Pages()` sets the plugin's pages, and the panel's own `Pages()` call doesn't remove them. The navigation lists the panel's pages first, then each plugin's in the order you added them, unless the pages [set a sort](navigation#sorting-navigation-items).

Use the same [page access checks](navigation#authorizing-access-to-a-page) on plugin pages as on the panel's own pages.

## Adding a plugin to a panel

Pass the plugin to `Plugin()` on each panel that should use it:

```go
import (
	"github.com/acme/billing"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewPanel("admin").
	Plugin(billing.New())
```

Call `Plugin()` once for each plugin. A panel can only have one plugin of each type.

## Configuring a plugin per panel

Give the plugin a setter for each option, and store the value in an unexported field. Set its default in `New()`. Since each panel gets its own plugin, each can configure it differently:

```go
package billing

type Plugin struct {
	currency string
}

func New() *Plugin {
	return &Plugin{currency: "USD"}
}

func (p *Plugin) Currency(currency string) *Plugin {
	p.currency = currency

	return p
}
```

`Register()` runs after the app configures the plugin, so it can read these options:

```go
import (
	"github.com/acme/billing"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewPanel("admin").
	Plugin(billing.New().Currency("GBP"))

filament.NewPanel("shop").
	Plugin(billing.New().Currency("EUR"))
```

### Reading settings on the current panel

Pass the plugin's type to `filament.CurrentPlugin()`, such as `filament.CurrentPlugin[*Plugin](ctx)`, to get its instance on the panel handling the current request. It takes a callback's `*filament.Context` or a request's context, and reports `false` outside a request to a panel that uses the plugin.

The plugin's resources, pages and components can now read the current panel's settings, such as in a field callback:

```go
package billing

import (
	"errors"

	"github.com/filamentphp/filament-laravel-go"
)

NewAmountInput("amount").
	Currency(func(ctx *filament.Context) (string, error) {
		plugin, ok := filament.CurrentPlugin[*Plugin](ctx)
		if !ok {
			return "", errors.New("billing: the panel doesn't use the billing plugin")
		}

		return plugin.currency, nil
	})
```

## Setting up each request

To run code on each request to a panel that uses the plugin, before the request is handled, add [middleware](overview#protecting-a-panel) in `Register()`. It runs only on the routes of those panels, including their resource API after authentication:

```go
package billing

import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/web"
)

func (p *Plugin) Register(panel *filament.Panel) {
	panel.Middleware(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		// ...

		return next(r)
	}))
}
```

## Shipping components with a plugin

Ship the React half of the plugin's custom components in a `ui` directory beside its `go.mod`, as the [UI documentation](../../../ui/docs/03-custom-components.md#shipping-components-in-a-package) explains. Apps list the module's path in their Vite plugin's [`packages` option](../../../ui/docs/01-overview.md#copying-filament-packages), and import its CSS in the [theme](themes) of each panel that uses it.

Register the module's migrations, routes and other Laravel features from a [Laravel Go package](https://laravel.com/go/docs/packages) of its own. They don't depend on which panels use the plugin:

```go
package billing

import (
	laravel "go.laravel.com"
	"go.laravel.com/db"
)

type Package struct{}

var _ laravel.Package = Package{}

func (Package) Register(app *laravel.Registrar) error {
	app.Migrations(db.Migration{Name: "2026_12_23_000001_create_invoices_table", Run: createInvoicesTable})

	return nil
}
```

Apps install the package once, beside their panels:

```go
import (
	"github.com/acme/billing"
	"github.com/filamentphp/filament-laravel-go"
	laravel "go.laravel.com"
)

laravel.Options{
	Packages: []laravel.Package{
		billing.Package{},
		filament.NewPanel("admin").
			Plugin(billing.New()),
	},
}
```
