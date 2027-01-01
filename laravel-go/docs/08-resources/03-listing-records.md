---
title: Listing records
---

## Registering a list page

To display a resource's [table](../tables/overview) on its own page, register `NewListRecords()` as `index` in `Pages()` on the resource:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
)

type Project struct {
	ID   int64
	Name string
}

func AdminPanel() *filament.Panel {
	projects := filament.NewResource[Project]().
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name"))).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/"),
		})

	return filament.NewPanel("admin").
		Middleware(auth.Authenticate{}).
		Resources(projects)
}
```

The **Projects** navigation item opens `/admin/projects`. The path is relative to the resource slug. You don't need to register the page on the panel separately.

Filament checks [resource access](overview#authorizing-resource-access) before showing the navigation item, opening a page or handling a component request. The table uses the resource's query and tenant restrictions.

Resources have no pages by default. If you omit `index`, Filament leaves the resource out of navigation. You can still read its records and [enable the API](api).

## Managing records in dialogs

For a simple resource, register `NewManageRecords()` as `index` instead and manage every record on that page. The [create](../actions/create), [view](../actions/view), [edit](../actions/edit) and [delete](../actions/delete) actions open dialogs:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Project struct {
	ID   int64
	Name string
}

func Projects() (*filament.Resource[Project], error) {
	projects := filament.NewResource[Project]().
		Form(filament.NewSchema(
			forms.NewTextInput("name").Required(true),
		)).
		Actions(
			actions.NewCreateAction(),
			actions.NewViewAction(),
			actions.NewEditAction(),
			actions.NewDeleteAction(),
		)

	buttons := map[string]*actions.Action{}
	for _, name := range []string{"create", "view", "edit", "delete"} {
		button, err := actions.Lookup(projects, name)
		if err != nil {
			return nil, err
		}
		buttons[name] = button
	}

	return projects.
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name")).
			RecordActions(buttons["view"], buttons["edit"], buttons["delete"])).
		Pages(map[string]*filament.Page{
			"index": filament.NewManageRecords("/").
				HeaderActions(buttons["create"]),
		}), nil
}
```

`NewManageRecords()` registers a list page without breadcrumbs. Dialogs use the same authorization, hooks, notifications and [conflict protection](overview#protecting-editors-against-conflicts) as the resource's [create](creating-records) and [edit](editing-records) pages. After a save, Filament refreshes the table and keeps its tab, filters, sort order and page.

You may register any of those pages alongside `NewManageRecords()`, for example a full `edit` page with a view dialog. On any resource list page, clicking a row opens its `view` action, or its `edit` action when it has no `view` action, unless the table has a record URL or `RecordAction()`, or a `view` page links the row. Use [`RecordAction()`](../tables/actions#opening-an-action-when-a-row-is-clicked) to choose another action, or `WithoutRecordAction()` to turn this off.

### Linking to a record's dialog

Link to a row action's dialog with `tableAction` and `tableActionRecord`, or to a header action's dialog with `action`:

```go
import (
	"context"
	"net/url"
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
)

func ProjectDialogLinks(ctx context.Context, projects filament.ResourceReader, id int64) (edit, create string, err error) {
	edit, err = projects.URL().
		Query(url.Values{"tableAction": {"edit"}, "tableActionRecord": {strconv.FormatInt(id, 10)}}).
		Build(ctx)
	if err != nil {
		return "", "", err
	}
	create, err = projects.URL().Query(url.Values{"action": {"create"}}).Build(ctx)

	return edit, create, err
}
```

The dialog opens even when the record is on another page of the table, as long as its default tab and filters include the record. The link only opens it, and Filament checks access to the record and action first. To stop an action opening from a URL, use [`OpenFromURL(false)`](../actions/modals#opening-an-action-from-a-url).

## Using tabs to filter the records

Call `Tabs()` on `NewListRecords()` to display tabs above the table. Use `List()` to select a [named list](overview#defining-named-lists), or `ModifyQueryUsing()` to narrow the query:

```go
import (
	"context"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/model"
)

type Project struct {
	ID         int64
	Name       string
	Active     bool
	ArchivedAt *time.Time
}

filament.NewListRecords("/").
	Tabs(
		filament.NewListTab("all").
			Label("All projects"),
		filament.NewListTab("active").
			List("active"),
		filament.NewListTab("archived").
			ModifyQueryUsing(func(ctx context.Context, query *model.Builder[Project]) *model.Builder[Project] {
				return query.WhereNotNull("archived_at")
			}),
	)
```

Without `List()`, a tab uses the default list. You may combine both methods to narrow a named list. Add conditions to the supplied builder.

Records and counts respect resource access and tenant restrictions. Opening a row checks that it still belongs to the active tab.

Filament uses the tab keys in the URL, so you can link directly to `/admin/projects?tab=active`. Unknown tab keys return a 404 response. Switching tabs returns to the first page and keeps compatible searches, filters and sorting.

### Customizing a tab's label and icon

Filament generates the label from the key. Use `Label()` to change it. Use `Icon()` to display an icon before the label, or `IconPosition()` to move it after the label:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewListTab("active").
	Label("Current projects").
	List("active").
	Icon(filament.HeroiconOutlinedFolder).
	IconPosition(filament.IconPositionAfter).
	ExtraAttributes(map[string]string{"data-testid": "active-projects"})
```

<DynamicSetting language="go" methods="Label() Icon() IconPosition()" expressions="server" />

Use `ExtraAttributes()` to add HTML attributes to the tab button.

<DynamicSetting language="go" methods="ExtraAttributes()" expressions="none" />

### Adding a count badge to a tab

Call `Badge()` to count the records in a tab before applying table searches and filters. Filament loads the count separately from the table and displays zero for an empty tab.

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewListTab("active").
	List("active").
	Badge()
```

Each badge runs a count query, even with simple or cursor pagination. Use `BadgeWhen()` to count records conditionally, or omit `Badge()` to skip the count.

<DynamicSetting language="go" methods="BadgeWhen()" expressions="none" />

When the table uses [`Realtime(true)`](../tables/overview#refreshing-live-lists) or [`Poll()`](../schemas/polling), the counts refresh for each viewer.

### Setting the default active tab

Filament selects the first tab when the URL doesn't specify one. Use `DefaultActiveTab()` to select another:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewListRecords("/").
	Tabs(
		filament.NewListTab("all"),
		filament.NewListTab("active").
			List("active"),
	).
	DefaultActiveTab("active")
```

Call `WithoutDefaultActiveTab()` to restore the first tab as the default.

## Changing the labels and navigation

The list title and navigation label default to the title-cased plural model label. Filament infers the singular label from the model name and pluralizes it for you. You may set either label independently:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Project struct {
	ID   int64
	Name string
}

filament.NewResource[Project]().
	ModelLabel("work item").
	PluralModelLabel("work items").
	NavigationLabel("Work").
	NavigationIcon(filament.HeroiconOutlinedFolder).
	NavigationGroup("Delivery").
	NavigationSort(2).
	Table(tables.NewTable().
		Columns(tables.NewTextColumn("name"))).
	Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/"),
	})
```

Use `TitleCaseModelLabel(false)` to preserve your capitalization. Set `RegisterNavigation(false)` to hide the link without restricting access.

Navigation settings on the index page override the resource defaults. Call `WithoutNavigationSort()` on the page to restore the resource's sort order.

## Customizing the list page

Use `Title()`, `Heading()` and `Subheading()` as on [other pages](../panels/pages). To put actions beside the heading, use `HeaderActions()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewListRecords("/").
	Subheading("Projects assigned to your team").
	HeaderActions(actions.NewAction("help").
		URL("/help/projects"))
```

To replace the entire header, including its actions, pass a schema to `Header()`. An empty header schema restores the default header. The heading remains available to screen readers.

Use `Content()` to place the resource's table wherever you want it in the schema. Call `GetTable()` on the page after configuring its tabs to include them in the table:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func ListProjects[T any](projects *filament.Resource[T]) *filament.Page {
	page := filament.NewListRecords("/").
		Tabs(
			filament.NewListTab("all"),
			filament.NewListTab("active").
				List("active"),
		)

	return page.Content(filament.NewSchema(
		schemas.NewText("Projects assigned to your team."),
		page.GetTable(projects),
	))
}
```

## Showing stats for the listed records

Use `ctx.PageTableQuery[T]()` in a [stat](../schemas/stats) on the list page to read the records its table lists. The query covers every matching record, not just the current page, with the table's active tab, filters, searches, and resource access and tenant restrictions. It isn't sorted:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

func ListOrders(orders *filament.Resource[models.Order]) *filament.Page {
	page := filament.NewListRecords("/")

	return page.Content(filament.NewSchema(
		schemas.NewGrid().
			Columns(filament.Columns{"md": 3}).
			Schema([]filament.Component{
				schemas.NewStat("Orders", func(ctx *filament.Context) (int, error) {
					query, err := ctx.PageTableQuery[models.Order]()
					if err != nil {
						return 0, err
					}

					return query.Count(ctx)
				}),
				schemas.NewStat("Open orders", func(ctx *filament.Context) (int, error) {
					query, err := ctx.PageTableQuery[models.Order]()
					if err != nil {
						return 0, err
					}

					return query.
						WhereIn("status", []string{"new", "processing"}).
						Count(ctx)
				}),
				schemas.NewStat("Average order value", func(ctx *filament.Context) (*float64, error) {
					query, err := ctx.PageTableQuery[models.Order]()
					if err != nil {
						return nil, err
					}

					return query.Avg[*float64](ctx, "total")
				}).
					Money("USD"),
			}),
		page.GetTable(orders),
	))
}
```

The query doesn't check each record's view policy. It fails when the table doesn't list `T`.

Each stat that reads the query refreshes when the table's tab, filters or searches change. Read the page table in a stat's value, description or chart, not in `Visible()`, `Hidden()` or a schema callback.

A stat takes its key from a fixed label, so give a stat with a dynamic label its own `Key()`. Read the query outside forms and modals, and never from the table itself or a component containing it. Hide the stats whenever you hide the table, since reading a hidden table fails with a 404.

### Reading one of several tables

When the page has several tables, use `ctx.PageTableQueryFor[T]()` with the key of the one to read:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

schemas.NewStat("Open orders", func(ctx *filament.Context) (int, error) {
	query, err := ctx.PageTableQueryFor[models.Order]("orders")
	if err != nil {
		return 0, err
	}

	return query.Count(ctx)
})
```

## Generating URLs to resource pages

Give each page a name in `Pages()`. For example, a [record page](custom-pages#using-a-resource-record) takes a record key in its path:

```go
import "github.com/filamentphp/filament-laravel-go"

func ConfigurePages[T any](projects *filament.Resource[T]) {
	projects.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/"),
		"history": filament.NewRecordPage("/{record}/history").
			Title("Project history"),
	})
}
```

Static routes take precedence over paths with `{record}`. Two dynamic routes can't match the same URL.

Call `URL().Build(ctx)` on the registered resource to link to `index`, or select a page with `Page()`. For `{record}`, pass a model, a resource record or its key. Use `Query()` for query parameters:

```go
import (
	"context"
	"net/url"

	"github.com/filamentphp/filament-laravel-go"
)

func ProjectLink(ctx context.Context, projects filament.ResourceReader, id int64) (string, error) {
	if !projects.HasPage("history") {
		return projects.URL().Build(ctx)
	}

	return projects.URL().
		Page("history").
		Record(id).
		Query(url.Values{"tab": {"work"}}).
		Build(ctx)
}
```

`Build()` returns an error if the resource doesn't offer the page. Generating a URL doesn't grant access.

Passing a model uses its route key. If a plain `NewResourcePage()` calls `Find()` with the route parameter instead, pass the primary key when they differ.

## Linking to another panel or tenant

If the same resource instance belongs to several panels, `Build(ctx)` uses the current one. Outside those panels, specify `Panel()`. On a [tenant panel](../panels/tenancy), specify `Tenant()` if there is no current tenant or you want to link to a different one:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

type Organization struct {
	ID   int64
	Slug string
}

func WorkspaceProjects(ctx context.Context, projects filament.ResourceReader, organization *Organization) (string, error) {
	return projects.URL().
		Panel("workspace").
		Tenant(organization).
		Build(ctx)
}
```

If panels register separate resource instances, get the resource from the destination panel with `panel.Resource("projects")`.

URLs are absolute by default. Use `Absolute(false)` for a relative URL. Tenant domains always use an absolute URL.
