---
title: Replicate action
---

## Replicating a record

Add `actions.NewReplicateAction()` to a record page header or a [table row](../tables/actions) to copy the record. The copy keeps the record's columns, except its key and timestamps, and gets new ones when saved:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

func Projects() *filament.Resource[models.Project] {
	return filament.NewResource[models.Project]().
		Pages(map[string]*filament.Page{
			"edit": filament.NewEditRecord("/{record}/edit").
				HeaderActions(actions.NewReplicateAction()),
		})
}
```

The action opens a modal to confirm the copy. Use `RequiresConfirmation(true)` to add a confirmation message.

Outside a resource, give the action a `Record()`. You may omit it on a table row or in a schema with a saved [subject](../forms/subjects).

Filament checks that the user may [view the record](../resources/overview#checking-an-individual-record), then the resource's `AuthorizeCreateUsing()` and [`AuthorizeReplicateUsing()`](../resources/overview#checking-replicate-access) callbacks, when the modal opens and again on submit. Without callbacks, signed-in users with resource access can copy records they can view. A deleted record or one the user may not copy returns a 404.

## Excluding attributes

Use `ExcludeAttributes()` to leave columns out of the copy, so the new record gets their zero value or database default:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewReplicateAction().
	ExcludeAttributes([]string{"slug", "completed_at"})
```

<DynamicSetting language="go" methods="ExcludeAttributes()" expressions="none" />

## Changing the copy in a form

Use `Schema()` to let the user change the copy before saving it. Filament fills the form from the record and validates it on submit. The submitted values replace the copied columns:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

actions.NewReplicateAction().
	Schema(filament.NewSchema(
		forms.NewTextInput("name").Required(true),
	))
```

Excluded attributes stay empty in the form. The action's `Schema()` takes a fixed schema, not a callback. To choose fields with a callback, pass the callback to a section's `Schema()` inside the form.

### Copying related records

A relationship field in the form copies that relationship. A [relationship repeater](../forms/repeater#saving-related-records) or [section](../forms/persistence#saving-owned-relationships) shows the record's related records, and saving creates new ones for the copy, leaving the originals unchanged. A many-to-many [select](../forms/select#integrating-with-a-model-relationship) links the copy to the records it shows, checking each option again when the copy is saved.

Filament only copies the related records the form lists and the user may view, and never copies relationships recursively. A form can't edit a [linked record](../forms/persistence#saving-linked-records), such as a project's organization, because the copy keeps the same link.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

actions.NewReplicateAction().
	Schema(filament.NewSchema(
		forms.NewTextInput("name").Required(true),
		forms.NewRepeater("tasks").
			Relationship[models.Project, models.Task]("Tasks").
			Schema([]filament.Component{
				forms.NewTextInput("name").Required(true),
			}),
	))
```

To copy other relationships, use [`After()`](#lifecycle-hooks).

## Customizing data before filling the form

Use `MutateRecordDataUsing()` to change the record's data before it fills the form. You may use `ctx.Subject[models.Project]()` to read the source record:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewReplicateAction().
	MutateRecordDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		if name, ok := data["name"].(string); ok {
			data["name"] = name + " (copy)"
		}
		return data, nil
	})
```

Without a form, the callback receives the record's columns, and the values it changes are saved on the copy.

## Customizing data before saving

Use `MutateDataUsing()` to change the validated form data before saving:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
)

actions.NewReplicateAction().
	MutateDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		data["owner"] = auth.ID(ctx)
		return data, nil
	})
```

## Customizing the replication process

Use `Using()` to replace the insert. The callback receives the unsaved copy with the form's values, and `ctx.Subject()` returns the source record. You may also read the source with `filament.ReplicaSource[models.Project](ctx)`.

Save the copy through the supplied context so Filament can save related fields and pass the copy to `After()`. Use `WithoutUsing()` to restore the default insert.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/model"
)

actions.NewReplicateAction().
	Using(func(ctx *filament.Context, replica *models.Project) error {
		replica.Status = "draft"
		return model.Create(ctx, replica)
	})
```

## Redirecting after replication

From a record page header, Filament opens the copy's [edit page](../resources/editing-records) if the resource has one and the user may edit the copy. Otherwise, and in tables, the user stays where they are.

Use `SuccessRedirectURL()` to choose where the user goes. The callback reads the copy with `ctx.Subject()`:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/urls"
)

filament.NewViewRecord("/{record}").
	HeaderActions(actions.NewReplicateAction().
		SuccessRedirectURL(func(ctx *filament.Context) (string, error) {
			replica, err := ctx.Subject[models.Project]()
			if err != nil {
				return "", err
			}
			return urls.Route(ctx, "projects.show", replica.ID)
		}))
```

Use `WithoutSuccessRedirectURL()` to stay on the current page.

## Customizing the replicate notification

When the copy is saved, Filament shows a **Replicated** [notification](../notifications/overview), which stays open through a redirect. Use `SuccessNotificationTitle()` to change its title:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewReplicateAction().
	SuccessNotificationTitle("Project copied")
```

<DynamicSetting language="go" methods="SuccessRedirectURL() SuccessNotificationTitle()" expressions="server" />

Use `SuccessNotification()` to customize the whole notification. The callback can read the copy:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewReplicateAction().
	SuccessNotification(func(ctx *filament.Context) (*filament.Notification, error) {
		replica, err := ctx.Subject[models.Project]()
		if err != nil {
			return nil, err
		}
		return filament.NewNotification().
			Title("Project replicated").
			Body(replica.Name + " is ready to edit."), nil
	})
```

Use `WithoutSuccessNotificationTitle()` to turn the notification off.

## Lifecycle hooks

Hooks run code at points in the action's lifecycle. Before saving, `ctx.Subject()` returns the source record, and `BeforeReplicaSaved()` also receives the unsaved copy. Once the copy is saved, `ctx.Subject()` returns the copy in `After()`, `SuccessRedirectURL()` and the success notification:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewReplicateAction().
	Before(func(ctx *filament.Context) error {
		// Runs before the record is replicated.
		return nil
	}).
	BeforeReplicaSaved(func(ctx *filament.Context, replica *models.Project) error {
		// Runs after the record is replicated, before the copy is saved.
		replica.Status = "draft"
		return nil
	}).
	After(func(ctx *filament.Context) error {
		// Runs after the copy is saved, inside the transaction.
		return nil
	})
```

Use `filament.ReplicaSource[models.Project](ctx)` to read the source at any point, including after saving. `ctx.ParentSubject()` remains the relationship owner on a [related records page](relationships), not the source; it returns `nil` when there is no owner:

```go
import (
	"log/slog"

	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewReplicateAction().
	After(func(ctx *filament.Context) error {
		source, err := filament.ReplicaSource[models.Project](ctx)
		if err != nil {
			return err
		}
		replica, err := ctx.Subject[models.Project]()
		if err != nil {
			return err
		}
		slog.InfoContext(ctx, "project replicated", "source", source.ID, "replica", replica.ID)
		return nil
	})
```

`BeforeReplicaSaved()` doesn't run when `Using()` replaces the insert. Use `WithoutBeforeReplicaSaved()` to remove it.

Return `filament.ErrActionFailed` from `After()` to roll back the copy and keep the modal open.

The form hooks `BeforeFormFilled()`, `AfterFormFilled()`, `BeforeFormValidated()` and `AfterFormValidated()` work as they do for the [create action](create#lifecycle-hooks).

## Halting the replication process

Return `filament.Halt()` with a message to stop before saving and keep the modal open. Return `filament.ErrCancel` instead to close it.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewReplicateAction().
	Before(func(ctx *filament.Context) error {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return err
		}
		if project.Status == "archived" {
			return filament.Halt("Restore this project before copying it.")
		}
		return nil
	})
```

## Running the action without a page

Pass the saved record to `Record()` and the model type to `RunRecord()` to replicate a record from your own code. It returns the saved copy. Use `AuthorizeUsing()` to check access, since the action doesn't inherit a resource's policies.

```go
import (
	"context"
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

func CopyProject(ctx context.Context, project *models.Project, authorize func(*filament.Context) error) (*models.Project, error) {
	return actions.NewReplicateAction().
		Record[models.Project](project).
		AuthorizeUsing(authorize).
		ExcludeAttributes([]string{"slug"}).
		RunRecord[models.Project](ctx)
}
```

Replicate actions don't support `RequiresApproval()`, `Retryable()` or `API()`, and records from a [data source](../resources/data-sources) can't be replicated.
