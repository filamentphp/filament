---
title: Custom pages
---

## Registering a custom page

You may add your own pages to a resource. Register each one in `Pages()` with a name and a path relative to the resource's URL:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Projects() *filament.Resource[models.Project] {
	return filament.NewResource[models.Project]().
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/"),
			"sort": filament.NewResourcePage("/sort").
				Content(filament.NewSchema(
					schemas.NewText("Drag projects into the order you want."),
				)),
		})
}
```

Static paths take precedence over paths with `{record}`. Two paths with `{record}` can't match the same URL. Only `index` appears in the navigation.

## Using a resource record

Use `NewRecordPage()` for a page about one record, with `{record}` in its path. Filament resolves the record through the [resource query](overview#restricting-records) and [tenant scope](../panels/tenancy) on every request. If the record is missing or can't be viewed, the page returns a 404:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewRecordPage("/{record}/report").
	Content(filament.NewSchema(
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			project, err := ctx.Subject[models.Project]()
			if err != nil {
				return "", err
			}

			return "Report for " + project.Name, nil
		}),
	))
```

Components, header actions and page callbacks receive the record through `ctx.Subject[models.Project]()`. If the resource has a `RecordTitleAttribute()`, the breadcrumbs show the record title before the page title.

Link to the page with `projects.URL().Page("report").Record(project).Build(ctx)`, as described in [generating URLs to resource pages](listing-records#generating-urls-to-resource-pages).

## Authorizing access

Opening the page and calling its components requires resource access and permission to view the record. Use `AuthorizeAccess()` to add your own check, which receives the record. Filament runs it again on every component call:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

filament.NewRecordPage("/{record}/report").
	AuthorizeAccess(func(ctx *filament.Context) error {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return err
		}

		return auth.Allow(project.Status != "archived")
	})
```

You may also pass a fixed error such as `auth.DenyAsNotFound()`, or call `WithoutAuthorizeAccess()` to remove the check.

To add another page that saves part of the record, [create another edit page](editing-records#creating-another-edit-page).
