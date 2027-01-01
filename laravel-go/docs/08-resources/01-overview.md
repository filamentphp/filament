---
title: Overview
---

## Introduction

A resource defines which records and attributes a user can read. You can find a record by primary key or retrieve a page of records without building a page or table.

For records supplied by a service or an in-memory collection, use [a data source instead of a model](data-sources#using-a-source-as-a-resource).

## Defining a resource

Pass your model type to `NewResource()` and use `Attributes()` to choose which values to return alongside the primary key:

```go
import "github.com/filamentphp/filament-laravel-go"

type Project struct {
	ID     int64
	Name   string
	Status string
}

func Projects() *filament.Resource[Project] {
	return filament.NewResource[Project]().
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name").
				Sortable(true),
			filament.NewAttribute("status"),
		})
}
```

This example allows every caller to read every project in the model's query. You may also pass a slice of [record attribute cases](attributes) to `Attributes()`.

Without `Attributes()`, `Find()` and `Paginate()` use the columns bound to the resource's [table](../tables/overview#inferring-resource-attributes-and-lists), or return only the key if there's no table. Call `WithoutAttributes()` to restore these defaults. The [HTTP API](api) requires explicit attributes.

Each result is a `filament.Record`, not a model. Its `Key` holds the primary key and its `Attributes` map uses database column names. Filament leaves out relationships and fields tagged `json:"-"`.

## Registering a resource on a panel

Use `Resources()` to add resources to a [panel](../panels/overview). For example, register `StaffPanel(Projects())` as a package of your app:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

func StaffPanel(projects filament.ResourceReader) *filament.Panel {
	return filament.NewPanel("staff").
		Middleware(auth.Authenticate{}).
		Resources(projects)
}
```

Filament infers the slug `projects` from `Project`. Before registering the resource, use `Slug("work")` to override it or `WithoutSlug()` to restore it.

Filament uses Laravel's plural forms, so `Feedback` gets the slug `feedback`. Use `Slug("feedbacks")` to serve it at `feedbacks` instead.

Each call to `Resources()` adds to the panel. Slugs must be unique within it and can't change after registration.

To add a navigation item and display the resource's table, [register a list page](listing-records). To expose records and shared actions over HTTP, [enable the resource API](api).

Signed-in users with access to the panel and resource can [embed the default table](../schemas/embedding) even without a list page or API. To opt out, call `Embeddable(false)` on the table.

## Reusing fields when creating, editing and viewing

To vary the same fields between operations, return them from a function that takes the operation. Pass `"edit"` for the resource form, `"view"` for the infolist and `"create"` for the create action's schema. Here, a project's name can only be set when creating it, and viewing a project leaves out its status:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func fields(operation string) *filament.Schema {
	return filament.NewSchema(
		forms.NewTextInput("name").
			Disabled(operation != "create"),
		forms.NewTextInput("status").
			Hidden(operation == "view"),
	)
}

func Projects() *filament.Resource[models.Project] {
	return filament.NewResource[models.Project]().
		Form(fields("edit")).
		Infolist(fields("view")).
		Actions(
			actions.NewCreateAction().
				Schema(fields("create")),
			actions.NewEditAction(),
		)
}
```

The [create](creating-records), [edit](editing-records) and [view](viewing-records) pages and dialogs use these schemas, and viewing disables every field. Without an infolist, viewing uses the resource form with its `"edit"` fields.

Hiding or disabling a field for an operation only changes these forms. To keep users from reading or changing an attribute, [restrict it](attributes#restricting-access-to-an-attribute).

## Configuring error notifications

Use the [page error notification methods](../panels/overview#configuring-a-pages-error-notifications) on a resource to override the panel's defaults for its pages. A page may still override `ErrorNotifications()` or the notification for an individual status code:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewResource[models.Project]().
	ErrorNotifications(true).
	RegisterErrorNotificationFor(404, "Project not found", "").
	HiddenErrorNotification(403)
```

## Protecting editors against conflicts

Use `ProtectAgainstConflicts(true)` to check for [concurrent edits](../forms/persistence#resolving-concurrent-edits) by default on the resource's pages, including in modals. This applies to forms editing existing records with `ModelPersistence` and [manual editors](../forms/subjects#protecting-manual-edits) with a subject resolver, a subject key and both fill and submit callbacks:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewResource[models.Project]().
	ProtectAgainstConflicts(true)
```

Direct submissions don't inherit protection. An explicit `ProtectAgainstConflicts(false)` or `ProtectAgainstConflicts(true)` on a form overrides the resource.

## Authorizing resource access

Direct calls to a resource don't run panel middleware or check [`CanAccessPanel()`](../panels/authentication). Check the caller's access before reading records outside the panel.

Use `AuthorizeResourceUsing()` to check access before `Find()` or `Paginate()` runs a query. Return `nil` to allow access or a Laravel `*auth.Denial` to deny it, for example with `auth.Authorize()` or `auth.Allow()`.

On denial, `Find()` returns `nil, nil` and `Paginate()` returns the original denial with its message and status. Both return any other error to the caller.

Use `projects.AuthorizeViewAny(ctx)` to get the decision directly or `projects.CanViewAny(ctx)` for a `(bool, error)` result. Without a callback, Filament allows access.

## Restricting records

Use `ModifyQueryUsing()` to restrict both lookups and lists before Filament counts or loads records. Callbacks receive the request context you pass to the resource, so `auth.User[models.User](ctx)` returns the [signed-in user](../security/authorizing-users#reading-the-user-from-the-request). Use the `User` type configured for your Laravel authentication guard.

For example, to restrict projects to one organization, have your [panel middleware](../panels/overview#protecting-a-panel) verify the user's membership and store it in the request context. Replace the earlier `Project` and `Projects()` declarations with these:

```go
import (
	"context"

	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/model"
)

type Project struct {
	ID             int64
	OrganizationID int64
	Name           string
	Status         string
	Active         bool
	Budget         int64
	Spent          int64
}

type Membership struct {
	UserID         int64
	OrganizationID int64
	Manager        bool
}

type membershipKey struct{}

func WithMembership(ctx context.Context, verified Membership) context.Context {
	return context.WithValue(ctx, membershipKey{}, verified)
}

func CanViewBudgets(ctx context.Context) (bool, error) {
	membership, ok := ctx.Value(membershipKey{}).(Membership)

	return ok && membership.Manager, nil
}

func ViewAnyProject(ctx context.Context, user *models.User) error {
	membership, ok := ctx.Value(membershipKey{}).(Membership)

	return auth.Allow(ok && membership.UserID == user.ID)
}

func Projects() *filament.Resource[Project] {
	return filament.NewResource[Project]().
		AuthorizeResourceUsing(func(ctx context.Context) error {
			return auth.Authorize(ctx, ViewAnyProject)
		}).
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[Project]) *model.Builder[Project] {
			membership := ctx.Value(membershipKey{}).(Membership)

			return query.WhereEq("organization_id", membership.OrganizationID)
		}).
		AuthorizeRecordUsing(func(ctx context.Context, record *Project) error {
			membership, ok := ctx.Value(membershipKey{}).(Membership)

			return auth.Allow(ok && (membership.Manager || record.Status != "closed"))
		})
}
```

In the middleware, call `next(request.WithContext(WithMembership(request.Context(), verified)))` once. Then pass `ctx` directly to each read. A missing membership or one for a different user denies access before the query runs.

Each `ModifyQueryUsing()` call adds a restriction. Return the supplied builder with your conditions applied, without limits, offsets or unions.

### Checking an individual record

`AuthorizeRecordUsing()` checks the model after `Find()` loads it. A denial returns `nil, nil`. The edit action also requires view access. This check doesn't grant update or delete access or filter lists, so non-managers can still see closed projects in lists.

For a model already in scope, use `projects.AuthorizeView(ctx, record)` or `projects.CanView(ctx, record)` on the typed resource. Neither runs the resource check or query. Calling either authorization setter again replaces only its own check.

### Checking edit access

Use `AuthorizeEditUsing()` to restrict the [edit action](../actions/edit). Without an update policy, signed-in callers with resource access can edit records they can view in the resource query.

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

type Project struct {
	ID     int64
	Status string
}

filament.NewResource[Project]().
	AuthorizeEditUsing(func(ctx context.Context, record *Project) error {
		return auth.Allow(record.Status != "archived")
	})
```

For a record already in scope, use `projects.AuthorizeEdit(ctx, record)` for the original decision or `projects.CanEdit(ctx, record)` for a `(bool, error)` result.

### Checking delete access

Use `AuthorizeDeleteUsing()` to restrict the [delete action](../actions/delete). Without a delete policy, any signed-in caller with resource access can delete records in the resource query.

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

type Project struct {
	ID     int64
	Status string
}

filament.NewResource[Project]().
	AuthorizeDeleteUsing(func(ctx context.Context, record *Project) error {
		return auth.Allow(record.Status == "draft")
	})
```

For a record already in scope, use `projects.AuthorizeDelete(ctx, record)` for the original decision or `projects.CanDelete(ctx, record)` for a `(bool, error)` result.

### Checking replicate access

For a record already in scope, use `projects.CanReplicate(ctx, record)` for a `(bool, error)` result or `projects.AuthorizeReplicate(ctx, record)` for the original decision. The [replicate action](../actions/replicate) also requires view access to the record and create access.

Use `AuthorizeReplicateUsing()` to restrict copies. Without it, any signed-in caller with that access can copy records in the resource query.

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

type Project struct {
	ID     int64
	Status string
}

filament.NewResource[Project]().
	AuthorizeReplicateUsing(func(ctx context.Context, record *Project) error {
		return auth.Allow(record.Status != "archived")
	})
```

## Restricting attributes

Use `Readable()` on an attribute or on a group of attributes that share a rule. For example, add `Attributes(ProjectAttributes(CanViewBudgets))` to `Projects()` to restrict financial information to managers:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

func ProjectAttributes(canViewBudgets func(ctx context.Context) (bool, error)) []filament.ResourceAttribute {
	return []filament.ResourceAttribute{
		filament.NewAttribute("name").
			Sortable(true),
		filament.NewAttribute("status"),
		filament.NewAttributeGroup("financials").
			Readable(canViewBudgets).
			Attributes(
				filament.NewAttribute("budget"),
				filament.NewAttribute("spent"),
			),
	}
}
```

Both the group and the attribute must allow access. The group's members appear alongside `name` and `status`. Filament omits unavailable attributes from the result and [API search](api#searching-and-sorting-by-attribute), and rejects attribute filters and sorts on them. Hiding a form field doesn't restrict a resource attribute.

`Readable()`, `Searchable()` and `Sortable()` accept a `bool` or `func(ctx context.Context) (bool, error)`. To choose attributes for each caller, pass `func(ctx context.Context) ([]filament.ResourceAttribute, error)` to the resource's `Attributes()`.

## Filtering and sorting a list

Use `List(ProjectList())` to configure the default list. `TextFilter` compares an attribute with a scalar value. `SelectFilter` accepts only the values of enabled options:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
)

func ProjectList() *filament.RecordList {
	return filament.NewRecordList().
		Filters([]filament.ListFilter{
			filters.NewSelectFilter("status").
				Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
			filters.NewTextFilter("cost").
				Attribute("budget"),
		}).
		DefaultSort("name")
}
```

By default, text and select filters use the attribute of the same name. In this example, `cost` filters `budget`. Use `WithoutAttribute()` to restore the original mapping. A record must match every supplied filter. To choose several options or related records, see [select filters](../tables/select-filters).

Tables label each filter from its name. Use `Label()` to change it, such as `filters.NewSelectFilter("status").Label("Stage")`. For true, false and all choices, use a [ternary filter](../tables/ternary-filters).

Use [a named condition](../tables/filters) instead to apply a query when the caller enables a filter or supplies validated form fields. These filters don't require a matching readable attribute.

Filament checks text and JSON numbers against the numeric model field after `ResolveValue()` runs. If `budget` is an integer, `abc` and `1.5` return `InvalidSelection("filters.cost")` unless your filter converts them to valid integers.

Match the width of each numeric model field to its database column. For example, use `int64` for a `BigInteger` column.

Like a [select field](../forms/select), `Options()` accepts value and label pairs or a `[]forms.SelectOption`. Use `forms.NewSelectOption(project.ID, project.Name)` to compare against the original string or integer ID, even when the caller supplies a string. Give each key a distinct string representation.

To load options when a caller uses the filter, a table displays it or Filament generates an OpenAPI document, pass a callback to `Options()`. This example assumes your user model has an `IsAdmin` boolean:

```go
import (
	"context"

	"app/models"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
)

filters.NewSelectFilter("status").
	Options(func(ctx context.Context) ([]forms.SelectOption, error) {
		options := []forms.SelectOption{forms.NewSelectOption("open", "Open")}
		if user := auth.User[models.User](ctx); user != nil && user.IsAdmin {
			options = append(options, forms.NewSelectOption("closed", "Closed"))
		}

		return options, nil
	})
```

Callers can sort by any `Sortable(true)` attribute or named sort. Use `Sorts("name")` to limit those choices, `Sorts()` to offer none or `WithoutSorts()` to restore the inherited choices.

`DefaultSort()` may use any readable column or named sort. Ties use the primary key in the same direction.

Call `DefaultSortDirection(db.Desc)` after `DefaultSort("name")` to sort by name descending, using `db.Desc` from `go.laravel.com/db`. On its own, `DefaultSortDirection(db.Desc)` sorts by primary key descending instead of inheriting a sort column. Use `WithoutDefaultSort()` to restore ascending key order.

To vary the default order by caller, pass `func(ctx context.Context) (string, error)` to `DefaultSort()` or `func(ctx context.Context) (db.Direction, error)` to `DefaultSortDirection()`.

### Defining a named sort

Use `SortQuery()` to give an ordering a name. For example, you may sort projects by status and then by name without adding an attribute to the resource:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/models"
)

filament.NewRecordList().
	SortQuery("status_then_name", func(ctx context.Context, query *model.Builder[models.Project], direction db.Direction) *model.Builder[models.Project] {
		return query.OrderByDirection("status", direction).
			OrderByDirection("name", direction)
	}).
	DefaultSort("status_then_name").
	DefaultSortDirection(db.Desc)
```

Return the filtered query with only its ordering changed. Offer the sort only to callers who may infer the values it uses.

Cursor pagination supports a single database column plus the primary key. It excludes named sorts, custom queries and multi-column sorts and rejects them as defaults.

## Setting the page size

By default, callers can request 5, 10, 25 or 50 records per page. Use `Paginated()` to replace those choices and `DefaultPaginationPageOption()` to select one of them:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewRecordList().
	Paginated(10, 25).
	DefaultPaginationPageOption(25)
```

`PaginationPageOptions()` sets the same choices as `Paginated()` using a slice such as `[]int{10, 25}` or `func(ctx context.Context) ([]int, error)`. `DefaultPaginationPageOption()` also accepts `func(ctx context.Context) (int, error)`.

Use `WithoutPaginationPageOptions()` or `WithoutDefaultPaginationPageOption()` to restore each inherited setting independently. The default must be one of the list's permitted sizes, even when the caller supplies `PerPage`.

Without an explicit default, Filament uses 10 if available or the first size otherwise. Zero values for `Page` and `PerPage` use the defaults.

## Choosing a pagination mode

To skip the count on a list, use `filament.PaginationModeSimple` for numbered requests or `filament.PaginationModeCursor` to read from a position in the sort order:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewRecordList().
	PaginationMode(filament.PaginationModeCursor)
```

<DynamicSetting language="go" methods="PaginationMode()" expressions="none" />

Pass `filament.PaginationModeDefault` to `PaginationMode()` to count matching records or use `WithoutPaginationMode()` to restore the inherited mode. Named lists inherit the default list's mode. The [HTTP API](api#reading-a-list) ignores modes set only on the table.

## Defining named lists

Use `Lists(ProjectLists())` to name variations of the default list. For example, add a list of active projects:

```go
import "github.com/filamentphp/filament-laravel-go"

func ProjectLists() map[string]*filament.RecordList {
	return map[string]*filament.RecordList{
		"active": filament.NewRecordList().
			Where("active", true).
			Only("name", "status"),
	}
}
```

Named lists inherit the default list's query restrictions and settings. List conditions don't affect `Find()`, so you can still look up an inactive project by key.

Each `Where()` call adds a condition. To vary a value by caller, pass a callback such as `func(ctx context.Context) (int64, error)` instead of a fixed value. Filament calls it each time you paginate the list.

For more complex conditions, use `ModifyQueryUsing()` on the list with the same model builder as the resource. Each callback adds a restriction to the list.

`Only()` selects attributes by name. The `active` list still accepts the `status` filter, but excludes `budget` and its `cost` filter.

Call `Only()` without arguments to return just the key or `WithoutOnly()` to restore the inherited selection. If `Only()` excludes the inherited default sort column, set a new `DefaultSort()` or call `WithoutDefaultSort()`.

To amend inherited filters, pass `func(ctx context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error)` to `Filters()`. Pass a slice to replace them, including `[]filament.ListFilter{}` to remove them all.

`WithoutList()` removes the default list and its settings. Named lists still use the resource's restrictions.

## Finding a record

Use `projects, err := panel.Resource("projects")` to look up the registered resource. Pass the request context and primary key to `Find()`:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

func FindProject(ctx context.Context, projects filament.ResourceReader) (*filament.Record, error) {
	return projects.Find(ctx, 42)
}
```

`Find()` returns `nil, nil` for a missing or unavailable record. For string keys with leading zeros, pass the exact string, such as `"003"` rather than `3`.

By default, you receive all readable attributes. Use `projects.Find(ctx, 42, "name")` to request only `name`, or pass `[]string{}...` for the key alone.

## Listing records

`projects.Paginate(ctx)` returns the first page without any list configuration. Pass `ListOptions` to select a named list, apply filters and searches or change the order and page size:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

func ActiveProjects(ctx context.Context, projects filament.ResourceReader) (*filament.RecordPage, error) {
	return projects.Paginate(ctx, filament.ListOptions{
		List:      "active",
		Filters:   map[string]any{"status": "open"},
		Sort:      "name",
		Direction: "desc",
		PerPage:   25,
	})
}
```

To apply the [searches configured on the list](api#choosing-which-attributes-to-search), set `Search` and `ColumnSearches`, for example `filament.ListOptions{Search: new("London"), ColumnSearches: map[string]string{"number": "123"}}`.

Use `page.Items()` for the records. `page.Total()` returns `(total, true)` for counted pagination and `(0, false)` otherwise. `page.CurrentPage()` returns `(number, true)` for counted and simple pagination, and `(0, false)` for cursor pagination.

With simple pagination, use `page.HasMorePages()` instead of `page.Total()`. With cursor pagination, if `cursor := page.NextCursor()` or `page.PreviousCursor()` is non-nil, set `options.Cursor = *cursor` instead of `Page`, keeping the same list, filters, general and individual searches, sort and page size. A `nil` cursor means there's no page in that direction.

Use `errors.AsType[filament.InvalidSelection](err)` to identify an invalid `page`, `perPage`, `cursor`, `sort`, `direction`, `filters.{name}`, `search` or `columnSearches.{name}` separately from a configuration or callback error.

## Reading records outside a request

In a job or command, use Laravel's `ctx = auth.WithUser(ctx, &user)` with a trusted user before calling a resource that reads `auth.User[models.User](ctx)`. For the organization example, verify the user's membership and set `ctx = WithMembership(ctx, verified)` once before reading records.

## Resource sub-navigation

Sub-navigation lets users switch between a record's pages, such as a project's view page, two edit pages and a page managing its members. List the pages by name with `RecordSubNavigation()`, and each record page links to them for the same record:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
)

func Projects() *filament.Resource[models.Project] {
	return filament.NewResource[models.Project]().
		Pages(map[string]*filament.Page{
			"index":    filament.NewListRecords("/"),
			"view":     filament.NewViewRecord("/{record}"),
			"edit":     filament.NewEditRecord("/{record}/edit"),
			"settings": filament.NewEditRecord("/{record}/settings").NavigationLabel("Settings"),
			"members": filament.NewManageRelatedRecords("/{record}/members").
				Relationship[models.Project, models.Membership]("members"),
		}).
		RecordSubNavigation("view", "edit", "settings", "members")
}
```

Edit and view pages are labelled "Edit" and "View" by default, and relation pages use their relationship's title. Give a second page of the same type its own `NavigationLabel()`, as `settings` does.

The sub-navigation lists only pages the user can open for the record and the current tenant, and Filament checks them on every request. It's hidden when fewer than two entries remain. Hiding an entry doesn't prevent direct visits, so [authorize the page](custom-pages#authorizing-access) as well.

Each entry uses the page's [navigation label, icon, badge, sort and group](../panels/navigation), set on the page:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewEditRecord("/{record}/settings").
	NavigationLabel("Settings").
	NavigationIcon(filament.HeroiconOutlinedCog6Tooth).
	NavigationBadge(func(ctx *filament.Context) (string, error) {
		project, err := ctx.Subject[models.Project]()
		if err != nil || project.Status != "blocked" {
			return "", err
		}

		return "!", nil
	})
```

To hide a page from the sub-navigation for some records, pass a callback to `RegisterNavigation()`, which receives the record through `ctx.Subject[models.Project]()`.

You may also list `*filament.NavigationItem` links, or pass a callback that receives the record:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewResource[models.Project]().
	RecordSubNavigation(func(ctx *filament.Context, project *models.Project) ([]any, error) {
		entries := []any{"view", "edit"}
		if project.Status == "active" {
			entries = append(entries, "members")
		}

		return append(entries, filament.NewNavigationItem("Repository").
			URL("https://github.com/acme/"+project.Name).
			OpenURLInNewTab(true)), nil
	})
```

### Setting the sub-navigation position for a resource

The sub-navigation appears at the start of the page by default. On small screens, it's a menu above the page header. To change the position for every page of the resource, use `SubNavigationPosition()`. Use `filament.SubNavigationPositionEnd`, or `filament.SubNavigationPositionTop` to show it as tabs above the content:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewResource[models.Project]().
	SubNavigationPosition(filament.SubNavigationPositionTop)
```

To change it for one page, call `SubNavigationPosition()` on the page. You may also set it [for the whole panel](../panels/navigation#setting-the-sub-navigation-position).
