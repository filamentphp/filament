---
title: Overview
---

## Introduction

A table displays records from a [resource](../resources/overview), a [query](#displaying-records-from-a-query) or a [callback](#supplying-your-own-records). Use `Columns()` to choose which values to display and in which order:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Project struct {
	ID     int64
	Name   string
	Status string
	Active bool
}

func Projects() *filament.Resource[Project] {
	return filament.NewResource[Project]().
		Table(tables.NewTable().
			Columns(
				tables.NewTextColumn("name").
					Sortable(true),
				tables.NewTextColumn("status"),
			).
			Filters([]filament.ListFilter{
				filters.NewSelectFilter("status").
					Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
			}).
			DefaultSort("name").
			Paginated(10, 25)).
		List(filament.NewRecordList().
			DefaultPaginationPageOption(25)).
		Lists(map[string]*filament.RecordList{
			"active": filament.NewRecordList().
				Where("active", true),
		})
}
```

This example lets every caller read all projects. [Restrict the resource](../resources/overview#restricting-records) to the records the caller may see.

## Displaying a resource table

Register `Projects()` with `Resources()` on the panel, then add its `GetTable()` to a [page](../panels/pages), for example by registering `Overview(Projects())` with `Pages()`. To display a [named list](../resources/overview#defining-named-lists), use `GetTableForList()`:

```go
import "github.com/filamentphp/filament-laravel-go"

func Overview[T any](projects *filament.Resource[T]) *filament.Page {
	return filament.NewPage("overview").
		Content(filament.NewSchema(
			projects.
				GetTableForList("active"),
		))
}
```

The resource fills the table's `Query()` with the list's records from the resource registered on the current panel, so that panel's restrictions and tenancy apply. If the panel has no resource with the same slug and model type, the read fails. Use `panel.Resource("projects")` to retrieve the registered resource.

Naming a list doesn't add a page or tab. The table uses the resource slug as its key. Use `Key("active-projects")` to distinguish tables for the same resource on one page.

The returned table is an ordinary table, so a page may change any of its settings. Replacing its `Query()` replaces the resource's records.

### Inferring resource attributes and lists

By default, `Find()` and `Paginate()` return the attributes bound to the resource's columns. An explicit `Attributes()` replaces those attributes, even when empty. A resource table instead reads the attributes bound to its own columns, limited to the list's `Only()` selection.

The default list takes its `Only()` selection, filters, order and page sizes from the table. `List()` overrides individual settings, so the example still offers 10 and 25 records per page but starts at 25. Named lists inherit the resulting default unless you call `WithoutList()`.

### Filtering and sorting records

`Filters()` displays a select for `NewSelectFilter()` and a text input for `NewFilter()`. The resource's table settings also define its [filters, sorting](../resources/overview#filtering-and-sorting-a-list) and [page sizes](../resources/overview#setting-the-page-size) for `Paginate()` and the API. Changing them on a page's table affects only that table.

Users can open **Filters** and choose **Apply filters** to update the table. They can remove an applied filter from the toolbar or choose **Reset** to clear all filters.

When the surrounding form refreshes or saves, the table reloads the page, page size, sort and filters the user chose, and keeps their unfinished filter edits. If that reload fails, the table shows its initial page, page size, sort and filters. You can't enable [real-time updates](../schemas/realtime) on a table or on a layout containing it. Enable them on a sibling component or on the surrounding edit form.

If you embed `filters.Filter` or `filters.SelectFilter`, override `ResolveValue()` to validate or convert the caller's value. Whenever a default or named list amends inherited filters, implement `Clone() filament.ListFilter` on your custom filter to return a copy of the same concrete type, not the embedded filter.

Pass `ctx` through to `SelectFilter.ResolveValue()` to reuse the choices displayed by the select. Opening a record loads choices only for selected filters.

`Sortable(true)` makes an inferred attribute sortable. With explicit attributes, set `Sortable(true)` on the attribute instead. `Sortable(false)` on the column removes its sort control without changing an explicit attribute. An unreadable attribute has no column, filter or sort control.

## Customizing headings

Use `Label()` to replace the heading derived from a column name and `EmptyStateHeading()` to replace “No records”:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	Columns(
		tables.NewTextColumn("name").
			Label("Project"),
	).
	EmptyStateHeading("No matching projects")
```

<DynamicSetting language="go" methods="Label() EmptyStateHeading()" expressions="none" />

## Customizing the empty state

Use `EmptyState()` to customize the [empty state](../schemas/empty-states) shown when the table has no records. The callback receives `*filament.Context` and the table's default `EmptyState`, including the heading set by `EmptyStateHeading()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func ProjectsTable[T any](projects *filament.Resource[T]) *tables.Table {
	return projects.
		GetTable().
		EmptyState(func(ctx *filament.Context, emptyState *schemas.EmptyState) (filament.Component, error) {
			return emptyState.
				Heading("No matching projects").
				Description("Try changing the filters."), nil
		})
}
```

To replace the empty state, return another schema component from the callback or pass it directly:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func ProjectsTable[T any](projects *filament.Resource[T]) *tables.Table {
	return projects.
		GetTable().
		EmptyState(schemas.NewText("No matching projects."))
}
```

If the table is inside a form, use an action with a modal form to collect input. The empty state can't contain a nested form or fields bound to the surrounding form.

Use `WithoutEmptyState()` to remove a customization and restore the default empty state.

## Formatting a column

`FormatStateUsing()` changes the displayed value without changing the attribute or sort order:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("status").
	FormatStateUsing(func(ctx *filament.Context, state any) (any, error) {
		return strings.ToUpper(state.(string)), nil
	})
```

## Calculating column state

Use `State()` to display a fixed value or calculate one from the record. Return a string, number, boolean or `nil`. This column doesn't bind an attribute, so it doesn't add `reference` to the resource:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("reference").
	State(func(ctx *filament.Context, record filament.Record) (any, error) {
		return fmt.Sprintf("P-%v", record.Key), nil
	})
```

## Opening records

Use `RecordURL()` to make rows open a fixed URL or a URL calculated from the list record. Filament checks that the record is still on the selected page before calling your callback:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func ProjectsTable[T any](projects *filament.Resource[T]) *tables.Table {
	return projects.
		GetTable().
		RecordURL(func(ctx *filament.Context, record filament.Record) (string, error) {
			return fmt.Sprintf("/projects/%d", record.Key), nil
		})
}
```

Authorize access independently at the destination URL. Use `WithoutRecordURL()` to disable navigation, including a URL from the resource's table.

## Displaying records from a query

Pass a Laravel model builder to `Query()` to display records without registering a resource. Restrict the query to records the caller may see. Filament applies the table's filters, sorting and pagination to that selection:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

type Task struct {
	ID       int64
	Name     string
	Status   string
	IsPublic bool
}

tables.NewTable().
	Query[Task](model.Query[Task]().
		WhereEq("is_public", true)).
	Columns(
		tables.NewTextColumn("name").
			Sortable(true),
		tables.NewTextColumn("status"),
	).
	Filters([]filament.ListFilter{filters.NewFilter("status")}).
	DefaultSort("name").
	Paginated(10, 25)
```

<DynamicSetting language="go" methods="Query()" expressions="none" />

For request-specific restrictions, pass a callback. For example, if your middleware verifies project access and stores the current project ID in the session:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

type Task struct {
	ID        int64
	ProjectID int64
	Name      string
}

tables.NewTable().
	Query[Task](func(ctx *filament.Context) (*model.Builder[Task], error) {
		return model.Query[Task]().
			WhereEq("project_id", ctx.Request().Session().Get("project-id")), nil
	}).
	Columns(tables.NewTextColumn("name"))
```

Use `DefaultSort()` instead of ordering the query. Leave limits and offsets to the table and use `Records()` for unions or custom pagination.

Calling `Query()` again replaces the previous query. Use `WithoutQuery()` before switching to `Records()`.

## Supplying your own records

Use `Records()` instead of a resource or `Query()` to supply records from your application. Return only records the caller may see, each with a unique, stable string or integer key:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Key("recent").
	Columns(tables.NewTextColumn("name")).
	Records(func(ctx *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{
			{Key: "p7", Attributes: map[string]any{"name": "Oak"}},
		}, nil
	})
```

Apply the filters and ordering in `options` before returning records. If you set `Paginated()` or `PaginationPageOptions()`, apply `options.Page` and `options.PerPage` too and return `(*pagination.Paginator[filament.Record], error)` from `go.laravel.com/pagination` with the total before pagination.

Use `WithoutRecords()` to remove the callback before switching to `Query()`.

## Creating a custom column

Embed `ColumnBase` and use the same type name as your [React renderer](../../../ui/docs/11-custom-columns.md). For example, replace `tables.NewTextColumn("status")` with `NewStatusColumn("status")`:

```go
import "github.com/filamentphp/filament-laravel-go"

type StatusColumn struct {
	filament.ColumnBase[*StatusColumn]
}

var _ filament.Column = (*StatusColumn)(nil)

func NewStatusColumn(name string) *StatusColumn {
	column := &StatusColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "status-column", name)

	return column
}
```

To supply extra props, implement `Props(ctx *filament.Context, state any) (map[string]any, error)` on your column. `Props()` receives the formatted Go value. For example, `uint64(9007199254740993)` stays a `uint64` in `Props()`, while the React renderer receives `state` as the exact string `"9007199254740993"`.
