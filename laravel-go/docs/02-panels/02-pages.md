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

Filament renders pages registered through `Pages()` with `filament/Page`, so you don't need to write a React page.

To [set the layout](../schemas/layouts#grid-system), pass a `*filament.Schema` to `Content()` instead of a slice, such as `filament.NewSchema(components...).Columns(2)`.

## Using a simple page

Use `NewSimplePage()` to fill the screen without the panel navigation or page header. Add it alongside other pages in `Pages()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewPanel("admin").
	Pages(
		filament.NewPage("dashboard"),
		filament.NewSimplePage("welcome").
			Content([]filament.Component{
				schemas.NewCenter().
					MaxWidth(filament.WidthMedium).
					Schema([]filament.Component{
						schemas.NewSimpleHeader("Welcome to your workspace"),
					}),
			}),
	)
```

Simple pages use the same middleware, access checks, forms and actions as other pages. To link to a simple page from the panel navigation, call `RegisterNavigation(true)` on it.

The title sets the browser title. Instead of `Heading()` and `Subheading()`, use a [simple header](../schemas/layouts#adding-a-simple-header) and its child schema to place the heading and subheading.

`NewSimplePage()` returns a `*filament.Page`, so you may also [define a page function](#defining-a-page-function). Register [authentication pages](authentication) through `Login[models.User]()` and the other authentication methods instead of `Pages()`.

## Submitting a form directly

Use `SubmitDirectly(true)` on a form to send its fields only when the user submits it. Filament validates and transforms the fields, then saves the record using [model persistence](../forms/persistence) or calls `SubmitUsing()` before redirecting to the same page with its query string:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

filament.NewPage("project-preferences").
	Content([]filament.Component{
		forms.NewForm("preferences").
			SubmitDirectly(true).
			Schema([]filament.Component{
				forms.NewTextInput("project_name").
					Required(true),
			}).
			SubmitUsing(func(ctx *filament.Context, data struct {
				ProjectName string `json:"project_name"`
			}) error {
				ctx.Request().Session().Put("project_name", data.ProjectName)

				return nil
			}),
	})
```

You may place multiple direct and ordinary forms on the same page. If validation fails, Filament returns the errors without flashing the directly submitted values to the session.

If the response is lost or the redirect fails, the submission may already have completed. Filament asks the user to check the result and blocks that form until the page reloads.

By default, Inertia sends only the first error per field after the redirect. To [show every validation message](../forms/validation#showing-every-validation-message) on a direct form, call `ShowAllValidationMessages(true)` on the field and set `AllErrors: true` on your `inertia.Middleware`.

Only page forms can submit directly. Use ordinary forms in mounted surfaces such as modals.

Direct forms don't support [conflict protection](../forms/persistence#resolving-concurrent-edits), live updates, component methods or submit action arguments. Use fixed options for selects. Use an ordinary form for components with uploads and fields with item schemas, such as repeaters.

## Defining a page function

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

Choose a title that identifies the page even if you set a different heading. When a user navigates within a panel, Filament announces the new page's title to screen readers and focuses the main content unless the page has already set focus.

## Customizing the page URL

The slug is the argument of `NewPage()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("site-settings")
```

## Customizing the page heading

On pages with a panel header, the heading defaults to the title. To change it, use `Heading()`:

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

## Customizing the page header

To place actions beside the heading, use `HeaderActions()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewPage("dashboard").
	HeaderActions(actions.NewAction("reports").
		URL("/admin/reports"))
```

To replace the heading, subheading and actions together, pass a schema to `Header()`. An empty schema restores the default header. [Simple pages](#using-a-simple-page) use their own header in the content instead.
