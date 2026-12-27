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

An [approved action](../actions/approvals#running-an-approved-action) records its requester as the actor, with the source `approval` and the approval request ID as the group. Outside a panel request, the entry has an actor only when a panel the resource is registered on knows the user. When [the reviewer applies changes](../actions/approvals#letting-the-reviewer-apply-changes), history records both the requester and the reviewer who performed the change.

`RequestedBy()` and `history.User()` default to the `web` guard. Use `RequestedByGuard("buyers")` or `history.User(user).WithGuard("staff")` to record a different guard.

Reuse the group ID for writes from the same import. Everyone who can see any change in an entry can see its source, group, reason and attribution, so keep restricted values out of that information.

## Reporting writes that bypass model events

Filament observes `model.Created` and `model.Updated`. It captures the time of each write and stores the entry after the outer transaction commits on the writing connection. Rolling back a savepoint discards its changes. A failure to store history after commit cannot undo the write.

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
