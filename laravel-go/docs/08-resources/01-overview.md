---
title: Overview
---

## Introduction

A resource lets you find a model by its primary key or retrieve a page of records. Use `Attributes()` to choose which values to return alongside the key:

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

This example allows every caller to read every project in the model's query. Without `Attributes()`, callers still receive each record's key.

## Finding a record and listing records

Check the caller's [access](../security/authorizing-users) before each operation, including outside a page. Pass the context carrying that verified access to the resource:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/pagination"
)

func ReadProjects(ctx context.Context, projects filament.ResourceReader) (*filament.Record, *pagination.Paginator[filament.Record], error) {
	project, err := projects.Find(ctx, 42, "name")
	if err != nil {
		return nil, nil, err
	}
	page, err := projects.Paginate(ctx, filament.ListOptions{Sort: "name", Page: 2})
	if err != nil {
		return nil, nil, err
	}

	return project, page, nil
}
```

`Find()` returns `nil, nil` for a missing or unavailable record. Omit the column names to receive all readable attributes, or pass `[]string{}...` for the key alone.

Each `Record` has a `Key` and an `Attributes` map keyed by database column name. Filament leaves out relationships and fields tagged `json:"-"`.

`Paginate(ctx)` returns the first page without any list configuration. Use `page.Items()` for its records and `page.Total()` for the number of matching records across all pages.

## Registering a resource on a panel

Use `Resources()` to add resources to a [panel](../panels/overview). Filament infers the slug `projects` from `Project`:

```go
import "github.com/filamentphp/filament-laravel-go"

func StaffPanel(projects filament.ResourceReader) *filament.Panel {
	return filament.NewPanel("staff").
		Pages().
		Resources(projects)
}
```

Pass `Projects()` to `StaffPanel()`, then use `projects, err := panel.Resource("projects")` to look it up. You may change the slug with `Slug("work")`. Each call to `Resources()` adds to the panel. Slugs must be unique within it.

`Pages()` removes the panel's default dashboard. Registering a resource or naming a list doesn't create a page, tab or HTTP endpoint.

## Restricting records

Use `ModifyQueryUsing()` to restrict both lookups and lists before Filament counts or loads records. Replace the earlier `Project` and `Projects()` declarations with these to limit projects to the organization in a verified `Membership`:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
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

func Projects() *filament.Resource[Project] {
	return filament.NewResource[Project]().
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[Project]) *model.Builder[Project] {
			membership, ok := ctx.Value(membershipKey{}).(Membership)
			if !ok {
				return query.WhereIn("id", []int64{})
			}

			return query.WhereEq("organization_id", membership.OrganizationID)
		}).
		AuthorizeRecordUsing(func(ctx context.Context, record *Project) (bool, error) {
			membership, ok := ctx.Value(membershipKey{}).(Membership)

			return ok && (membership.Manager || record.Status != "closed"), nil
		})
}
```

Pass `WithMembership(ctx, verified)` to `Find()` or `Paginate()`. A missing membership matches no projects.

Each `ModifyQueryUsing()` call adds a restriction. Return the supplied builder with your conditions applied, without limits, offsets or unions.

`AuthorizeRecordUsing()` checks `Find()` only, so non-managers can still see closed projects in lists. Calling it again replaces the previous check.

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

Both the group and the attribute must allow access. The group's members appear alongside `name` and `status`. Filament omits unavailable attributes and rejects filters and sorts on them. Hiding a form field doesn't restrict a resource attribute.

`Readable()` and `Sortable()` accept a `bool` or `func(ctx context.Context) (bool, error)`. To choose attributes for each caller, pass `func(ctx context.Context) ([]filament.ResourceAttribute, error)` to the resource's `Attributes()`.

## Filtering and sorting a list

Use `List(ProjectList())` to configure the default list. `Filter` compares an attribute with a scalar value. `SelectFilter` accepts only keys from its options:

```go
import "github.com/filamentphp/filament-laravel-go"

func ProjectList() *filament.RecordList {
	return filament.NewRecordList().
		Filters([]filament.ListFilter{
			filament.NewSelectFilter("status").
				Options(map[string]string{"open": "Open", "closed": "Closed"}),
			filament.NewFilter("cost").
				Attribute("budget"),
		}).
		DefaultSort("name").
		Paginated(10, 25)
}
```

By default, a filter uses the attribute of the same name. In this example, `cost` filters `budget`. Use `WithoutAttribute()` to restore the original mapping. A record must match every supplied filter.

Callers can sort by any `Sortable(true)` attribute. Use `Sorts("name")` to limit those choices, `Sorts()` to offer none or `WithoutSorts()` to restore the inherited choices.

`DefaultSort()` may use any readable column. Ties use the primary key in the same direction. Use `DefaultSortDirection(db.Desc)` from `go.laravel.com/db` for descending order or `WithoutDefaultSort()` to restore ascending key order.

`Paginated()` replaces the page sizes of 5, 10, 25 and 50. The default is 10 when available, otherwise the first size. Zero values for `Page` and `PerPage` use the defaults.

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

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/pagination"
)

func ActiveProjects(ctx context.Context, projects filament.ResourceReader) (*pagination.Paginator[filament.Record], error) {
	return projects.Paginate(ctx, filament.ListOptions{
		List:      "active",
		Filters:   map[string]any{"status": "open"},
		Sort:      "name",
		Direction: "desc",
		PerPage:   25,
	})
}
```

To amend inherited filters, pass `func(ctx context.Context, filters []filament.ListFilter) ([]filament.ListFilter, error)` to `Filters()`. Pass a slice to replace them, including `[]filament.ListFilter{}` to remove them all.

`WithoutList()` removes the default list and its settings. Named lists still use the resource's restrictions. `Paginate()` returns an error for unavailable lists, filters, sorts and page sizes.
