---
title: Edit action
---

## Editing a record

For records without a model, configure [a data source with `UpdateUsing()`](../resources/data-sources#writing-through-a-source). You can also bind it directly with `actions.NewEditAction().Source(source)`. Source records open in a modal even if the resource has a page named `edit`.

Add `actions.NewEditAction()` to a record page or [table row](../tables/actions). For model records, **Edit** links to the [resource's edit page](../resources/editing-records). If you're already on an edit page or haven't registered one, it opens a modal instead.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func Projects() *filament.Resource[models.Project] {
	return filament.NewResource[models.Project]().
		RecordTitleAttribute("name").
		Form(filament.NewSchema(
			forms.NewTextInput("name").Required(true),
		)).
		Pages(map[string]*filament.Page{
			"view": filament.NewResourcePage("/{record}").
				HeaderActions(actions.NewEditAction()),
		})
}
```

You may also place the action in a schema with a saved [subject](../forms/subjects). The subject takes precedence over the page's `{record}`.

Filament loads the record through the resource query and checks [edit access](../resources/overview#checking-edit-access) when the modal opens and again on submit. A deleted record or one the user can no longer view or edit returns a 404.

Use `Schema()` on the action to supply a different fixed schema. Put dynamic fields in a section.

Use `Steps()` instead of `Schema()` to [split the form into steps](../schemas/wizards#using-a-wizard-to-create-a-record).

Filament infers model attributes from the form fields, not the table columns. An explicit resource `Attributes()` list limits which attributes the form loads and updates by default.

The form uses [`ProtectAgainstConflicts(true)`](../forms/persistence#resolving-concurrent-edits). If two people set the same field to different values, the second person chooses which value to keep before saving. Changes to different fields merge automatically.

Edit actions don't support `RequiresApproval()` or `Retryable()`.

## Customizing data before filling the form

Use `MutateRecordDataUsing()` to change the values mapped to form fields. You may use `ctx.Subject[models.Project]()` to read other attributes. Filament also runs this callback when checking for conflicts, so keep it free of side effects.

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewEditAction().
	MutateRecordDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		if name, ok := data["name"].(string); ok {
			data["name"] = strings.TrimSpace(name)
		}
		return data, nil
	})
```

Use `FillForm()` instead to supply initial values yourself. Use `WithoutMutateRecordDataUsing()` to remove the transformation.

## Customizing data before saving

Use `MutateDataUsing()` to change the validated data before saving:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewEditAction().
	MutateDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		data["status"] = "draft"
		return data, nil
	})
```

## Customizing the saving process

Use `Using()` to replace the update. Save the populated record through the supplied context so Filament can save related fields and run `After()` in the same transaction. Use `WithoutUsing()` to restore the default update.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/model"
)

actions.NewEditAction().
	Using(func(ctx *filament.Context, project *models.Project) error {
		project.Owner = "Operations"
		return model.Save(ctx, project)
	})
```

## Redirecting after saving

When an edit modal opens from a list page's header, saving reloads the current URL, including the query string. Use `WithoutSuccessRedirectURL()` to skip the reload. Table actions refresh the table without redirecting.

Use `SuccessRedirectURL()` to redirect to another page after saving:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewEditAction().
	SuccessRedirectURL("/admin/projects")
```

<DynamicSetting language="go" methods="SuccessRedirectURL()" expressions="server" />

## Customizing the save notification

Use `SuccessNotificationTitle()` to change the **Saved** [notification](../notifications/overview):

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewEditAction().
	SuccessNotificationTitle("Project updated")
```

<DynamicSetting language="go" methods="SuccessNotificationTitle()" expressions="server" />

Use `SuccessNotification()` to customize the whole notification. The callback can read the saved record:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewEditAction().
	SuccessNotification(func(ctx *filament.Context) (*filament.Notification, error) {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return nil, err
		}
		return filament.NewNotification().
			Title("Updated " + project.Name).
			Body("Your team can see the changes now."), nil
	})
```

Use `WithoutSuccessNotificationTitle()` to turn the notification off.

## Lifecycle hooks

Use `BeforeFormFilled()` and `AfterFormFilled()` around filling, and `BeforeFormValidated()` and `AfterFormValidated()` around validation. `Before()` runs after data mutation and `After()` runs after the write, before the transaction commits.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/db"
)

actions.NewEditAction().
	After(func(ctx *filament.Context) error {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return err
		}
		return db.Table("project_events").Insert(ctx, db.Values{
			"project_id": project.ID,
			"event":      "updated",
		})
	})
```

Return `filament.ErrActionFailed` from `After()` to roll back the write and keep the form open.

## Halting the saving process

Return `filament.Halt()` with a message to stop the save and keep the draft open. Return `filament.ErrCancel` instead to close the modal.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewEditAction().
	Before(func(ctx *filament.Context) error {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return err
		}
		if project.Status == "archived" {
			return filament.Halt("Restore this project before editing it.")
		}
		return nil
	})
```

## Displaying the form on a page

The [edit page](../resources/editing-records) supplies its own edit action unless you register one as `edit` on the resource.

To display just the form on a custom page, add `button.GetForm()` to the page's content. Supply `Record()` and `Schema()` on the action or use a shared action from `actions.Lookup()`.

## Running the action without a page

Without a resource, pass the saved record or a resolver to `Record()`. Filament reloads the record before writing. Use `AuthorizeUsing()` to check access, since the action doesn't inherit a resource's policies.

```go
import (
	"context"
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func Rename(ctx context.Context, project *models.Project, name string, authorize func(*filament.Context) error) (*models.Project, error) {
	return actions.NewEditAction().
		Record[models.Project](project).
		AuthorizeUsing(authorize).
		Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		RunRecord[models.Project](ctx, map[string]any{"name": name})
}
```

<DynamicSetting language="go" methods="Record()" expressions="none" />

For a shared action, call `button.RunEdit(ctx, projects, id, data)`. To reject a stale read, configure [`ReadIdentifierUsing()`](../resources/api#rejecting-stale-records) on the resource and call `button.RunEditWithReadIdentifier(ctx, projects, id, data, identifier)`.
