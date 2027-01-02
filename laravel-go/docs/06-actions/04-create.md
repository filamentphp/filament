---
title: Create action
---

## Creating a record

To create a record without a model, configure [a data source with `CreateUsing()`](../resources/data-sources#writing-through-a-source). You can also bind it directly with `actions.NewCreateAction().Source(source)`.

Add `actions.NewCreateAction()` to the list page header. The **New project** button opens the [resource](../resources/overview) form in a modal unless the resource has a [create page](../resources/creating-records).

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
		)).
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name"))).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").
				HeaderActions(actions.NewCreateAction()),
		})
}
```

To use different fields for this action, pass a fixed schema to `Schema()` on the action. You may put dynamic fields inside a section.

Use `Steps()` instead of `Schema()` to [split the form into steps](../schemas/wizards#using-a-wizard-to-create-a-record).

Use `FillForm(map[string]any{"name": "New project"})` on the definition to prefill the form before wizard callbacks run. The browser applies [expressions that read the opening form](modals#initializing-from-the-current-owner-draft) only when the modal opens.

Filament checks resource access and the resource's `AuthorizeCreateUsing()` callback when opening the modal and again on submit. Without a callback, signed-in users with resource access can create records.

## Customizing data before saving

Use `MutateDataUsing()` to change validated data before the action saves it. This example writes the signed-in user's ID to the project's `owner` column without exposing that field in the form:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
)

actions.NewCreateAction().
	MutateDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		data["owner"] = auth.ID(ctx)
		return data, nil
	})
```

## Customizing the creation process

Use `Using()` to replace the insert. Save the populated model through the supplied context so Filament can save related fields and pass the record to `After()`. Use `WithoutUsing()` to restore the default insert.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/model"
)

actions.NewCreateAction().
	Using(func(ctx *filament.Context, project *models.Project) error {
		project.Owner = "Operations"
		return model.Create(ctx, project)
	})
```

## Redirecting after creation

When a create modal opens from a list page's header, saving reloads the current URL, including the query string. Use `WithoutSuccessRedirectURL()` to skip the reload. **Create & create another** always skips the redirect.

Use `SuccessRedirectURL()` to redirect to another page, such as one of the resource's [record pages](../resources/listing-records#generating-urls-to-resource-pages):

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

func Projects() (*filament.Resource[models.Project], error) {
	projects := filament.NewResource[models.Project]().
		Actions(actions.NewCreateAction())

	button, err := actions.Lookup(projects, "create")
	if err != nil {
		return nil, err
	}
	button.SuccessRedirectURL(func(ctx *filament.Context) (string, error) {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return "", err
		}
		return projects.URL().Page("history").Record(project.ID).Build(ctx)
	})

	return projects.Pages(map[string]*filament.Page{
		"index":   filament.NewListRecords("/").HeaderActions(button),
		"history": filament.NewResourcePage("/{record}/history"),
	}), nil
}
```

## Customizing the save notification

When the record is created, Filament shows a **Created** [notification](../notifications/overview), which stays open through a redirect. Use `SuccessNotificationTitle()` to change its title:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewCreateAction().
	SuccessNotificationTitle(func(ctx *filament.Context) (string, error) {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return "", err
		}
		return "Created " + project.Name, nil
	})
```

<DynamicSetting language="go" methods="SuccessRedirectURL() SuccessNotificationTitle()" expressions="server" />

Use `SuccessNotification()` to customize the whole notification:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewCreateAction().
	SuccessNotification(func(ctx *filament.Context) (*filament.Notification, error) {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return nil, err
		}
		return filament.NewNotification().
			Title("Created " + project.Name).
			Body("Invite your team to start planning."), nil
	})
```

Use `WithoutSuccessNotificationTitle()` to turn the notification off.

## Lifecycle hooks

Hooks run code at points in the action's lifecycle:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewCreateAction().
	BeforeFormFilled(func(ctx *filament.Context) error {
		// Runs before the form fields are populated with their default values.
		return nil
	}).
	AfterFormFilled(func(ctx *filament.Context) error {
		// Runs after the form fields are populated with their default values.
		return nil
	}).
	BeforeFormValidated(func(ctx *filament.Context) error {
		// Runs before the form fields are validated when the form is submitted.
		return nil
	}).
	AfterFormValidated(func(ctx *filament.Context) error {
		// Runs after the form fields are validated when the form is submitted.
		return nil
	}).
	Before(func(ctx *filament.Context) error {
		// Runs before the form fields are saved to the database.
		return nil
	}).
	After(func(ctx *filament.Context) error {
		// Runs after the form fields are saved to the database, inside the transaction.
		return nil
	})
```

Return `filament.ErrActionFailed` from `After()` to roll back the write and keep the form open.

## Halting the creation process

Return `filament.Halt()` with a message to stop before saving and keep the draft open. Return `filament.ErrCancel` instead to close the modal.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewCreateAction().
	Before(func(ctx *filament.Context) error {
		if ctx.String("name") == "Reserved" {
			return filament.Halt("Choose another project name.")
		}
		return nil
	})
```

## Creating another record

**Create & create another** saves the record, then leaves the form open and resets it to its initial values.

### Modifying the create another action

Use `CreateAnotherAction()` to customize the button:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewCreateAction().
	CreateAnotherAction(func(action *actions.Action) *actions.Action {
		return action.Label("Save and add another")
	})
```

### Disabling create another

Pass `false` to `CreateAnother()` to remove the button:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewCreateAction().
	CreateAnother(false)
```

<DynamicSetting language="go" methods="CreateAnother()" expressions="browser" />

### Preserving data when creating another

Pass field names to `PreserveFormDataWhenCreatingAnother()` to keep their values in the next draft. A repeater keeps its rows:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewCreateAction().
	PreserveFormDataWhenCreatingAnother([]string{"status", "members"})
```

You may also pass a callback that returns the values to keep from the submitted data, keyed by field path:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewCreateAction().
	PreserveFormDataWhenCreatingAnother(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		return map[string]any{"status": data["status"]}, nil
	})
```

Filament never preserves hidden fields or passwords.

## Using a slide-over

To open a [slide-over](modals) instead of a dialog, configure the modal on the action:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewCreateAction().
	Modal(func(modal *filament.Modal) { modal.SlideOver(true) })
```

## Displaying the form on a page

Register a [create page](../resources/creating-records) to open the form from the list page instead of in a modal. The page uses the resource form by default. Register a create action to customize the page's form, hooks, notification or redirect.

To create only one record when the same submission reaches the server twice, in the modal or on the page, make the registered action [`Retryable(true)`](../resources/creating-records#retrying-a-submission-safely). A modal that [requires approval](approvals) doesn't retry, but API calls to the action still do.

To display the form directly on another page, add `button.GetForm()` to the page's content. Supply `Model[models.Project]()` and `Schema()` on the action or use a shared action from `actions.Lookup()`. An embedded form doesn't support `Retryable(true)`.

## Running the action without a page

Without a resource, give the action a schema and pass the model type to `RunRecord()`. Use `AuthorizeUsing()` to check the signed-in caller's permission. Standalone actions don't inherit policies from resources for the same model.

```go
import (
	"context"
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func CreateProject(ctx context.Context, name string, authorize func(*filament.Context) error) (*models.Project, error) {
	return actions.NewCreateAction().
		AuthorizeUsing(authorize).
		Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		RunRecord[models.Project](ctx, map[string]any{"name": name})
}
```

Use `Model[models.Project]()` when placing this action on a page without a resource. For a [shared action](overview#sharing-an-action-across-interfaces), call `button.RunCreate(ctx, projects, data)` on the registered definition or a button returned by `actions.Lookup()`.
