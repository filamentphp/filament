---
title: Listing records
---

## Registering a list page

To display a resource's [table](../tables/overview) on its own page, register `NewListRecords()` as `index` in `Pages()` on the resource:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
)

type Project struct {
	ID   int64
	Name string
}

func AdminPanel() *filament.Panel {
	projects := filament.NewResource[Project]().
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name"))).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/"),
		})

	return filament.NewPanel("admin").
		Middleware(auth.Authenticate{}).
		Resources(projects)
}
```

The **Projects** navigation item opens `/admin/projects`. The path is relative to the resource slug. You don't need to register the page on the panel separately.

Filament checks [resource access](overview#authorizing-resource-access) before showing the navigation item, opening a page or handling a component request. The table uses the resource's query and tenant restrictions.

Resources have no pages by default. If you omit `index`, Filament leaves the resource out of navigation. You can still read its records and [enable the API](api).

## Changing the labels and navigation

The list title and navigation label default to the title-cased plural model label. Filament infers the singular label from the model name and pluralizes it for you. You may set either label independently:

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
	ModelLabel("work item").
	PluralModelLabel("work items").
	NavigationLabel("Work").
	NavigationIcon(filament.HeroiconOutlinedFolder).
	NavigationGroup("Delivery").
	NavigationSort(2).
	Table(tables.NewTable().
		Columns(tables.NewTextColumn("name"))).
	Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/"),
	})
```

Use `TitleCaseModelLabel(false)` to preserve your capitalization. Set `RegisterNavigation(false)` to hide the link without restricting access.

Navigation settings on the index page override the resource defaults. Call `WithoutNavigationSort()` on the page to restore the resource's sort order.

## Customizing the list page

Use `Title()`, `Heading()` and `Subheading()` as on [other pages](../panels/pages). To put actions beside the heading, use `HeaderActions()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewListRecords("/").
	Subheading("Projects assigned to your team").
	HeaderActions(actions.NewAction("help").
		URL("/help/projects"))
```

To replace the entire header, including its actions, pass a schema to `Header()`. An empty header schema restores the default header. The heading remains available to screen readers.

Use `Content()` to place the resource's table wherever you want it in the schema:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func ListProjects[T any](projects *filament.Resource[T]) *filament.Page {
	return filament.NewListRecords("/").
		Content(filament.NewSchema(
			schemas.NewText("Projects assigned to your team."),
			projects.GetTable(),
		))
}
```

## Generating URLs to resource pages

Give each page a name in `Pages()`. For example, a custom page can take a record key in its path:

```go
import "github.com/filamentphp/filament-laravel-go"

func ConfigurePages[T any](projects *filament.Resource[T]) {
	projects.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/"),
		"history": filament.NewResourcePage("/{record}/history").
			Title("Project history"),
	})
}
```

Static routes take precedence over paths with `{record}`. Two dynamic routes can't match the same URL.

Call `URL().Build(ctx)` on the registered resource to link to `index`, or select a page with `Page()`. For `{record}`, pass a model, a resource record or its key. Use `Query()` for query parameters:

```go
import (
	"context"
	"net/url"

	"github.com/filamentphp/filament-laravel-go"
)

func ProjectLink(ctx context.Context, projects filament.ResourceReader, id int64) (string, error) {
	if !projects.HasPage("history") {
		return projects.URL().Build(ctx)
	}

	return projects.URL().
		Page("history").
		Record(id).
		Query(url.Values{"tab": {"work"}}).
		Build(ctx)
}
```

`Build()` returns an error if the resource doesn't offer the page. Generating a URL doesn't grant access. On a custom page, use the resource's `Find()` to check access before displaying a record.

Passing a model uses its route key, so pass the primary key instead if they differ and your page calls `Find()` with the route parameter.

## Linking to another panel or tenant

If the same resource instance belongs to several panels, `Build(ctx)` uses the current one. Outside those panels, specify `Panel()`. On a [tenant panel](../panels/tenancy), specify `Tenant()` if there is no current tenant or you want to link to a different one:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

type Organization struct {
	ID   int64
	Slug string
}

func WorkspaceProjects(ctx context.Context, projects filament.ResourceReader, organization *Organization) (string, error) {
	return projects.URL().
		Panel("workspace").
		Tenant(organization).
		Build(ctx)
}
```

If panels register separate resource instances, get the resource from the destination panel with `panel.Resource("projects")`.

URLs are absolute by default. Use `Absolute(false)` for a relative URL. Tenant domains always use an absolute URL.
