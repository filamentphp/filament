---
title: Actions
---

## Introduction

Use `RecordActions()` to add [actions](../actions/overview) to each row. A resource table supplies the record, form and access checks. The [edit action](../actions/edit) links to the resource's `edit` page if it has one, or opens a modal:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Columns(tables.NewTextColumn("name")).
	RecordActions(actions.NewEditAction())
```

Use `URL()` to provide a different destination or `Modal()` to open a dialog instead. For a table with its own query, supply the form and authorization on the action:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/model"
)

type Project struct {
	ID     int64
	Name   string
	Owner  string
	Status string
}

tables.NewTable().
	Query[Project](func(ctx *filament.Context) (*model.Builder[Project], error) {
		query, err := ctx.NewQuery[Project]()
		if err != nil {
			return nil, err
		}

		return query.WhereEq("owner", auth.ID(ctx)), nil
	}).
	Columns(tables.NewTextColumn("name")).
	RecordActions(
		actions.NewEditAction().
			AuthorizeUsing(func(ctx *filament.Context) error {
				project, err := ctx.Subject[Project]()
				if err != nil {
					return err
				}

				return auth.Allow(project.Owner != "" && project.Owner == auth.ID(ctx))
			}).
			Disabled(func(ctx *filament.Context) (bool, error) {
				project, err := ctx.Subject[Project]()
				return err == nil && project.Status == "archived", err
			}).
			Schema([]filament.Component{
				forms.NewTextInput("name").
					Required(true),
			}).
			SuccessNotificationTitle("Project updated"),
	)
```

Scope the table's source to records the user may see. On a resource table, actions also require permission to view the individual record.

The row's record takes precedence over `Record()` or `Subject()` on the action and `Subject()` on its group.

The `Query()` callback still receives the table's subject when Filament rechecks the row before saving. For example, on a project's task table, use `ctx.Subject[Project]()` in the query and `ctx.Subject[Task]()` in the row action.

When loading a [modal](../actions/modals) from the server or running an action, Filament looks up the record by key on the current page after applying the searches and filters. It checks access and the action's rules again.

If you set the query's connection with `On()`, use a custom action that writes through the same connection, for example `model.Update(archive.Context(ctx), project, values)`. Registered record handlers use the request connection and are unavailable on these rows.

After a successful write, Filament refreshes the table and any tab counts. It keeps the active tab, searches, sort order, applied filters, unfinished filter edits and, where possible, the current page.

Use `PushRecordActions()` to append actions. Calling `RecordActions()` again replaces the previous actions. Call it without arguments to remove them all.

## Grouping actions

Use an [action group](../actions/grouping-actions) to put less common actions in a dropdown. You may include actions [registered on the resource](../actions/delete):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func ProjectsTable[T any](projects *filament.Resource[T], archive *actions.Action) (*tables.Table, error) {
	remove, err := actions.Lookup(projects, "delete")
	if err != nil {
		return nil, err
	}

	return projects.GetTable().
		RecordActions(
			actions.NewActionGroup("more").
				Actions([]filament.Component{archive, remove}),
		), nil
}
```

## Positioning actions

Actions appear after the columns by default. Use `RecordActionsPosition()` to place them before the columns, `RecordActionsColumnLabel()` to set a heading and `RecordActionsAlignment()` to align the controls:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	RecordActionsPosition(filament.RecordActionsPositionBeforeColumns).
	RecordActionsColumnLabel("Actions").
	RecordActionsAlignment(filament.AlignmentStart)
```

Use `WithoutRecordActionsPosition()`, `WithoutRecordActionsColumnLabel()` or `WithoutRecordActionsAlignment()` to restore the corresponding default.

<DynamicSetting language="go" methods="RecordActionsPosition()" expressions="none" />

<DynamicSetting language="go" methods="RecordActionsColumnLabel() RecordActionsAlignment()" expressions="server" />

## Customizing ungrouped actions

Ungrouped actions appear as small links by default. Call `ModifyUngroupedRecordActionsUsing()` before adding actions to customize them together:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	ModifyUngroupedRecordActionsUsing(func(action *actions.Action) {
		action.Button()
	})
```

Use `WithoutModifyUngroupedRecordActionsUsing()` to stop customizing subsequent actions.

## Opening an action when a row is clicked

Pass the name of a record action to `RecordAction()` to run it when the user clicks the row or presses Enter on its button. A [record URL](overview#opening-records) takes precedence, so remove an inherited URL first:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func ProjectTable(table *tables.Table, edit *actions.Action) *tables.Table {
	return table.
		WithoutRecordURL().
		RecordActions(edit).
		RecordAction("edit")
}
```

The action may be inside a group. Return `""` from the callback for rows that shouldn't open an action, or use `WithoutRecordAction()` to remove the setting, including a [resource list page's default](../resources/listing-records#managing-records-in-dialogs). Action keyboard shortcuts apply only to the row with focus.

<DynamicSetting language="go" methods="RecordAction()" expressions="server" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Project struct {
	ID     int64
	Status string
}

tables.NewTable().
	RecordAction(func(ctx *filament.Context) (string, error) {
		project, err := ctx.Subject[Project]()
		if err != nil || project.Status == "archived" {
			return "", err
		}

		return "edit", nil
	})
```

## Using custom records

When you [supply your own records](overview#supplying-your-own-records), use stable keys and request a `filament.Record` instead of a model:

```go
import (
	"fmt"
	"net/url"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	RecordActions(
		actions.NewAction("view").
			URL(func(ctx *filament.Context) (string, error) {
				record, err := ctx.Subject[filament.Record]()
				if err != nil {
					return "", err
				}

				return "/projects/" + url.PathEscape(fmt.Sprint(record.Key)), nil
			}),
	)
```

Authorize the destination independently.

## Adding actions to the header

Use `HeaderActions()` to put actions or [action groups](#grouping-actions) beside the [table heading](overview#adding-a-heading-and-description). These actions run without a row. After a successful write, Filament refreshes the current page with its sort order and applied filters.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/model"
)

type Project struct {
	ID    int64
	Name  string
	Owner string
}

tables.NewTable().
	Heading("Projects").
	HeaderActions(
		actions.NewAction("create").
			Label("New project").
			AuthorizeUsing(func(ctx *filament.Context) error {
				return auth.Allow(auth.ID(ctx) != "")
			}).
			Schema([]filament.Component{
				forms.NewTextInput("name").
					Required(true),
			}).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
				project := &Project{Name: data["name"], Owner: auth.ID(ctx)}

				return nil, model.Create(ctx, project)
			})),
	)
```

On narrow tables, actions wrap below the heading. Use `HeaderActionsPosition()` to keep them below it at every width:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	HeaderActionsPosition(filament.HeaderActionsPositionBottom)
```

<DynamicSetting language="go" methods="HeaderActionsPosition()" expressions="none" />

Use `WithoutHeaderActionsPosition()` to restore the default, `filament.HeaderActionsPositionAdaptive`.

## Adding actions to the toolbar

Use `ToolbarActions()` to put actions or groups alongside the table controls. To use the validated, applied filters in an action that runs without a record or selection, call `AccessTableFilters(true)` and read `ctx.TableFilters()`. Unapplied edits don't affect the action:

```go
import (
	"cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/cache"
)

tables.NewTable().
	ToolbarActions(
		actions.NewAction("refreshTotals").
			AccessTableFilters(true).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				status, _ := ctx.TableFilters()["status"].(string)

				return nil, cache.Forget(ctx, "project-totals:"+cmp.Or(status, "all"))
			})),
	)
```

<DynamicSetting language="go" methods="AccessTableFilters()" expressions="none" />

Calling `HeaderActions()` or `ToolbarActions()` again replaces that list. Call either without arguments to clear the list, or use `PushHeaderActions()` or `PushToolbarActions()` to append actions instead.

## Running bulk actions

Use `ToolbarActions()` or `HeaderActions()` to place a bulk action on a [query](overview#displaying-records-from-a-query) or [resource table](overview#displaying-a-resource-table). `Action()` receives the selected models once, along with the validated form input. Use `struct{}` for an action without a form:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type Project struct {
	ID int64
	Name, Owner, Status string
}

tables.NewTable().
	Query[Project](func(ctx *filament.Context) (*model.Builder[Project], error) {
		return model.Query[Project]().WhereEq("owner", auth.ID(ctx)), nil
	}).
	Columns(tables.NewTextColumn("name")).
	ToolbarActions(
		actions.NewBulkAction("archive").
			Action(func(ctx *filament.Context, projects []Project, _ struct{}) error {
				for index := range projects {
					if err := model.Update(ctx, &projects[index], db.Values{"status": "archived"}); err != nil {
						return err
					}
				}

				return nil
			}),
	)
```

Restrict the query to records the user may act on. Filament rechecks the query, selection rules and any resource permissions before calling `Action()`. If no records remain, it skips the callback. Authorize the operation itself in the callback, or with [`AuthorizeIndividualRecords()`](#authorizing-each-selected-record).

To delete the selected records, use the [prebuilt delete bulk action](../actions/delete#deleting-selected-records).

On a resource table, give the inline bulk action a key that isn't already registered on the resource.

### Authorizing each selected record

Use `AuthorizeIndividualRecords()` to check each selected record. Records the user may not act on are reported as rejected and left out of the callback's records:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
)

type Project struct {
	ID     int64
	Owner  string
	Status string
}

actions.NewBulkAction("archive").
	AuthorizeIndividualRecords(func(ctx *filament.Context, record *Project) error {
		return auth.Allow(record.Owner == auth.ID(ctx))
	}).
	Action(func(ctx *filament.Context, projects []Project, _ struct{}) error {
		// ...
		return nil
	})
```

Return a Laravel `*auth.Denial` to deny a record. Any other error fails the run.

### Improving the performance of bulk actions

By default, Filament loads every selected record before calling `Action()`. Use `ChunkSelectedRecords()` to load them a few at a time and call `Action()` once for each chunk:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

type Project struct {
	ID     int64
	Status string
}

actions.NewBulkAction("archive").
	ChunkSelectedRecords(250).
	Action(func(ctx *filament.Context, projects []Project, _ struct{}) error {
		// ...
		return nil
	})
```

If a chunk's callback returns an error, its records are reported with that result. Records the callback doesn't reach after an unknown outcome are reported as unattempted.

### Running a registered action for each record

On a resource table, you may pass a registered [record action](../actions/overview#running-an-action-on-selected-records) to `actions.NewBulkAction()` instead:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

type Project struct {
	ID      int64
	OwnerID int64
	Name    string
	Status  string
}

var archive = actions.NewAction("archive").
	RecordHandler(func(ctx context.Context, project *Project) (*Project, error) {
		if err := auth.Allow(auth.User[models.User](ctx).ID == project.OwnerID); err != nil {
			return nil, err
		}
		project.Status = "archived"

		return project, model.Save(ctx, project)
	})

var projects = filament.NewResource[Project]().
	Actions(archive).
	Table(tables.NewTable().
		Columns(
			tables.NewTextColumn("name"),
			tables.NewTextColumn("status"),
		).
		ToolbarActions(actions.NewBulkAction(archive)))
```

The action appears when the user selects records. By default, Filament calls the handler once per record and shows each result, including records it couldn't process. Authorize the operation in the handler.

To process the selection in one transaction, register a [whole-selection handler](../actions/overview#running-one-handler-for-the-whole-selection) on the resource instead. Use [`MaxSelectableRecords()`](#limiting-the-number-of-selectable-records) to limit the table selection to 250 records or fewer.

Configure the confirmation and form on the bulk action itself. The user's input applies to every selected record.

Users can select individual rows, the current page or every matching record, then uncheck exceptions. Filament stores the selected keys in Laravel's cache for one hour. Use a cache shared by all application servers. New matches don't join the selection.

### Grouping bulk actions

Pass an `ActionGroup` to `ToolbarActions()` to display several bulk actions in a dropdown:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func WithActions(table *tables.Table, archive, restore filament.BulkActionHandler) *tables.Table {
	return table.ToolbarActions(
		actions.NewActionGroup("bulk").
			Actions([]filament.Component{
				actions.NewBulkAction(archive),
				actions.NewBulkAction(restore),
			}),
	)
}
```

### Disabling bulk actions for some rows

Use `CheckIfRecordIsSelectableUsing()` to decide which rows users may select. The callback receives the record's readable table attributes. Filament checks it again before running the action:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	CheckIfRecordIsSelectableUsing(func(ctx *filament.Context, record filament.Record) (bool, error) {
		return record.Attributes["status"] == "open", nil
	})
```

### Limiting the number of selectable records

Use `MaxSelectableRecords()` to set a limit across pages. With a limit of `1`, selecting a different record replaces the previous selection:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	MaxSelectableRecords(10)
```

<DynamicSetting language="go" methods="MaxSelectableRecords()" expressions="none" />

Selecting all matching records checks each record and caches every selected key. On large tables, set a limit so Filament can stop as soon as the selection exceeds it.

### Selecting records on the current page only

By default, users can select records across pages. Use `SelectCurrentPageOnly(true)` to clear the selection when the page or page size changes:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	SelectCurrentPageOnly(true)
```

<DynamicSetting language="go" methods="SelectCurrentPageOnly()" expressions="none" />

### Keeping selected records when filtering

Changing the filters, general search or an individual column search clears the selection by default. To keep the same records, including those outside the new results, use `DeselectAllRecordsWhenFiltered(false)`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	DeselectAllRecordsWhenFiltered(false)
```

<DynamicSetting language="go" methods="DeselectAllRecordsWhenFiltered()" expressions="none" />

If you also use `SelectCurrentPageOnly(true)`, only records still on the displayed page stay selected. Switching list tabs always clears the selection.

### Keeping selected records after a bulk action

Filament clears the selection after a bulk action finishes, even if some records failed. To keep it, use `DeselectRecordsAfterCompletion(false)`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

func KeepSelection(archive filament.BulkActionHandler) *actions.BulkAction {
	return actions.NewBulkAction(archive).
		DeselectRecordsAfterCompletion(false)
}
```

<DynamicSetting language="go" methods="DeselectRecordsAfterCompletion()" expressions="none" />
