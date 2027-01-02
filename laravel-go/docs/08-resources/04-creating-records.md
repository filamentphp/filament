---
title: Creating records
---

## Registering a create page

Register `NewCreateRecord()` as `create` and place the resource's [create action](../actions/create) in the [list page](listing-records) header. **New project** now opens the resource form at `/admin/projects/create` instead of in a modal:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func Projects() *filament.Resource[models.Project] {
	return filament.NewResource[models.Project]().
		Form(filament.NewSchema(
			forms.NewTextInput("name").Required(true),
			forms.NewTextInput("status").Default("draft"),
		)).
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name"))).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").
				HeaderActions(actions.NewCreateAction()),
			"create": filament.NewCreateRecord("/create"),
		})
}
```

## Authorizing access

Filament checks the signed-in user's [resource access](overview#authorizing-resource-access), `AuthorizeCreateUsing()` and the page's `AuthorizeAccess()` before showing the default link, opening the page or handling any component request, including submission. For [tenant-scoped resources](../panels/tenancy), Filament associates the new record with the current tenant.

## Customizing the creation process

The page uses the resource form by default. Register `actions.NewCreateAction()` in `Actions()` to [change validated data](../actions/create#customizing-data-before-saving), [replace the write](../actions/create#customizing-the-creation-process) or [run code after saving](../actions/create#lifecycle-hooks). To keep the draft open, [halt the action with a message](../actions/create#halting-the-creation-process).

Create pages don't support actions that require [approval](../actions/approvals).

## Retrying a submission safely

**Create** is disabled while a submission is in progress, so clicking it twice creates one record. To also create only one record when the same submission reaches the server twice, such as after a lost response, make the registered action `Retryable(true)` and authorize reading its result:

```go
import (
	"context"

	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
)

actions.NewCreateAction().
	Retryable(true).
	AuthorizeResultUsing(func(ctx context.Context, _ *models.Project, _ filament.ActionRequest[map[string]any]) error {
		return auth.Allow(auth.User[models.User](ctx).IsAdmin)
	})
```

Add [`filament.ActionReceiptsMigration()`](../actions/overview#retrying-an-action-safely) to your application's `[]db.Migration` and run `go run . migrate` first. The receipt must commit before the save, so don't wrap the request in a database transaction. You may use `laraveltest.RefreshDatabase` in tests. Resources that [write through a data source](data-sources#writing-through-a-source) can't use receipts.

## Redirecting after creation

By default, **Create** opens the new record's [edit page](editing-records) if it's registered as `edit` and the user can access it. Otherwise, **Create** returns to the list, as does **Cancel**, if the user can access the list page. Use `SuccessRedirectURL()` on the registered action to choose another destination:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/urls"
)

actions.NewCreateAction().
	SuccessRedirectURL(func(ctx *filament.Context) (string, error) {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return "", err
		}

		return urls.Route(ctx, "projects.show", project.ID)
	})
```

<DynamicSetting language="go" methods="SuccessRedirectURL()" expressions="server" />

Use `WithoutSuccessRedirectURL()` to stay on the create page. The **Created** notification follows the redirect to a [page that renders Filament notifications](../../../ui/docs/notifications#navigating-between-pages) only if the scheme, host and port match the create page. You may [customize or disable it](../actions/create#customizing-the-save-notification).

## Creating another record

**Create & create another** saves the record and resets the form without redirecting. Use `PreserveFormDataWhenCreatingAnother()` to carry values into the next draft:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewCreateAction().
	PreserveFormDataWhenCreatingAnother([]string{"status"})
```

You may also [customize or disable the button](../actions/create#creating-another-record).

## Warning about unsaved changes

When the panel enables [unsaved changes alerts](../panels/overview#warning-about-unsaved-changes), leaving the page with unsaved edits asks the user to confirm first. To turn this off for the page, use `UnsavedDataChangesAlert(false)`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewCreateRecord("/create").
	UnsavedDataChangesAlert(false)
```

## Customizing the page content

Use `GetCreateFormContentComponent()` to place the create form alongside other components in `Content()`. A [retryable](#retrying-a-submission-safely) form requires a request ID, so it doesn't support `SubmitDirectly()`:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func CreateProject(projects *filament.Resource[models.Project]) (*filament.Page, error) {
	form, err := projects.GetCreateFormContentComponent()
	if err != nil {
		return nil, err
	}

	return filament.NewCreateRecord("/create").
		Content(filament.NewSchema(
			schemas.NewText("You can invite your team after creating the project."),
			form,
		)), nil
}
```
