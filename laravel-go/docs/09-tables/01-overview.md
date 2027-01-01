---
title: Overview
---

## Introduction

If you want to share a callback's records, list choices and access checks with other views or an API, use a [resource backed by a data source](../resources/data-sources#using-a-source-as-a-resource).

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

Use a [text column](text-column) to format values, an [icon column](icon-column) to show a status or boolean as an icon, a [color column](color-column) to show color swatches, and an [image column](image-column) to show avatars and thumbnails. To let users change values directly in the table, use a [checkbox column](checkbox-column) for a boolean or a [select column](select-column) to choose from options.

Use [`RecordActions()`](actions) to add actions to each row, such as editing or deleting a project.

## Displaying a resource table

[Add a list page](../resources/listing-records) to `Projects()` before registering the resource with `Resources()` on the panel. Alternatively, place its `GetTable()` on a [custom page](../panels/pages). To display a [named list](../resources/overview#defining-named-lists), use `GetTableForList()`:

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

Naming a list doesn't add a page or tab. The default list's table uses the resource slug as its key, and a named list's table adds a colon and the list name, such as `projects:active`. Use `Key("active-projects")` to set another key, such as to show the same list twice on one page.

The returned table is an ordinary table, so a page may change any of its settings. Replacing its `Query()` replaces the resource's records.

### Inferring resource attributes and lists

By default, `Find()` and `Paginate()` return the attributes bound to the resource's columns. An explicit `Attributes()` replaces those attributes, even when empty, and limits what the resource table may read.

For `Paginate()`, the default list takes its `Only()` selection, filters, model column order and page sizes from the table. `List()` overrides individual settings, so the example still offers 10 and 25 records per page but starts at 25. Named lists inherit the resulting default unless you call `WithoutList()`.

The [HTTP API](../resources/api) uses the resource's declared attributes and list settings independently of the table.

### Displaying data from relationships

Use dot notation to display a single value from a `belongs_to` or `has_one` relationship, or a list of values from a `has_many` or `belongs_to_many` relationship. On a [query table](#displaying-records-from-a-query), supply the related model types with `Relationships()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

type Task struct {
	ID, ProjectID int64
	Title string
}

type Project struct {
	ID int64
	Tasks []Task `model:"has_many"`
}

tables.NewTable().
	Query[Project](model.Query[Project]()).
	Relationships(filament.NewRelationship[Task]("tasks")).
	Columns(
		tables.NewTextColumn("tasks.title").
			Searchable(true),
		tables.NewTextColumn("tasks_count").
			Counts("tasks"),
	)
```

Scope each direct relationship to the records the caller may see, including [tenant ownership](../panels/tenancy) for tenant-specific models.

A list holds one value per related record, including blank ones, so a [`State()` callback](#loading-attributes-for-a-calculation) can pair fields of the same record. Text columns leave blank items out.

On a resource table, declare the relationships on the resource instead. Other related columns stay blank:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Owner struct {
	ID int64
	Name string
}

type Task struct {
	ID, ProjectID, Hours int64
	Title string
}

type Project struct {
	ID, OwnerID int64
	Name string
	Owner *Owner `model:"belongs_to"`
	Tasks []Task `model:"has_many"`
}

func Projects() *filament.Resource[Project] {
	return filament.NewResource[Project]().
		Relationships(
			filament.NewRelationship[Owner]("owner"),
			filament.NewRelationship[Task]("tasks"),
		).
		Table(tables.NewTable().
			Columns(
				tables.NewTextColumn("name"),
				tables.NewTextColumn("owner.name"),
				tables.NewTextColumn("tasks.title"),
				tables.NewTextColumn("tasks_count").
					Counts("tasks"),
			))
}
```

Use the relationship's `scope` tag to exclude soft-deleted rows with `WhereNull("deleted_at")` or restrict links on a join table. For example, if the `editors` scope uses `WhereEq("memberships.role", "editor")`, both `editors.name` and `Counts("editors")` include only editors of the current project.

If you set `Attributes()` explicitly, include `owner.name`, `tasks.title` and `tasks_count` to display them in the table. `Find()` and `Paginate()` omit these display values.

The HTTP API ignores dotted names and reads `tasks_count` from the model independently of the table. If it's only a table aggregate, exclude it from lists and lookups with the [API's `Only()`](../resources/api#choosing-attributes-and-lists).

`Relationships()` also accepts a `func(context.Context) ([]filament.Relationship, error)`. Use `WithoutRelationships()` to remove all declarations.

#### Counting relationships

`Counts("tasks")` counts tasks without loading them. To count only open tasks, add conditions to the related query using `CountsWhere()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

type Task struct {
	ID, ProjectID int64
	Open bool
}

var openTasks = tables.NewTextColumn("open_tasks_count").
	CountsWhere("tasks", func(ctx *filament.Context, query *model.Builder[Task]) *model.Builder[Task] {
		return query.WhereEq("open", true)
	})
```

Pass the same callback as the last argument to `ExistsWhere()`, `SumWhere()`, `AvgWhere()`, `MinWhere()` or `MaxWhere()`. Use the model type registered with `NewRelationship()`. Its conditions apply in addition to the relationship's own constraints and tenant scope.

#### Determining relationship existence

Use `Exists("tasks")` to check whether the project has any tasks.

#### Aggregating relationships

Use `Avg()`, `Max()`, `Min()` or `Sum()` to summarize a numeric column:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("tasks_sum_hours").
	Sum("tasks", "hours")
```

<DynamicSetting language="go" methods="Counts() Exists() Avg() Max() Min() Sum()" expressions="none" />

You may allow `tasks_sum_hours` in `Attributes()` without listing `tasks.hours`. If you declare `tasks.hours` too, Filament omits the summary when that attribute or its group is unreadable, or the attribute has an `AuthorizeView()` callback.

Each column displays one aggregate. The last aggregate replaces the previous one, including its conditions. Use `WithoutAggregate()` to restore the column's attribute binding.

### Filtering and sorting records

Use [filters](filters) to display a checkbox or custom form with `NewFilter()`, a [select](select-filters) with `NewSelectFilter()` or a text input with `NewTextFilter()`. The resource's table settings also define its [filters, sorting](../resources/overview#filtering-and-sorting-a-list) and [page sizes](../resources/overview#setting-the-page-size) for `Paginate()`. Changing them on a page's table affects only that table.

By default, users open **Filters** and choose **Apply filters** to update the table. You may [change the layout](filters#positioning-filters) or [apply changes immediately](filters#applying-filters-as-users-edit).

When the table or its surrounding layout refreshes, Filament keeps the current position, page size, searches, sort, applied filters and unfinished filter edits. If the current page disappears, counted pagination loads the last remaining page; simple and cursor pagination return to the first page without counting. If the server rejects the table settings, Filament restores the initial settings.

If you embed `filters.TextFilter` or `filters.SelectFilter`, override `ResolveValue()` to validate or convert the caller's value. Whenever a default or named list amends inherited filters, implement `Clone() filament.ListFilter` on your custom filter to return a copy of the same concrete type, not the embedded filter.

Pass `ctx` through to `SelectFilter.ResolveValue()` to reuse the choices displayed by the select. Opening a record loads choices only for selected filters.

`Sortable(true)` makes the column sortable in the table. Use `Sortable(false)` on the column to hide sorting in the table.

### Sorting by related values

Use `Sortable(true)` to order records by a related value or an aggregate:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("owner.name").
	Sortable(true)

tables.NewTextColumn("tasks_count").
	Counts("tasks").
	Sortable(true)
```

For a list such as `tasks.title`, Filament uses the lowest readable value in both directions. Related sorts apply to tables and their exports, not to `Paginate()` or the HTTP API. Use counted or simple pagination.

Any `AuthorizeView()` callback on the related attribute or aggregate disables built-in sorting and searching for that value, even if it allows access without a record.

### Customizing how a column sorts

Pass a slice to `Sortable()` to sort by several database columns in order:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("status").
	Sortable([]string{"status", "name"})
```

On a related column such as `organization.name`, `Sortable([]string{"email"})` sorts by `organization.email`, not the parent record's `email`. Allow each related path in `Attributes()` and the list's `Only()` if you set them.

You may also use `SortableQuery()` to change the ordering after Filament applies the filters and searches:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/models"
)

tables.NewTextColumn("status").
	SortableQuery(func(ctx context.Context, query *model.Builder[models.Project], direction db.Direction) *model.Builder[models.Project] {
		return query.OrderByDirection("status", direction).
			OrderBy("name")
	})
```

To make the query conditional, call `Sortable()` with a `func(ctx context.Context) (bool, error)` before `SortableQuery()`.

To reuse an ordering, define a [named sort](../resources/overview#defining-a-named-sort) with `SortQuery()` on the resource list or the table. A matching column uses it unless you give the column its own sort fields or query. If no column matches, users can choose it from **Sort by**.

Use `DefaultSort("status_then_name").DefaultSortDirection(db.Desc)` on the table to apply that ordering until the user selects another sort. Use `WithoutDefaultSort()` to restore ascending key order.

With cursor pagination, you may map a column to one stored model field, such as `Sortable([]string{"name"})`. For multiple fields, custom queries or named sorts, use counted or simple pagination instead.

### Using simple pagination

By default, Filament counts the matching records and displays numbered pages. Use `filament.PaginationModeSimple` to skip the count and show **Previous** and **Next** instead:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Columns(tables.NewTextColumn("name")).
	PaginationMode(filament.PaginationModeSimple)
```

### Using cursor pagination

Simple pagination still skips the records on earlier pages. To start at the last record you saw, use `filament.PaginationModeCursor` and index the sort column and primary key together:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Columns(tables.NewTextColumn("name")).
	PaginationMode(filament.PaginationModeCursor)
```

<DynamicSetting language="go" methods="PaginationMode()" expressions="none" />

Pass `filament.PaginationModeDefault` to `PaginationMode()` to count records or use `WithoutPaginationMode()` to clear the current setting and restore the [inherited mode](../resources/overview#choosing-a-pagination-mode).

## Reordering records

Use `Reorderable()` to let signed-in users drag records into order. Pass the name of an integer column to store the position. To display that order outside reordering mode, include the column and use `DefaultSort()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	Columns(tables.NewTextColumn("sort"), tables.NewTextColumn("name")).
	Reorderable("sort").
	DefaultSort("sort")
```

Choose **Reorder records** to start. Drag a handle or click it to move a record up or down. With a handle focused, press Space to pick up the record, use the arrow keys to move it, then press Space to drop it or Escape to cancel.

Each move saves immediately. **Finish reordering records** restores the previous sort and grouping.

Filament numbers the full list from 1. Use `ReorderableDirection(db.Desc)` to put the highest position first, or `WithoutReordering()` to remove reordering.

### Authorizing reordering

Use the resource's `AuthorizeReorderUsing()` policy to control who can reorder records. You can also use `ReorderableCondition()` or restrict access with `AuthorizeReorder()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"

	"app/models"
)

tables.NewTable().
	Columns(tables.NewTextColumn("name")).
	Reorderable("sort").
	AuthorizeReorder(func(ctx *filament.Context) error {
		user := auth.User[models.User](ctx)
		return auth.Allow(user != nil && user.IsAdmin)
	})
```

<DynamicSetting language="go" methods="Reorderable() ReorderableCondition() ReorderableDirection() AuthorizeReorder()" expressions="none" />

Use `ReorderableCondition(true)` to remove the condition and `ReorderableDirection(db.Asc)` to restore ascending order.

Filament reloads the records in the current scope before saving. It rejects the entire move if the order has changed or the user can't view and update every resource record in it. For a standalone `Query()`, use the request connection and restrict the query to records the user can change.

### Enabling pagination while reordering

By default, reordering shows all matching records. Use `PaginatedWhileReordering(true)` to restrict moves to the current page. Cursor pagination switches to simple pagination while reordering:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	Reorderable("sort").
	PaginatedWhileReordering(true)
```

<DynamicSetting language="go" methods="PaginatedWhileReordering()" expressions="none" />

Filters, searches and tabs stay active. When reordering a subset, Filament reuses its positions and leaves other records alone. For example, dragging a record from position 12 to the top of a filtered list with positions 4, 8 and 12 leaves position 6 unchanged. Give each record a distinct integer position.

### Customizing the reorder trigger action

Use `ReorderRecordsTriggerAction()` to customize the button that starts and finishes reordering:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Reorderable("sort").
	ReorderRecordsTriggerAction(func(ctx *filament.Context, action *actions.Action, active bool) {
		label := "Prioritize"
		if active {
			label = "Done"
		}

		action.Button().
			Label(label)
	})
```

The callback receives an isolated copy of the current context. You may return a `*actions.Action` to replace the button or use `WithoutReorderRecordsTriggerAction()` to restore the default icon button.

### Customizing how the order is saved

To replace the default update, use a [shared action without a record](../actions/overview#registering-an-action-without-a-record). This example assumes the resource already registers `prioritize` with an `InputHandler()` that accepts `Order`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Order struct {
	Order     []string `json:"order"`
	Positions []int    `json:"positions"`
}

func Priorities[T any](projects *filament.Resource[T]) (*tables.Table, error) {
	action, err := actions.Lookup(projects, "prioritize")
	if err != nil {
		return nil, err
	}

	return projects.GetTable().
		Reorderable("sort").
		ReorderRecordsUsing(action), nil
}
```

The handler receives the displayed keys in `Order` and their new integer positions at the same indexes in `Positions`. Call the original handler outside the table with `prioritize.Run(ctx, projects, Order{Order: []string{"8", "3"}, Positions: []int{1, 2}})`. Authorize and validate the input in the handler for callers outside the table.

Use `WithoutReorderRecordsUsing()` to restore the default model update.

Use `BeforeReordering()` and `AfterReordering()` to run code around either save. Both callbacks take `func(ctx *filament.Context, order []string) error`. For model queries, an error in either hook rolls back the transaction.

Use `WithoutBeforeReordering()` or `WithoutAfterReordering()` to remove one hook without affecting the other.

With [custom records](#supplying-your-own-records), supply a save action and restrict the records to those the user can change. When `options.IsReordering` is true, return records in the requested order, including their positions for partial lists.

If your `Records()` callback returns a paginator, use `options.Page` and `options.PerPage` when `options.IsPaginated` is true. Otherwise, return all matches on page 1.

## Arranging columns

Use a [responsive layout](layout) to stack values on mobile, arrange columns side by side or collapse extra details.

## Searching records

Use `Searchable(true)` on a column to include it in the table search. Add `SearchableIsIndividual(true)` to display a search field below its heading. Use `SearchableIsGlobal(false)` to search that column only from its own field:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	Columns(
		tables.NewTextColumn("number").
			Searchable(true).
			SearchableIsIndividual(true),
		tables.NewTextColumn("city").
			Searchable(true),
		tables.NewTextColumn("status").
			Searchable(true).
			SearchableIsIndividual(true).
			SearchableIsGlobal(false),
	)
```

<DynamicSetting language="go" methods="Searchable()" expressions="none" />

Each search must match, along with any filters. Changing a search returns to the first page in the current order. The table keeps searches when you change pages or refresh it. Users can remove each search separately in the toolbar.

Configure [API searches](../resources/api#searching-and-sorting-by-attribute) separately. To prevent searches from revealing a hidden value, [deny access to its attribute](../resources/attributes#restricting-access-to-an-attribute) without a record too. For ordinary model fields, table searches check this decision even for a column built with a name, without changing how the column displays or sorts.

### Searching related values

Use `Searchable(true)` on a [related column](#displaying-data-from-relationships) to match any readable value in a list or the result of an aggregate:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("tasks.title").
	Searchable(true)

tables.NewTextColumn("tasks_count").
	Counts("tasks").
	SearchableIsIndividual(true).
	SearchableIsGlobal(false)
```

Scope the relationship to the records the user may search. The same [access restrictions](#sorting-by-related-values) apply to related searches and sorts.

### Searching other database columns

Pass a column name or a slice to search different values from the one displayed. Use `Searchable()` on the table to include additional columns without displaying them:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	Columns(
		tables.NewTextColumn("name").
			Searchable([]string{"first_name", "last_name"}),
	).
	Searchable([]string{"email"})
```

On `organization.name`, `Searchable("email")` searches `organization.email`. A dotted path such as `Searchable("tasks.title")` names its own relationship. On the table itself, `Searchable([]string{"email"})` searches the parent record's `email`.

Use `Searchable(false)` on the table to disable the general search while keeping individual searches.

### Searching for a phrase

Each word must match at least one of the searchable values. Users may quote a phrase, such as `"New York"`. `%` and `_` match literally. Each field accepts up to 1,000 characters. With more than 50 words, Filament matches the entire search as one phrase.

Use `SplitSearchTerms(false)` to always match the whole phrase. Individual searches inherit this setting unless you use `SplitIndividualSearchTerms()` on the column:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	Columns(
		tables.NewTextColumn("name").
			Searchable(true).
			SearchableIsIndividual(true).
			SplitIndividualSearchTerms(true),
	).
	SplitSearchTerms(false)
```

<DynamicSetting language="go" methods="SplitSearchTerms() SplitIndividualSearchTerms()" expressions="none" />

### Customizing the search query

Use `SearchableQuery()` to match each word differently for one column. You may also call `SearchableQuery()` on the table to add another way to match each word:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

type Order struct {
	ID int64
	Number string
}

tables.NewTextColumn("number").
	SearchableQuery[Order](func(ctx context.Context, query *model.Builder[Order], search string) *model.Builder[Order] {
		return query.WhereEq("number", search)
	})
```

To replace the entire general search, use `SearchUsing()`. It receives the unsplit search, leaving individual searches and filters in place. For example, with a full-text index on `description`:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type Order struct {
	ID int64
	Description string
}

tables.NewTable().
	Searchable(true).
	SearchUsing[Order](func(ctx context.Context, query *model.Builder[Order], search string) *model.Builder[Order] {
		return query.WhereFullText(db.FullText{Columns: []string{"description"}, Terms: search})
	})
```

Only search values the user may access in your custom query.

### Customizing the search input

Use `SearchPlaceholder()` to change the general search placeholder. `SearchDebounce()` changes the delay after typing from 500 milliseconds:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	SearchPlaceholder("Search orders").
	SearchDebounce(750 * time.Millisecond)
```

Use `SearchOnBlur(true)` to wait until the user leaves a field instead. Pressing Enter searches immediately.

<DynamicSetting language="go" methods="SearchPlaceholder() SearchDebounce() SearchOnBlur()" expressions="none" />

## Refreshing live lists

[Observe the resource model](../schemas/realtime#observing-model-changes) and enable `Realtime(true)` on each table that should refresh. This example assumes the resource defines `open` and `closed` lists filtered by status. When a project closes, both lists refresh their records and counts, even if the project was on another page or the closed list was empty:

```go
import "github.com/filamentphp/filament-laravel-go"

func ProjectLists[T any](projects *filament.Resource[T]) []filament.Component {
	return []filament.Component{
		projects.GetTableForList("open").
			Realtime(true),
		projects.GetTableForList("closed").
			Realtime(true),
	}
}
```

Filament rechecks access to the resource list on subscription and refresh. Subscribers can tell when the model changes within their tenant, even for records they can't see. Shared resources expose model-wide activity.

Automatic tenant routing requires a direct `belongs_to` relationship to the tenant's primary key. Load the tenant key before transferring a record. Delete a freshly loaded model without changing its tenant key.

For [custom records](#supplying-your-own-records), include the tenant ID in the application-wide subject key. Use `SubjectKey("shipments.7")` if everyone with access to the page may know when tenant 7's shipments change.

Otherwise, check access in `SubjectKey()`. In either case, return only authorized records from `Records()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func Shipments(
	loadShipments func(*filament.Context, filament.ListOptions) ([]filament.Record, error),
	authorizeShipments func(*filament.Context, int) error,
) *tables.Table {
	return tables.NewTable().
		Key("shipments").
		Columns(tables.NewTextColumn("status")).
		Records(loadShipments).
		SubjectKey(func(ctx *filament.Context) (string, error) {
			return "shipments.7", authorizeShipments(ctx, 7)
		}).
		Realtime(true)
}
```

Once the changes are available, call `realtime.BroadcastChange(ctx, "shipments.7")` [with the same key](../schemas/realtime#refreshing-data-from-an-api). A separate count or summary can listen to the same key. For sources without change notifications, use [polling](../schemas/polling) instead.

Filament combines nearby changes and refreshes on reconnect. If the connection drops or a refresh fails temporarily, users see an [out-of-date notice](../schemas/realtime#recovering-missed-updates) and can choose **Try again** without losing the previous results. Filament removes the list if access is refused.

## Adding a heading and description

Use `Heading()` to name the table and `Description()` to add supporting text. The heading defaults to an `h2`. If the table sits inside a section with an `h2`, use `HeadingLevel()` to make it an `h3`:

```go
import (
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Heading("Open tasks").
	Description("Tasks awaiting review.").
	HeadingLevel(schemas.HeadingLevelH3)
```

<DynamicSetting language="go" methods="Heading() Description() HeadingLevel()" expressions="browser" />

Use `WithoutHeading()` or `WithoutDescription()` to remove an inherited heading or description.

You may also add [actions to the header or toolbar](actions#adding-actions-to-the-header).

## Replacing the header and footer

Use `Header()` to replace everything above the records, or `Footer()` to replace the pagination area below them. Each accepts a schema of ordinary components and table controls. Use `NewToolbar()` to arrange controls in a row:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Heading("Open tasks").
	Searchable([]string{"name"}).
	HeaderActions(
		actions.NewAction("create").
			URL("/tasks/create"),
	).
	Header(filament.NewSchema(
		tables.NewToolbar(
			tables.NewHeading(),
			tables.NewHeaderActions(),
		).
			AlignBetween(),
		tables.NewToolbar(tables.NewSearch()),
	)).
	Footer(filament.NewSchema(
		schemas.NewText("Only open tasks are listed."),
		tables.NewPagination(),
	))
```

<DynamicSetting language="go" methods="Header() Footer()" expressions="none" />

If the table is inside a form, use an action with a modal form to collect input. The header and footer can't contain a nested form or fields bound to the surrounding form.

`NewHeading()` includes the description. You may also place `NewToolbarActions()`, `NewSelectionIndicator()`, `NewReorderRecordsTrigger()`, `NewReorderingIndicator()`, `NewGrouping()`, `NewSorting()`, [`NewFilters()`](filters#displaying-filters-in-multiple-places), `NewFilterIndicators()` and `NewColumnManager()` from `tables`. Each control appears only when the table can use it.

Pass `filament.NewSchema()` to hide an area. Use `WithoutHeader()` or `WithoutFooter()` to restore its default layout.

## Customizing headings

Filament generates each column heading from its name. For example, `tasks_count` becomes “Tasks count” and `owner.name` uses the relationship name, “Owner”.

Use `Label()` to change a column heading and `EmptyStateHeading()` to replace the empty state's heading. It defaults to “No records”, or “No” followed by the resource's plural model label, such as “No projects”:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	Columns(
		tables.NewTextColumn("name").
			Label("Project"),
	).
	EmptyStateHeading("No matching projects")
```

<DynamicSetting language="go" methods="Label()" expressions="server" />

<DynamicSetting language="go" methods="EmptyStateHeading()" expressions="none" />

## Adding a header tooltip

Use `HeaderTooltip()` to explain a column heading on hover and keyboard focus:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("risk").
	HeaderTooltip("From 0 (safe) to 100 (likely to default)")
```

<DynamicSetting language="go" methods="HeaderTooltip()" expressions="none" />

## Aligning column content

### Horizontally aligning column content

Use `AlignStart()`, `AlignCenter()` or `AlignEnd()` to align a column's heading and cells. Start and end follow the reading direction, so `AlignEnd()` aligns right in English and left in Arabic:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("total").
	Money("EUR").
	AlignEnd()
```

You may also pass a `filament.Alignment` to `Alignment()`. `AlignLeft()`, `AlignRight()`, `AlignJustify()` and `AlignBetween()` are available too:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("total").
	Alignment(filament.AlignmentEnd)
```

<DynamicSetting language="go" methods="Alignment()" expressions="none" />

The alignment applies to the whole column, so a callback can read the table with `ctx.Table()` but not a record.

### Vertically aligning column content

Cells are vertically centered by default. Use `VerticallyAlignStart()` or `VerticallyAlignEnd()` to align them to the top or bottom of their row, or pass a `filament.VerticalAlignment` to `VerticalAlignment()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("name").
	VerticallyAlignStart()
```

<DynamicSetting language="go" methods="VerticalAlignment()" expressions="none" />

## Allowing column headings to wrap

Headings stay on one line by default. Use `WrapHeader(true)` to let a long heading wrap onto several lines:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("risk").
	Label("Default risk score").
	WrapHeader(true)
```

<DynamicSetting language="go" methods="WrapHeader()" expressions="none" />

## Controlling the width of columns

Columns take as much space as they need by default. Use `Grow(true)` to let a column take the table's spare width:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("notes").
	Grow(true)
```

You may also set a column's width with any CSS length. An `int` is in pixels:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("status").
	Width("1%")
```

<DynamicSetting language="go" methods="Grow() Width()" expressions="none" />

A column with a width doesn't grow. Like the alignment, `Width()`, `Grow()`, `WrapHeader()` and `HeaderTooltip()` apply to the whole column here, so their callbacks receive no record.

## Grouping columns

Use `tables.NewColumnGroup()` to show several adjacent columns under one heading. The first argument is the group's heading and the rest are its columns:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	Columns(
		tables.NewTextColumn("number"),
		tables.NewColumnGroup("Amounts",
			tables.NewTextColumn("subtotal").Money("EUR"),
			tables.NewTextColumn("tax").Money("EUR"),
			tables.NewTextColumn("total").Money("EUR"),
		),
		tables.NewTextColumn("status"),
	)
```

When users hide some of a group's columns, the heading spans the rest, and it disappears when none are shown.

You may also align the group's heading and let it wrap. To improve the multi-line fluency of the API, you may pass the columns to `Columns()` instead:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewColumnGroup("Amounts").
	Columns(
		tables.NewTextColumn("subtotal"),
		tables.NewTextColumn("total"),
	).
	AlignCenter().
	WrapHeader(true)
```

<DynamicSetting language="go" methods="Label() Alignment() WrapHeader()" expressions="none" />

A [responsive layout](layout) and a table [stacked on mobile](layout#stacking-columns-on-mobile) have no headings there, so they list a group's columns without the group and ignore column alignment, widths, heading wrapping and header tooltips.

## Allowing users to manage columns

### Toggling column visibility

Use `Toggleable(true)` to let users show or hide a column from the **Columns** menu. Columns with a blank label don't appear in the menu:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("status").
	Toggleable(true)
```

Hiding a column doesn't restrict access to its data. If users hide the column they're sorting by, they can still change or clear that sort.

#### Making toggleable columns hidden by default

To hide the column by default, call `ToggledHiddenByDefault(true)` after `Toggleable(true)`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("created_at").
	Toggleable(true).
	ToggledHiddenByDefault(true)
```

<DynamicSetting language="go" methods="Toggleable() ToggledHiddenByDefault()" expressions="server" />

### Reordering columns

Use `ReorderableColumns(true)` to let users drag columns or move them with the up and down buttons. A [column group](#grouping-columns) moves as one, and its columns move only within it. Each column needs a label, including columns users can't hide:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	ReorderableColumns(true)
```

<DynamicSetting language="go" methods="ReorderableColumns()" expressions="none" />

### Live column manager

By default, users confirm their changes with **Apply columns**. Use `DeferColumnManager(false)` to apply each change immediately:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	ReorderableColumns(true).
	DeferColumnManager(false)
```

**Reset** always restores the default visibility and order immediately. Use `ColumnManager(false)` to hide the menu or `AutoColumnManager()` to let Filament show it automatically for toggleable or reorderable columns.

<DynamicSetting language="go" methods="DeferColumnManager() ColumnManager()" expressions="none" />

### Disabling column persistence in the user's session

Filament remembers each user's applied changes for that table in their session. To keep changes only for the current visit, use `PersistColumnsInSession(false)`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	ReorderableColumns(true).
	PersistColumnsInSession(false)
```

<DynamicSetting language="go" methods="PersistColumnsInSession()" expressions="none" />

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

A [text column](text-column) formats dates, numbers and money, shows badges, icons, descriptions and placeholders, limits long text and lets users copy values:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("price").
	Money("EUR").
	MoneyDivideBy(100)
```

Formatting changes only what the cell displays. Sorting, searching and filtering still use the stored value.

## Calculating column state

Use `State()` to display a fixed value or calculate one from the record. Return a string, number, boolean or `nil`. `TextColumn` also accepts `time.Time` and lists of values. This column doesn't bind an attribute, so it doesn't add `reference` to the resource:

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

### Loading attributes for a calculation

Use `Requires()` to read additional attributes in a column without adding them to other columns or the resource's response:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("over_budget").
	Requires("budget", "spent").
	State(func(ctx *filament.Context, record filament.Record) (any, error) {
		budget, hasBudget := record.Attributes["budget"].(int64)
		spent, hasSpent := record.Attributes["spent"].(int64)
		if !hasBudget || !hasSpent {
			return nil, nil
		}

		return spent > budget, nil
	})
```

<DynamicSetting language="go" methods="Requires()" expressions="none" />

Filament omits attributes excluded by the model, the resource's read rules or an explicit `Only()` on the list. Use `WithoutRequires()` to remove the column's additional inputs.

## Opening records

By default, a resource row opens its [view page](../resources/viewing-records) if the user can view the record. An explicit row action or URL takes precedence.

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

## Making cells clickable

When a cell is clicked, you may open a URL or run an action for its record. A cell's URL or action replaces the row's for that cell only.

### Opening a URL from a cell

To open a URL, use the `URL()` method. Filament resolves the URL again when the user clicks the cell, after checking that the record is still in the table and the column is still shown. Return an empty string to leave a record's cell without a link:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func ProjectColumn[T any](projects *filament.Resource[T]) *tables.TextColumn {
	return tables.NewTextColumn("project.name").
		Requires("project_id").
		URL(func(ctx *filament.Context, record filament.Record) (string, error) {
			projectID := record.Attributes["project_id"]
			if projectID == nil {
				return "", nil
			}

			return projects.URL().Page("edit").Record(projectID).Build(ctx)
		})
}
```

Authorize the destination independently. Filament only opens relative and HTTP(S) URLs, but validate destinations that come from user input.

<DynamicSetting language="go" methods="URL() OpenURLInNewTab()" expressions="none" />

You may also open the URL in a new tab:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("website").
	URL(func(ctx *filament.Context, record filament.Record) (string, error) {
		website, _ := record.Attributes["website"].(string)

		return website, nil
	}).
	OpenURLInNewTab(true)
```

### Running an action from a cell

To run an [action](../actions/overview) when a cell is clicked, pass it to the `Action()` method. It runs for the cell's record, with the same authorization and modals as [record actions](actions). A `URL()` takes precedence:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/models"
)

tables.NewTextColumn("status").
	Action(actions.NewAction("changeStatus").
		FillForm(func(ctx *filament.Context) (map[string]any, error) {
			project, err := ctx.Subject[models.Project]()
			if err != nil {
				return nil, err
			}

			return map[string]any{"status": project.Status}, nil
		}).
		Schema([]filament.Component{
			forms.NewSelect("status").
				Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}).
				Required(true),
		}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
			project, err := ctx.Subject[models.Project]()
			if err != nil {
				return nil, err
			}

			return nil, model.Update(ctx, project, db.Values{"status": data["status"]})
		})).
		SuccessNotificationTitle("Status updated"))
```

Give each cell action a name that differs from the table's other actions.

### Preventing cells from being clicked

You may prevent a cell from being clicked by using the `DisabledClick()` method. The cell then opens neither its own URL or action nor the row's:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("notes").
	DisabledClick(true)
```

<DynamicSetting language="go" methods="DisabledClick()" expressions="none" />

Editable columns, such as the [checkbox column](checkbox-column) and [select column](select-column), keep their own click and don't accept `URL()`, `Action()` or `DisabledClick()`.

## Styling table rows

The callbacks in this section receive the record's table attributes, including those of hidden and [toggled-off](#toggling-column-visibility) columns.

### Striped table rows

To enable striped table rows, you can use the `Striped()` method:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	Striped(true)
```

<DynamicSetting language="go" methods="Striped()" expressions="none" />

### Coloring rows

You may tint a row with one of the panel's [colors](../../../ui/docs/09-colors.md) using the `RecordColor()` method. Return an empty color to leave a row unstyled:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	RecordColor(func(ctx *filament.Context, record filament.Record) (filament.Color, error) {
		if record.Attributes["status"] == "overdue" {
			return filament.ColorDanger, nil
		}

		return "", nil
	})
```

Color alone doesn't tell every user why a row stands out, so pair it with visible text, such as a badge column, and a [description](#describing-highlighted-rows).

<DynamicSetting language="go" methods="RecordColor()" expressions="none" />

Use `WithoutRecordColor()` on a page's table to remove a color inherited from the resource.

### Describing highlighted rows

Use `RecordDescription()` to give a row a description that screen readers announce with it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	RecordDescription(func(ctx *filament.Context, record filament.Record) (string, error) {
		if record.Attributes["status"] == "overdue" {
			return "Overdue", nil
		}

		return "", nil
	})
```

<DynamicSetting language="go" methods="RecordDescription()" expressions="none" />

Use `WithoutRecordDescription()` on a page's table to remove descriptions inherited from the resource.

### Custom row classes

You may want to conditionally style rows based on the record data. This can be achieved by specifying a string or slice of CSS classes to be applied to the row using the `RecordClasses()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	RecordClasses(func(ctx *filament.Context, record filament.Record) (string, error) {
		switch record.Attributes["status"] {
		case "draft":
			return "draft-post-table-row", nil
		case "reviewing":
			return "reviewing-post-table-row", nil
		case "published":
			return "published-post-table-row", nil
		}

		return "", nil
	})
```

<DynamicSetting language="go" methods="RecordClasses()" expressions="none" />

Use `WithoutRecordClasses()` on a page's table to remove classes inherited from the resource.

### Adding extra HTML attributes to rows

You may pass extra HTML attributes to each row using the `ExtraRecordAttributes()` method. The row's own attributes win, except `class`, which joins them, and event handler attributes are ignored:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	ExtraRecordAttributes(func(ctx *filament.Context, record filament.Record) (map[string]string, error) {
		return map[string]string{"data-status": fmt.Sprint(record.Attributes["status"])}, nil
	})
```

Calling `ExtraRecordAttributes()` again replaces the previous attributes. Use `MergeExtraRecordAttributes()` to add to them instead.

<DynamicSetting language="go" methods="ExtraRecordAttributes() MergeExtraRecordAttributes()" expressions="none" />

## Displaying records from a query

Pass a Laravel model builder to `Query()` to display records without registering a resource. Restrict the query to records the caller may see. Filament applies the table's filters, searches, sorting and pagination to that selection:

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
			Searchable(true).
			Sortable(true),
		tables.NewTextColumn("status"),
	).
	Filters([]filament.ListFilter{filters.NewTextFilter("status")}).
	DefaultSort("name").
	Paginated(10, 25)
```

<DynamicSetting language="go" methods="Query()" expressions="none" />

If the panel scopes the model to a tenant, Filament applies the current tenant's restriction to the query on every request.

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

Use the request connection rather than `On()` for [bulk actions](actions#running-bulk-actions), [exports](../actions/export) and related columns.

### Adding tabs to a query table

Use `ListTabs()` to split the query into tabs, passing the default tab's key first. Each `ModifyQueryUsing()` callback narrows the table's query. Use `Badge()` to count records before applying filters and searches:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

type Task struct {
	ID int64
	Name, Status string
	IsPublic bool
}

tables.NewTable().
	Query[Task](model.Query[Task]().
		WhereEq("is_public", true)).
	Columns(tables.NewTextColumn("name")).
	ListTabs("all",
		filament.NewListTab("all"),
		filament.NewListTab("open").
			ModifyQueryUsing(func(ctx context.Context, query *model.Builder[Task]) *model.Builder[Task] {
				return query.WhereEq("status", "open")
			}).
			Badge(),
	)
```

Only [resource tables](#displaying-a-resource-table) can use `ListTab.List()` to select a named list.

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

Apply `options.Filters` and any searches before sorting and paginating. Use `options.Search` and `options.ColumnSearches` for the trimmed inputs, or `options.SearchWords` and `options.ColumnSearchWords` for the terms after splitting. `ColumnSearches` and `ColumnSearchWords` use the column names as keys. `options.SearchColumns` lists the general search's named targets.

Order the matches using `options.Sort` and `options.Direction`. For example, `Sort("status_then_name")` passes `status_then_name` as `options.Sort` when selected. Filament doesn't run search or sort queries for `Records()`.

If you set `Paginated()` or `PaginationPageOptions()`, apply `options.Page` and `options.PerPage` too and return `(*pagination.Paginator[filament.Record], error)` from `go.laravel.com/pagination` with the total before pagination.

For simple pagination, return `*pagination.SimplePaginator[filament.Record]`. For cursor pagination, parse `options.Cursor` with `pagination.ParseCursor()` when nonempty and return `*pagination.CursorPaginator[filament.Record]`. The paginator must match the configured mode; Filament validates and protects the browser's cursor before calling `Records()`.

If the mode varies, use `filament.RecordPaginator` as the return type and choose the Laravel paginator based on `options.PaginationMode`.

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

func NewStatusColumnFromAttribute(attributeCase filament.HasAttribute) *StatusColumn {
	return filament.FromAttribute(attributeCase, NewStatusColumn)
}
```

`filament.FromAttribute()` builds the column from a [record attribute](../resources/attributes#building-components-from-attributes) with its label and `Sortable()` setting, as `tables.NewTextColumnFromAttribute()` does.

To supply extra props, implement `Props(ctx *filament.Context, state any) (map[string]any, error)` on your column. `Props()` receives the formatted Go value. For example, `uint64(9007199254740993)` stays a `uint64` in `Props()`, while the React renderer receives `state` as the exact string `"9007199254740993"`.
