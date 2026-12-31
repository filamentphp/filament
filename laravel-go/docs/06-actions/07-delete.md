---
title: Delete action
---

## Deleting a record

For records without a model, configure [a data source with `DeleteUsing()`](../resources/data-sources#writing-through-a-source). You can also bind it directly with `actions.NewDeleteAction().Source(source)`. The action reads the current record before deletion without locking a database row.

Add `actions.NewDeleteAction()` to a record page. Filament asks for confirmation, then locks the record through the resource query and checks [delete access](../resources/overview#checking-delete-access) again before calling `model.Delete()`.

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

func Projects() *filament.Resource[Project] {
	return filament.NewResource[Project]().
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name"))).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/"),
			"view": filament.NewResourcePage("/{record}").
				HeaderActions(actions.NewDeleteAction()),
		})
}
```

You may also place the action in a schema with a saved [subject](../forms/subjects). If the record is no longer available or a foreign key prevents deletion, the action reports a failure and leaves the user on the page.

Use `RequiresConfirmation(false)` to skip confirmation.

<DynamicSetting language="go" methods="RequiresConfirmation()" expressions="browser" />

## Deleting selected records

To let users delete the records they [select in a table](../tables/actions#running-bulk-actions), add `actions.NewDeleteBulkAction()` to `ToolbarActions()`:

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

func Projects() *filament.Resource[Project] {
	return filament.NewResource[Project]().
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name")).
			ToolbarActions(actions.NewDeleteBulkAction()))
}
```

Filament asks for confirmation, then deletes each selected record in its own transaction. On a resource table, it checks [delete access](../resources/overview#checking-delete-access) for every record before deleting it. On a [query table](../tables/overview#displaying-records-from-a-query), use `AuthorizeIndividualRecords()` to check each record.

After the run, the table lists each record's result. If some records weren't deleted, the notification says how many were, and how many the user didn't have permission to delete. Filament continues after a record it couldn't delete, and stops only when it can't confirm an outcome.

On a resource that registers `actions.NewDeleteAction()`, the bulk action runs that action for each record, with its hooks and [approval](approvals) rules. Setting `Using()`, `Before()`, `After()`, `Action()` or `AuthorizeIndividualRecords()` on the bulk action replaces it, so its approval rules don't apply.

### Checking a different permission for each record

Use `AuthorizeIndividualRecords()` to replace the delete check. Return a Laravel `*auth.Denial` for records the user may not delete, which are reported as rejected:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/model"
)

type Project struct {
	ID     int64
	Name   string
	Status string
}

tables.NewTable().
	Query[Project](model.Query[Project]()).
	Columns(tables.NewTextColumn("name")).
	ToolbarActions(
		actions.NewDeleteBulkAction().
			AuthorizeIndividualRecords(func(ctx *filament.Context, record *Project) error {
				return auth.Allow(record.Status == "draft")
			}),
	)
```

## Redirecting after deletion

When a header action deletes the current page's record, Filament redirects to the resource's list page or, if it has none, the panel home. Use `SuccessRedirectURL()` to choose a different destination:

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

For `actions.NewDeleteBulkAction()`, `FailureNotificationTitle()` replaces “Deleted 3 of 5” when some records weren't deleted. Pass text, or a callback that receives the number of records deleted and selected:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewDeleteBulkAction().
	FailureNotificationTitle(func(ctx *filament.Context, successCount, totalCount int) (string, error) {
		return fmt.Sprintf("%d of %d projects deleted.", successCount, totalCount), nil
	})
```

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

On `actions.NewDeleteBulkAction()`, `Using()` replaces the deletion of each selected record. To process the whole selection yourself, pass a callback to `Action()` instead. It receives the records the user may delete.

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

On `actions.NewDeleteBulkAction()`, both hooks run once for each record, inside its transaction.

## Running the action without a page

Without a resource, call `actions.NewDeleteAction().Record[Project](project).AuthorizeUsing(authorize).RunRecord[Project](ctx)` with an [authenticated caller](overview#running-an-action-without-a-page). This skips confirmation, checks `authorize` on the fresh record and deletes it without applying a resource's policies.

For a shared action, keep the original action you registered with `projects.Actions(remove)` and call `deleted, err := remove.Run(ctx, projects, id)`. This runs the resource and delete checks, operation and hooks, but skips confirmation and the button's `AuthorizeUsing()` check.

Reporting `Failure()`, `PartialSuccess()` or `Unknown()` returns `false, nil` without rolling back the write. Return `filament.ErrActionFailed` instead to roll it back.

To reject a stale read, first configure [`ReadIdentifierUsing()`](../resources/api#rejecting-stale-records) on the resource, then call `remove.RunWithReadIdentifier(ctx, projects, id, record.ReadIdentifier)`. Set `RequiresReadIdentifier(true)` on the definition to require a read identifier on every call.

## Improving the performance of delete bulk actions

By default, `actions.NewDeleteBulkAction()` loads and deletes each selected record separately, so it can check permissions and run model events such as `model.Deleted`.

If the records have no model events and every user who can see the action may delete any of them, use `WithoutFetchingSelectedRecords()` to delete them with one query. Pass the reason this is safe. **Filament skips per-record checks, the table's selectable check, model events and hooks.** It still deletes only the selected records that match the table's query:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewDeleteBulkAction().
	WithoutFetchingSelectedRecords("Projects have no observers, and editors may delete any project.").
	ChunkSelectedRecords(250)
```

`ChunkSelectedRecords()` deletes that many records per query and transaction. With `Action()`, it loads the records in chunks and runs the callback once for each chunk.
