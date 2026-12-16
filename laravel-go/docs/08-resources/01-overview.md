---
title: Overview
---

## Introduction

A resource lets you retrieve one record or a page of records from a model. Register it on a [panel](../panels/overview) using `Resources()`:

```go
import "github.com/filamentphp/filament-laravel-go"

type Project struct {
	ID     int64
	Name   string
	Status string
}

filament.NewPanel("staff").
	Resources(
		filament.NewResource[Project]().
			Attributes([]string{"name", "status"}),
	)
```

This example lets every caller read every project in the model's query. Registering a resource doesn't add a page or HTTP endpoint for that resource.

Filament infers the slug `projects` from `Project`. You may change it with `Slug("work")`. Slugs must be unique within a panel.

Pass all of a panel's resources to `Resources()` together. Calling it again replaces the previous registrations.

## Reading a record or a list

You may use the same resource outside a page, for example in a job. Check the caller's panel access and tenant membership before each read, then pass the context carrying that verified access to `Find()` or `Paginate()`:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/pagination"
)

func ReadProjects(ctx context.Context, panel *filament.Panel, id int64) (*filament.Record, *pagination.Paginator[filament.Record], error) {
	projects, err := panel.Resource("projects")
	if err != nil {
		return nil, nil, err
	}
	project, err := projects.Find(ctx, id)
	if err != nil {
		return nil, nil, err
	}
	page, err := projects.Paginate(ctx, filament.ListOptions{Page: 2})

	return project, page, err
}
```

Each `Record` has the model's primary `Key` and the requested `Attributes`, keyed by database column name. Without `Attributes()`, only the key is returned. Relationships and fields tagged `json:"-"` aren't returned as attributes.

`Find()` returns `nil, nil` if the record is missing or unavailable. `Paginate(ctx)` returns the first page. Use `page.Items()` for its records and `page.Total()` for the number of matching records across all pages.

## Restricting records and attributes

Use `ModifyQueryUsing()` to restrict every lookup and list before counting or loading records. `AuthorizeRecordUsing()` adds a check for individual lookups, including named reads. It doesn't filter lists.

Return the supplied query with your conditions applied. Don't use limits, offsets or unions to restrict access. The list controls ordering and pagination.

For example, your application may put a verified organization membership in `ctx`. Only managers can retrieve closed projects by key or read budgets:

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
}

type Membership struct {
	OrganizationID int64
	Manager        bool
}

type membershipKey struct{}

filament.NewResource[Project]().
	ModifyQueryUsing(func(ctx context.Context, query *model.Builder[Project]) *model.Builder[Project] {
		membership := ctx.Value(membershipKey{}).(Membership)

		return query.WhereEq("organization_id", membership.OrganizationID)
	}).
	AuthorizeRecordUsing(func(ctx context.Context, record *Project) (bool, error) {
		return ctx.Value(membershipKey{}).(Membership).Manager || record.Status != "closed", nil
	}).
	Attributes(func(ctx context.Context) ([]string, error) {
		if ctx.Value(membershipKey{}).(Membership).Manager {
			return []string{"name", "status", "budget"}, nil
		}

		return []string{"name", "status"}, nil
	})
```

## Defining named reads

By default a resource offers one record read and one list read. `Reads()` replaces both defaults. Include each unnamed read you want to keep, or call `Reads()` without arguments to offer no reads.

For example, pass these reads to your resource with `Reads(ProjectReads()...)`:

```go
import "github.com/filamentphp/filament-laravel-go"

func ProjectReads() []filament.Read {
	return []filament.Read{
		filament.NewRecordRead(),
		filament.NewRecordRead("summary").
			Only("name"),
		filament.NewListRead(),
		filament.NewListRead("active").
			Where("active", true).
			Only("name", "status").
			Filters("status").
			Sorts("name").
			DefaultSort("name").
			Paginated(10, 25),
	}
}
```

`Only()` narrows the resource's readable attributes. On either kind of read, `Only()` without arguments returns just the key and `WithoutOnly()` restores the resource's selection.

`Where()` limits this list to active projects. You can still retrieve an inactive project by key if the resource allows it.

## Filtering, sorting and paginating a list

Pass the name of the read and the list options when retrieving records:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/pagination"
)

func ProjectSummary(ctx context.Context, projects filament.ResourceReader, id int64) (*filament.Record, error) {
	return projects.Find(ctx, id, "summary")
}

func ActiveProjects(ctx context.Context, projects filament.ResourceReader) (*pagination.Paginator[filament.Record], error) {
	return projects.Paginate(ctx, filament.ListOptions{
		Read:      "active",
		Filters:   map[string]any{"status": "open"},
		Sort:      "name",
		Direction: "desc",
		Page:      2,
		PerPage:   25,
	})
}
```

`Filters()` allows equality comparisons with scalar values. `Sorts()` lets the caller choose one column and its direction. Each column must still be readable after `Attributes()` and `Only()` apply. Unknown reads, unsupported filters, sorts and page sizes return an error.

Lists sort by primary key unless you set `DefaultSort()` to a readable column. It needn't appear in `Sorts()`. Ties use the primary key in the same direction.

To sort descending by default, use `DefaultSortDirection(db.Desc)` from `go.laravel.com/db`. `WithoutDefaultSort()` restores ascending primary key order.

`Paginated()` replaces the available page sizes of 5, 10, 25 and 50. The default is 10 if available, otherwise the first size. Zero values for `Page` and `PerPage` use the defaults.
