---
title: Delete action
---

## Deleting a record

For records without a model, configure [a data source with `DeleteUsing()`](../resources/data-sources#writing-through-a-source). You can also bind it directly with `actions.NewDeleteAction().Source(source)`. The action reads the current record before deletion without locking a database row.

Register `actions.NewDeleteAction()` on a resource and add it to a record page. Filament asks for confirmation, then locks the record through the resource query and checks [delete access](../resources/overview#checking-delete-access) again before calling `model.Delete()`.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Project struct {
	ID   int64
	Name string
}

var remove = actions.NewDeleteAction()

func Projects() (*filament.Resource[Project], error) {
	projects := filament.NewResource[Project]().
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name"))).
		Actions(remove)

	button, err := actions.Lookup(projects, "delete")
	if err != nil {
		return nil, err
	}

	return projects.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/"),
		"view": filament.NewResourcePage("/{record}").
			HeaderActions(button),
	}), nil
}
```

You may also place the action in a schema with a saved [subject](../forms/subjects). If the record is no longer available or a foreign key prevents deletion, the action reports a failure and leaves the user on the page.

Use `RequiresConfirmation(false)` to skip confirmation.

<DynamicSetting language="go" methods="RequiresConfirmation()" expressions="browser" />

## Redirecting after deletion

When you delete the current page's record, Filament redirects to the resource's list page or, if it has none, the panel home. Use `SuccessRedirectURL()` to choose a different destination:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewDeleteAction().
	SuccessRedirectURL("/admin/dashboard")
```

<DynamicSetting language="go" methods="SuccessRedirectURL()" expressions="browser" />

## Customizing the delete notification

Use `SuccessNotificationTitle()` to replace “Deleted”. Use `WithoutSuccessNotificationTitle()` to disable the notification.

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewDeleteAction().
	SuccessNotificationTitle("Project deleted")
```

<DynamicSetting language="go" methods="SuccessNotificationTitle()" expressions="browser" />

## Customizing the deletion process

Use `Using()` to replace the deletion. Return `nil` on success or `filament.ErrActionFailed` to roll back the transaction and report a failure. Use `WithoutUsing()` to restore the default operation.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/model"
)

type Project struct {
	ID     int64
	Status string
}

actions.NewDeleteAction().
	Using(func(ctx *filament.Context, record *Project) error {
		if record.Status == "published" {
			return filament.ErrActionFailed
		}

		return model.Delete(ctx, record)
	})
```

## Running code before or after deletion

Use `Before()` and `After()` to run code inside the transaction. Both hooks can read the locked record with `ctx.Subject[Project]()`. `After()` runs only when the operation returns a `nil` error.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewDeleteAction().
	Before(func(ctx *filament.Context) error {
		// ...
		return nil
	}).
	After(func(ctx *filament.Context) error {
		// ...
		return nil
	})
```

## Running the action without a page

Keep the original action you registered with `projects.Actions(remove)` and call `deleted, err := remove.Run(ctx, projects, id)` with an [authenticated caller](overview#running-an-action-without-a-page). This runs the resource and delete checks, operation and hooks, but skips confirmation and the button's `AuthorizeUsing()` check.

Reporting `Failure()`, `PartialSuccess()` or `Unknown()` returns `false, nil` without rolling back the write. Return `filament.ErrActionFailed` instead to roll it back.

To reject a stale read, first configure [`ReadIdentifierUsing()`](../resources/api#rejecting-stale-records) on the resource, then call `remove.RunWithReadIdentifier(ctx, projects, id, record.ReadIdentifier)`. Set `RequiresReadIdentifier(true)` on the definition to require a read identifier on every call.
