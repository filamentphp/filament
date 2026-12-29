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

### Using components in the heading

You may pass a schema to `Heading()` or `Subheading()`. When you replace the visible heading, Filament uses the page title for the browser tab and a visually hidden level-one heading:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewPage("checkout").
	Title("Checkout").
	Heading(filament.NewSchema(
		schemas.NewText("Checkout"),
		schemas.NewText("Draft").
			Badge(true),
	)).
	Subheading([]string{"Save your payment and delivery details separately."})
```

Use component callbacks for values that change with the request. Keep the level-one heading for Filament and use level two for sections inside the page.

## Customizing the page header

To place actions beside the heading, pass actions and action groups to `HeaderActions()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewPage("dashboard").
	HeaderActions(actions.NewAction("reports").
		URL("/admin/reports"))
```

To replace the breadcrumbs, heading, subheading and actions together, pass a schema to `Header()`. An empty schema restores the default header. [Simple pages](#using-a-simple-page) use their own header in the content instead.

### Submitting a form from the page header

Pass the form's key to `SubmitForm()`. On narrow screens, header actions move below the heading. Use `filament.End()` to keep them at the end of the row.

Both **Save address** buttons run pending field updates, validate the address and focus the first error. While the address is saving, Filament disables both buttons and leaves the payment draft untouched:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

filament.NewPage("checkout").
	HeaderActions(filament.End([]filament.Component{
		actions.NewAction("saveAddress").
			Label("Save address").
			SubmitForm("address"),
	})).
	Content([]filament.Component{
		forms.NewForm("payment").
			Schema([]filament.Component{
				forms.NewTextInput("cardholder"),
			}).
			SubmitActionLabel("Save payment").
			SubmitUsing(func(ctx *filament.Context, data map[string]string) error {
				ctx.Request().Session().Put("checkout.payment", data)

				return nil
			}),
		forms.NewForm("address").
			Schema([]filament.Component{
				forms.NewTextInput("street").
					Required(true),
			}).
			SubmitActionLabel("Save address").
			SubmitUsing(func(ctx *filament.Context, data map[string]string) error {
				ctx.Request().Session().Put("checkout.address", data)

				return nil
			}),
	})
```

To keep only the header button, use `SubmitAction(false)` on the form. If you build a `[]filament.Component` slice of actions and [custom components](../schemas/custom-components), pass it to `HeaderActions(filament.NewSchema(items...))`.

## Adding a page footer

Use `Footer()` to place a schema below the page content. You can use the same actions and dialogs here as in the header:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewPage("checkout").
	Footer(filament.End([]filament.Component{
		actions.NewAction("orders").
			RequiresConfirmation(true).
			URL("/admin/orders"),
	}))
```

From a custom React component, use [`openAction('footer.orders')`](../../../ui/docs/actions-and-modals#opening-an-action-by-its-key) to open this confirmation dialog.

## Customizing breadcrumbs

Resource pages show the resource's plural label followed by **List**, **Create**, **Edit**, **View** or the custom page title. [View pages](../resources/viewing-records) also show the record title before **View** if you set `RecordTitleAttribute()`.

Filament links the resource label to its index if the user can access it. Use `Breadcrumb()` on the resource or page to change its label.

Standalone pages have no breadcrumbs by default. Set `Breadcrumb()` for a single label or `Breadcrumbs()` for a full trail. Set `URL` on a breadcrumb to make it a link:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("checkout").
	Breadcrumbs([]filament.Breadcrumb{
		{Label: "Orders", URL: "/admin/orders"},
		{Label: "Checkout"},
	})
```

For a formatted label, use `filament.NewBreadcrumb(filament.HTMLString("<strong>Orders</strong>"))`. Use `WithoutBreadcrumbs()` or an empty slice to hide the trail.

<DynamicSetting language="go" methods="Breadcrumbs()" expressions="none" />

For a page under a parent record, [resolve the parent through the resource](../resources/overview#finding-a-record) before showing its name. Authorize the page and its actions separately.

This example uses the record's primary key in the URL and a readable `name` attribute:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

filament.NewResourcePage("/{record}/history").
	Breadcrumbs(func(ctx *filament.Context) ([]filament.Breadcrumb, error) {
		resource, _ := ctx.ResourcePage()
		project, err := resource.Find(ctx, ctx.Request().PathValue("record"), "name")
		if err != nil {
			return nil, err
		}
		if project == nil {
			return nil, auth.DenyAsNotFound()
		}
		name, ok := project.Attributes["name"].(string)
		if !ok {
			return nil, auth.DenyAsNotFound()
		}

		return []filament.Breadcrumb{{Label: "Projects"}, {Label: name}, {Label: "History"}}, nil
	})
```
