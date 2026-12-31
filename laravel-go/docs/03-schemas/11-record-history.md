---
title: Record history
---

## Tracking changes

Record history shows which fields changed, when, who changed them and why. You can use it without real-time updates or discussions.

Register the history package in `laravel.Options.Packages` for your application and workers. Use `Fields()` to keep values and `WithoutValues()` to record that a field changed without keeping either value:

```go
import (
	"github.com/filamentphp/filament-laravel-go/history"
	laravel "go.laravel.com"

	"app/models"
)

laravel.Options{
	Packages: []laravel.Package{
		history.New().
			Observe(history.NewTracking[models.Project]().
				Fields("name").
				WithoutValues("budget")),
	},
}
```

Run the package's `filament_history` migration on each database where you track records. Select the same configured connection on the request and write contexts, not just inside a subject resolver. Go models don't retain their connection.

`WithoutValues()` takes precedence if you list a field in both places. Changing this setting hides previously recorded values from the timeline without erasing them from storage.

To track only some records, use `When()`. Filament checks the record at the time of each write:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/history"

	"app/models"
)

history.NewTracking[models.Project]().
	Fields("name").
	When(func(ctx context.Context, record *models.Project) (bool, error) {
		return record.OrganizationID != 0, nil
	})
```

On the package returned by `history.New()`, `GetTracking[models.Project]()` returns the current settings or `nil` for an unregistered model. `GetFields()` includes the names returned by `GetFieldsWithoutValues()`.

## Showing a record's history

Add `history.Record()` to a [timeline](timeline) with an existing `Project` as its [subject](../forms/subjects). Pass the [resource](../resources/overview) instance registered on the current panel:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

func ProjectActivity(projects *filament.Resource[models.Project]) *schemas.Timeline {
	return schemas.NewTimeline().
		Sources([]filament.TimelineSource{history.Record(projects)})
}
```

Filament checks the current tenant, resource, record and readable attributes on every request, including when loading older entries or following a link. An entry with no readable changes disappears, including its actor and reason. A missing value appears as unavailable, distinct from `nil` or an empty string.

On a shared database, history follows the record when it moves between tenants. Restrict history access if the new tenant shouldn't see earlier changes, and don't reuse record IDs.

Keep the model's package path, type name, connection name, database name, table name and primary key stable. Changing any of them disconnects the record from its earlier history. Moving the database to another server keeps it.

### Showing new entries as they're recorded

Call `Realtime(true)` to add new entries to the top of the timeline after each change commits. [Observe the model](realtime#observing-model-changes) to signal its changes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

func LiveProjectActivity(projects *filament.Resource[models.Project]) *schemas.Timeline {
	return schemas.NewTimeline().
		Sources([]filament.TimelineSource{history.Record(projects).Realtime(true)})
}
```

Filament reads the new entries for each viewer with the same access checks, and removes the timeline if the viewer loses access. [Reported changes](#reporting-writes-that-bypass-model-events) also refresh the timeline.

<DynamicSetting language="go" methods="Realtime()" expressions="none" />

## Restricting access to history

Use `AuthorizeUsing()` to require additional permission. The callback receives the freshly loaded record:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/history"
	"go.laravel.com/auth"

	"app/models"
)

func ProjectHistory(projects *filament.Resource[models.Project]) filament.TimelineSource {
	return history.Record(projects).
		AuthorizeUsing(func(ctx *filament.Context, record *models.Project) error {
			user := auth.User[models.User](ctx)

			return auth.Allow(user != nil && user.IsAdmin)
		})
}
```

## Restoring previous values

History is read-only by default. To offer **Restore previous values**, pass the name of a [shared action](../actions/overview#sharing-an-action-across-interfaces) registered on the resource to `RecoveryAction()`:

```go
import (
	"context"
	"strings"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/web"

	"app/models"
)

type UpdateProject struct {
	Name string `json:"name"`
}

func updateProject(ctx context.Context, project *models.Project, input UpdateProject) (*models.Project, error) {
	user := auth.User[models.User](ctx)
	if err := auth.Allow(user != nil && user.IsAdmin); err != nil {
		return nil, err
	}
	if strings.TrimSpace(input.Name) == "" || utf8.RuneCountInString(input.Name) > 100 {
		var invalid validation.Errors
		invalid.Add("name", "Enter a name of at most 100 characters.")

		return nil, &web.InputError{Fields: invalid}
	}

	return project, model.Update(ctx, project, db.Values{"name": input.Name})
}

var update = actions.NewAction("update").
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true).
			MaxLength(100),
	}).
	Handler(updateProject)

var projects = filament.NewResource[models.Project]().
	Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
	Actions(update)

var timeline = schemas.NewTimeline().
	Sources([]filament.TimelineSource{
		history.Record(projects).
			RecoveryAction("update"),
	})
```

Place `timeline` on the project subject. Use a fixed schema with one field per scalar attribute. Match the handler's struct JSON names or string-keyed map keys to the columns. Exclude the record key, layouts, relationships, collections, uploads and passwords. Keep numbers within JavaScript's safe integer range.

The user reviews retained values and chooses which to keep if a field changed again. Every action field must remain readable and editable with both saved and proposed values.

Use `WithoutRecoveryAction()` to make the history read-only again.

### Requiring approval to restore values

If the action [requires approval](../actions/approvals), confirmation requests approval instead of changing the record, unless the user may run the action directly. The request stores only the selected, retained changes. Reviewers need access to both the history and the request.

The requester confirms the approved values in the history. If any input to the action has changed, they need fresh approval. If [the reviewer applies changes](../actions/approvals#letting-the-reviewer-apply-changes), they resolve conflicts and confirm the restore instead. History records both people.

### Saving restored values in the handler

Filament validates the fields and passes the selected previous values and the latest saved values for all other inputs to the handler. As with `Run()`, UI hooks and rate limits don't run. Enforce authorization and application rules in the handler.

Update the locked record once using the handler's context and [report writes that bypass model events](#reporting-writes-that-bypass-model-events). Both versions must satisfy `When()`.

Save the confirmed values exactly. Apart from automatic timestamps, changes to other fields cancel the restore. Use the history entry to identify the editor instead of updating `edited_by` in an observer.

The new `recovery` entry records the signed-in user as performer and the original entry's ID as its group. Restoring values doesn't undo external effects such as payments.

## Identifying the requester and the actor

For `model.Update()`, load the record with `LockForUpdate()` inside the writing transaction. Laravel uses the model's in-memory values as the previous values, so don't pass a model with unsaved edits. `model.Save()` locks and reads the previous row for you when history is registered.

Wrap related writes in `Run()` and use the callback's context for each write. For example, a buyer may request an import that a background process performs:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/history"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/models"
)

func ImportProject(ctx context.Context, project *models.Project, buyer *models.User, batch, name string) error {
	return history.NewChange("import").
		RequestedBy(buyer).
		PerformedBy(history.Process("project-import")).
		Group(batch).
		Reason("Updated the project from the supplier catalogue.").
		Run(ctx, func(ctx context.Context) error {
			return model.Update(ctx, project, db.Values{"name": name})
		})
}
```

Use `history.Agent("catalogue-assistant")` for an agent or `history.User(user)` for a person. A panel form save records the panel's signed-in user as the actor, with the source `panel`, unless it runs inside your own `Change`. Writes in `AfterSave()` and other work after the commit aren't part of it. Filament never assumes the signed-in user did any other write.

An [approved action](../actions/approvals#running-an-approved-action) records its requester as the actor, with the source `approval` and the approval request ID as the group. [Restoring previous values](#restoring-previous-values) keeps the `recovery` source and original entry ID even after approval. Outside a panel request, the entry has an actor only when a panel the resource is registered on knows the user. When [the reviewer applies changes](../actions/approvals#letting-the-reviewer-apply-changes), history records both the requester and the reviewer who performed the change.

`RequestedBy()` and `history.User()` default to the `web` guard. Use `RequestedByGuard("buyers")` or `history.User(user).WithGuard("staff")` to record a different guard.

Reuse the group ID for writes from the same import. Everyone who can see any change in an entry can see its source, group, reason and attribution, so keep restricted values out of that information.

## Reporting writes that bypass model events

Filament observes `model.Created` and `model.Updated`. It captures the time of each write and normally stores the entry after the outer transaction commits on the writing connection. Rolling back a savepoint discards its changes. A failure to store history after commit cannot undo the write.

When [restoring previous values](#restoring-previous-values), Filament saves the restored values and their history entry in the same transaction. If either fails, both roll back.

Report deletes explicitly. `model.Deleted` carries the model passed to `model.Delete()`, which may contain only an ID or unsaved values. Load the persisted record with `LockForUpdate()` in the authorized writing transaction before deleting it, then call `history.ReportChange(ctx, record, before, nil)` after the delete succeeds.

Muted events, bulk updates and deletes, raw SQL and writes outside the application need an explicit report. For each affected record, pass only the changed columns with their values before and after the write:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/history"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/model"

	"app/models"
)

func RenameProject(ctx context.Context, project *models.Project, name string) error {
	before := db.Values{"name": project.Name}
	if err := model.Update(event.Muted(ctx), project, db.Values{"name": name}); err != nil {
		return err
	}

	return history.ReportChange(ctx, project, before, db.Values{"name": project.Name})
}
```

Report inside the writing transaction or after a successful commit. Omit an unavailable value from the corresponding map. Don't report an observed write a second time.
