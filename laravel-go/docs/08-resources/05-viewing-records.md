---
title: Viewing records
---

## Registering a view page

Register `NewViewRecord()` as `view` in `Pages()` on your resource. Clicking a row on the [list page](listing-records) now opens a page such as `/admin/projects/1`:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
)

filament.NewResource[models.Project]().
	RecordTitleAttribute("name").
	Form(filament.NewSchema(
		forms.NewTextInput("name"),
		forms.NewTextInput("status"),
	)).
	Table(tables.NewTable().
		Columns(tables.NewTextColumn("name"))).
	Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/"),
		"view":  filament.NewViewRecord("/{record}"),
	})
```

Use `RecordTitleAttribute("name")` on the resource to show the project name in the title and breadcrumbs. If the name is empty or unreadable, Filament uses the model label.

Use `projects.URL().Page("view").Record(project).Build(ctx)` to link to the page from a model. If the model uses a custom route key, include it in the resource's readable attributes so Filament can link to the record.

When you enable [global search](global-search), results open the view page by default. If the user can't access it, Filament tries the [edit page](editing-records).

An explicit [row action](../tables/actions#opening-an-action-when-a-row-is-clicked) or [record URL](../tables/overview#opening-records) takes precedence. Use `WithoutRecordURL()` to disable row navigation.

## Authorizing access

Filament checks the signed-in user's [resource access](overview#authorizing-resource-access), page access and `AuthorizeRecordUsing()` when opening the page and on every component request. A record outside the resource query or its configured tenant scope, or one the user can't view, returns a 404.

## Defining an infolist

Use `Infolist()` on your resource to display [entries](../infolists/overview). The page and the [view action](../actions/view) share this schema and its [attribute restrictions](../actions/view#limiting-the-displayed-attributes):

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

filament.NewResource[models.Project]().
	Infolist(filament.NewSchema(
		infolists.NewTextEntry("name"),
		infolists.NewTextEntry("status").
			Badge(true),
	))
```

The infolist reads the record directly, without form state. Authorize custom actions separately.

Use `WithoutInfolist()` to remove the infolist. Without an infolist, Filament displays the resource form with every field disabled and no submit action.

## Customizing the page content

Use `Content()` to replace the resource schema on this page only. If the schema includes form fields, even inside a dynamic layout, Filament displays it as a disabled form.

## Creating another view page

You may register as many view pages as you want. Give each its own name and path, and pass its entries to `Content()`:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

func ConfigurePages(projects *filament.Resource[models.Project]) {
	projects.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/"),
		"view":  filament.NewViewRecord("/{record}"),
		"view-billing": filament.NewViewRecord("/{record}/billing").
			Content(filament.NewSchema(
				infolists.NewTextEntry("budget"),
				infolists.NewTextEntry("currency"),
			)),
	})
}
```

## Customizing data before filling the form

Use `MutateFormDataBeforeFill()` to change the displayed form data without saving it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/str"
)

filament.NewViewRecord("/{record}").
	MutateFormDataBeforeFill(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		if status, ok := data["status"].(string); ok {
			data["status"] = str.UpperFirst(status)
		}

		return data, nil
	})
```

The hook receives readable data only and can't restore excluded attributes. Filament reapplies the transformation when a lazy or polling component reads the form.

Pass a `func(ctx *filament.Context) error` to `BeforeFill()` or `AfterFill()` to run code when the form opens. Entry-only schemas skip all form hooks.

## Adding header actions

By default, the header links to the resource's [edit page](editing-records) if it exists and the user can update the record and access the page.

Use `HeaderActions()` to replace the default actions. Use `SuccessRedirectURL()` to reload the saved record, title and available actions after a change. This resets local page state:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

func ViewProject(projects *filament.Resource[models.Project]) *filament.Page {
	approve := actions.NewAction("approve").
		AuthorizeUsing(func(ctx *filament.Context) error {
			project, err := ctx.Subject[models.Project]()
			if err != nil {
				return err
			}

			return projects.AuthorizeEdit(ctx, project)
		}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			project, err := ctx.Subject[models.Project]()
			if err != nil {
				return nil, err
			}

			return nil, model.Update(ctx, project, db.Values{"status": "approved"})
		})).
		SuccessRedirectURL(func(ctx *filament.Context) (string, error) {
			return ctx.Request().FullURL(), nil
		})

	return filament.NewViewRecord("/{record}").
		HeaderActions(approve)
}
```

<DynamicSetting language="go" methods="SuccessRedirectURL()" expressions="browser" />

Call `HeaderActions()` without arguments to remove all header actions.
