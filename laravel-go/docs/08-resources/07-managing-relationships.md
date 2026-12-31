---
title: Managing relationships
---

## Creating and registering a relation manager

A relation manager displays a [table](../tables/overview) of related records below a resource's [edit](editing-records) and [view](viewing-records) pages. For example, if `Project` has a `Tasks []Task` field tagged `model:"has_many"`, pass the owner model, the related model and the relationship name to `NewRelationManager()`:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

filament.NewResource[models.Project]().
	Relations(
		filament.NewRelationManager[models.Project, models.Task]("tasks").
			Key("tasks").
			Table(tables.NewTable().
				Columns(tables.NewTextColumn("name").Sortable(true))),
	)
```

You don't need a task resource. Filament displays multiple managers as tabs. `Key("tasks")` uses `?relation=tasks` in the URL instead of the manager's position in `Relations()`.

To choose managers for one page, pass them to `RelationManagers()` on the page. Call `RelationManagers()` without arguments to hide them all, or `WithoutRelationManagers()` to restore the resource's managers.

## Reusing a resource's table

Pass a resource registered on the same panel to `RelatedResource()` to reuse its table and model labels. Use `ModifyQueryUsing()` to narrow the results further:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

var tasks = filament.NewResource[models.Task]().
	Table(tables.NewTable().Columns(tables.NewTextColumn("name")))

filament.NewRelationManager[models.Project, models.Task]("tasks").
	RelatedResource(tasks).
	Table(func(table *tables.Table) *tables.Table {
		return table.ModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[models.Task]) *model.Builder[models.Task] {
			return query.WhereNull("completed_at")
		})
	})
```

Filament checks access to the owner on every request, including lazy loads and table actions. With `RelatedResource()`, the related resource's `AuthorizeResourceUsing()` check controls access to the manager. The table only lists and counts records that belong to the owner and match the resource's list query and tenant scope.

Filament checks `AuthorizeRecordUsing()` before opening a record, even with a custom `RecordURL()`, or running an action on it. A record that fails this check still appears in the table and counts toward the total. To hide records, restrict the query with `ModifyQueryUsing()`.

Use `WithoutRelatedResource()` to define the manager's table independently. For a standalone manager, use `Visible()` to check access to the manager and `ModifyQueryUsing()` to restrict which records the user may see.

## Accessing the owner record

Use `ctx.Subject[models.Project]()` in a manager callback to access the owner and `ctx.ResourcePage()` to identify the page. For example, hide the manager for archived projects:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

filament.NewRelationManager[models.Project, models.Task]("tasks").
	Table(tables.NewTable().
		Columns(tables.NewTextColumn("name"))).
	Visible(func(ctx *filament.Context) (bool, error) {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return false, err
		}

		return project.Status != "archived", nil
	})
```

## Grouping relation managers

Use `NewRelationGroup()` to display several tables in one tab. Filament hides the tab when none of its managers are visible:

```go
import "github.com/filamentphp/filament-laravel-go"

func work(tasks, members *filament.RelationManager, countOpenTasks func(*filament.Context) (int, error)) *filament.RelationGroup {
	return filament.NewRelationGroup("Work", tasks, members).
		Tab(func(tab *filament.Tab) *filament.Tab {
			return tab.Icon(filament.HeroiconOutlinedBriefcase).
				Badge(countOpenTasks).
				LazyLoadedBadge(true)
		})
}
```

Use `Title()` to set a manager's tab label and default table heading. An explicit `Heading()` takes precedence, and a group uses its own tab label.

Use `Tab()` on a manager or group to customize its [tab](../schemas/tabs), including its badge, color and tooltip. To defer a badge query, pass a callback to `Badge()` and call `LazyLoadedBadge(true)` on the tab.

## Combining tabs with the form or infolist

If only one manager or group is visible, Filament displays its tables without a tab bar unless you combine the tabs with the page content.

Use `CombinedRelationManagerTabsWithContent(true)` to put the page content in the first tab. Use `ContentTabPosition()` to move it to the end:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewEditRecord("/{record}/edit").
	CombinedRelationManagerTabsWithContent(true).
	ContentTabPosition(filament.ContentTabPositionAfter)
```

<DynamicSetting language="go" methods="CombinedRelationManagerTabsWithContent()" expressions="none" />

Use `ContentTabComponent()` to customize the content tab. To reorder tabs or insert your own, pass a `func(ctx *filament.Context, tabs []*filament.Tab) ([]*filament.Tab, error)` to `TabComponents()`. The slice contains the content tab and the visible managers and groups.

## Customizing the tab URL

By default, selecting a tab on an edit or view page updates `?relation=` without adding a browser history entry. Use `RelationManagerTabsInQueryString()` to change the parameter and let users move between tabs with Back and Forward:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewEditRecord("/{record}/edit").
	RelationManagerTabsInQueryString("tab", true)
```

Pass `false` as the second argument to replace the current history entry. Use `WithoutRelationManagerTabsInQueryString()` to keep the selected tab out of the URL.

## Disabling lazy loading

Filament only loads a manager's records when its table becomes visible. Use `LazyLoaded(false)` to load its records with the page.

## Customizing the loading placeholder

Use `LoadingPlaceholder()` to replace a relation manager's spinner with [decorative HTML](../schemas/overview#customizing-the-loading-placeholder). Use `WithoutLoadingPlaceholder()` to restore the default:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewRelationManager[models.Project, models.Task]("tasks").
	LoadingPlaceholder(filament.HTMLString(`<div class="tasks-skeleton"></div>`))
```

<DynamicSetting language="go" methods="LoadingPlaceholder()" expressions="none" />

## Disabling read-only mode

On view pages, relation managers hide write actions and disable inline editing and reordering. Use `filament.NewWriteMethod()` for [actions that write](../actions/overview#running-a-server-action) and `filament.NewMethod()` for read-only actions.

Use `ReadOnly(false)` on a manager or `ReadOnlyRelationManagersOnResourceViewPagesByDefault(false)` on the panel to allow writes subject to authorization. Use `WithoutReadOnly()` to restore the default for a manager.

On `has_many` and `belongs_to_many` tables, independent [create, edit and delete actions](../actions/relationships) inherit the owner and relationship unless you configure the parent on the action or related resource.

<DynamicSetting language="go" methods="Visible() Title() LazyLoaded() ReadOnly() ReadOnlyRelationManagersOnResourceViewPagesByDefault()" expressions="none" />

## Remembering filters for each owner

Use `PersistFiltersInSession(true)` on the table to remember applied filters separately for each owner. Column preferences are already separate for each owner.

## Allowing duplicate records

If a `belongs_to_many` relationship can contain the same record more than once, give the join table a unique `id` primary key and call `AllowDuplicates(true)` on the table.

Filament uses the link ID to distinguish rows when sorting and paginating. [Table summaries](../tables/summaries) count each link separately. Record actions still receive the related model.

Record selection, bulk actions and reordering are unavailable when duplicate links are enabled.

<DynamicSetting language="go" methods="PersistFiltersInSession() AllowDuplicates()" expressions="none" />

## Listing with pivot attributes

Use `tables.NewTextColumnFromPivotAttribute()` to show a value stored on the link to the owner, such as the [role attribute](../actions/relationships#attaching-with-pivot-attributes) of a project's member:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

var members = filament.NewRelationManager[models.Project, models.User]("Members").
	Table(tables.NewTable().
		Columns(
			tables.NewTextColumn("name"),
			tables.NewTextColumnFromPivotAttribute(models.MembershipRole).
				Sortable(true).
				Searchable(true),
		))
```

If the caller can't view the role, the column is hidden for every row and the table can't be sorted or searched by it. To change it, use an [edit action](../actions/relationships#editing-with-pivot-attributes).

If the table [allows duplicate records](#allowing-duplicate-records), each row shows the value from its own link. When a user is linked to the project more than once, the table shows the first link's role if the join struct declares `ID`.

## Using a relation page

To display a table on its own page, register `NewManageRelatedRecords()` in `Pages()` on the owner resource. You don't need to register a relation manager as well:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

filament.NewResource[models.Project]().
	Pages(map[string]*filament.Page{
		"view": filament.NewViewRecord("/{record}"),
		"tasks": filament.NewManageRelatedRecords("/{record}/tasks").
			Relationship[models.Project, models.Task]("tasks").
			Table(tables.NewTable().Columns(tables.NewTextColumn("name"))),
	})
```

Like a [custom record page](custom-pages#using-a-resource-record), a relation page requires permission to view the owner. Use [`AuthorizeAccess()`](custom-pages#authorizing-access) to add a check that receives the owner on every request.

The page doesn't inherit a manager's visibility, query restrictions or read-only mode. Apply the same `RelatedResource()` and query restrictions where needed, and authorize write actions separately.

Use `projects.URL().Page("tasks").Record(project).Build(ctx)` to link to the page from a [header action](viewing-records). Show the link only when `projects.CanAccessRecordPage(ctx, "tasks", project)` returns `true` without an error.
