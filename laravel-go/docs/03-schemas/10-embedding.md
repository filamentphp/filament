---
title: Embedding schemas
---

## Embedding a resource table

To show a [resource's table](../tables/overview) in another part of your application, request `GET /admin/_schemas/resources/projects` for the `projects` resource on the `admin` panel. Pass the JSON response to the [React schema renderer](../../../ui/docs/02-pages-and-schemas.md#embedding-an-interactive-schema). Users can sort, filter and change pages without opening the resource.

**Registering a resource with a configured table and a default list makes that table available to signed-in users who can access the panel and resource**, even without a list page. Filament uses `GetTable()` directly, not a named list or the content of a page. Place access restrictions on the resource query.

On a [tenant panel](../panels/tenancy), include the tenant in the panel URL as usual. Each request checks access and resolves the tenant again.

To prevent automatic embedding, use `Embeddable(false)` on the table you pass to the resource's `Table()` method. `GetTable()` returns a copy, so changing it won't disable embedding:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Project struct {
	ID   int64
	Name string
}

filament.NewResource[Project]().
	Table(tables.NewTable().
		Columns(tables.NewTextColumn("name")).
		Embeddable(false))
```

<DynamicSetting language="go" methods="Embeddable()" expressions="none" />

## Registering a custom schema

Use `EmbeddableSchemas()` to make a named schema available through the panel's middleware. **On a public panel, guests can access custom schemas.** This example accepts `GET /admin/_schemas/directory?team=north`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

filament.NewPanel("admin").
	EmbeddableSchemas(
		filament.NewSchema(
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				return "Team: " + ctx.Request().URL.Query().Get("team"), nil
			}),
		).
			Name("directory").
			Inputs(map[string][]validation.Rule{
				"team": {rule.Required, rule.In("north", "south")},
			}),
	)
```

`Inputs()` accepts Laravel validation rules for individual query parameters. Filament rejects undeclared or repeated parameters and validates the query again on every call. Authorize any parent record against the current user and tenant each time. Keep private values out of URLs.

## Embedding a schema outside a panel

If your application doesn't register a panel, set `Register` to `filament.RegisterTranslations` to load Filament's [translations](../panels/localization).

Call `Register()` on a named schema in your application's web routes. This registers `GET` and `POST` at `/_schemas/directory`. Pass a router with the middleware you need. This example uses the application's session guard to require sign-in:

```go
import (
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/routing"
)

var cities = map[string]forms.SelectOption{
	"fr": forms.NewSelectOption("paris", "Paris"),
	"it": forms.NewSelectOption("rome", "Rome"),
}

var directory = filament.NewSchema(
	forms.NewForm("filters").
		SubmitAction(false).
		Schema([]filament.Component{
			forms.NewTextInput("country"),
			forms.NewSelect("city").
				Searchable(true).
				Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
					if search == nil {
						return nil, nil
					}

					city, ok := cities[ctx.String("country")]
					if ok && strings.Contains(strings.ToLower(city.Label), strings.ToLower(*search)) {
						return []forms.SelectOption{city}, nil
					}

					return []forms.SelectOption{}, nil
				}).
				GetOptionLabelsUsing(func(ctx *filament.Context, values []string) ([]forms.SelectOption, error) {
					city, ok := cities[ctx.String("country")]
					if ok && slices.Contains(values, city.Value) {
						return []forms.SelectOption{city}, nil
					}

					return []forms.SelectOption{}, nil
				}),
		}),
).Name("directory")

laravel.Options{
	Register: filament.RegisterTranslations,
	Routes: laravel.Routes{Web: func(route *routing.Router, _ *config.Config) {
		directory.Register(route.Middleware(auth.Authenticate{}))
	}},
}
```

The [select](../forms/select#returning-custom-search-results) searches with the country entered in the same copy of the form. Treat field values as untrusted and scope both callbacks to the records the user may see.

Field edits stay local, even for live fields. Changing the country won't run update hooks. The next search sends the current country with it.

Embedded schemas support lazy loading and [custom component methods](custom-components) that read data. Keep rendering and read callbacks free of side effects. Reopening a schema fetches it again without replaying an action or submission. Actions, uploads, submissions and writing methods aren't available.
