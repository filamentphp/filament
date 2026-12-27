---
title: Actions
---

## Running bulk actions

Use `ToolbarActions()` to place a bulk action on a [resource table](overview#displaying-a-resource-table). Pass the [record action](../actions/overview#running-an-action-on-selected-records) registered on the resource to `actions.NewBulkAction()`:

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

The action appears when the user selects records. Filament calls the handler once per record and shows each result, including records it couldn't process. Authorize the operation in the handler.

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

Applying different filters clears the selection by default. To keep the same records, including those outside the new results, use `DeselectAllRecordsWhenFiltered(false)`:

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
