---
title: Ternary filters
---

## Introduction

Ternary filters let users choose between true, false and all records. To filter a boolean attribute named `is_featured`, use `NewTernaryFilter()`:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewTernaryFilter("is_featured")
```

True matches records where the attribute is `true`, and false matches records where it is `false`. Records with a `NULL` value match neither. Choosing all removes the filter.

## Using a ternary filter with a nullable attribute

To filter by whether a nullable attribute is filled, use `Nullable()`. For example, unverified users have a `NULL` `email_verified_at` timestamp:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewTernaryFilter("email_verified_at").
	Nullable()
```

True matches filled values, including `false`, and false matches `NULL` values. Use `Boolean()` to compare stored booleans again.

## Customizing the attribute used by a ternary filter

The filter uses the attribute with the same name as the filter. To use another attribute, call `Attribute()`:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewTernaryFilter("verified").
	Nullable().
	Attribute("email_verified_at")
```

## Customizing the ternary filter option labels

Use `TrueLabel()` and `FalseLabel()` to change the true and false options, and `Placeholder()` to change the option that shows all records. The filter indicator uses the filter's label and the chosen option's label:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewTernaryFilter("email_verified_at").
	Label("Email verification").
	Nullable().
	Placeholder("All users").
	TrueLabel("Verified users").
	FalseLabel("Not verified users")
```

<DynamicSetting language="go" methods="Label() Placeholder() TrueLabel() FalseLabel()" expressions="none" />

## Customizing how a ternary filter modifies the query

Use `Queries()` to pass a query callback for the true choice and one for the false choice. Filament groups each callback's conditions so that an `OrWhere()` stays inside the filter. `BlankQuery()` adds a callback that runs when no choice is selected. It runs only with `Queries()`:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/filters"
	"go.laravel.com/model"

	"app/models"
)

filters.NewTernaryFilter("email_verified_at").
	Label("Email verification").
	Placeholder("All users").
	TrueLabel("Verified users").
	FalseLabel("Not verified users").
	Queries(
		func(_ context.Context, query *model.Builder[models.User]) *model.Builder[models.User] {
			return query.WhereNotNull("email_verified_at")
		},
		func(_ context.Context, query *model.Builder[models.User]) *model.Builder[models.User] {
			return query.WhereNull("email_verified_at")
		},
	).
	BlankQuery(func(_ context.Context, query *model.Builder[models.User]) *model.Builder[models.User] {
		return query
	})
```

Each callback receives the context and the scoped builder.

Custom queries make a named condition that doesn't depend on a readable attribute, so only register the filter for callers who may filter by it. Calling `Nullable()` or `Boolean()` afterwards replaces the custom queries.

## Modifying the base query of a ternary filter

Use `BaseQuery()` to modify the builder before the filters' grouped conditions. For example, join the `organizations` table so that the custom queries can filter by it:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/filters"
	"go.laravel.com/model"

	"app/models"
)

filters.NewTernaryFilter("active_organization").
	Label("Active organization").
	BaseQuery(func(_ context.Context, query *model.Builder[models.Project]) *model.Builder[models.Project] {
		return query.Join("organizations", "organizations.id", "=", "organization_id")
	}).
	Queries(
		func(_ context.Context, query *model.Builder[models.Project]) *model.Builder[models.Project] {
			return query.WhereEq("organizations.is_active", true)
		},
		func(_ context.Context, query *model.Builder[models.Project]) *model.Builder[models.Project] {
			return query.WhereEq("organizations.is_active", false)
		},
	)
```

The base query runs with the filter's condition: when users choose true or false, or when they choose all and the filter has a `BlankQuery()`. It receives the context and the scoped builder.

The resource, list and tenant restrictions still apply. Never rely on an optional filter to restrict access to records.

## Building a ternary filter from an attribute

Use `NewTernaryFilterFromAttribute()` to build the filter from a [resource attribute](../resources/attributes). The filter takes the attribute's name and fixed label, and lists leave it out for callers who may not view the attribute:

```go
import (
	"github.com/filamentphp/filament-laravel-go/filters"

	"app/models"
)

filters.NewTernaryFilterFromAttribute(models.UserEmailVerifiedAt).
	Nullable()
```

## Applying a ternary filter by default

Use `Default(true)` to select true when the table first loads, or `Default(false)` to select false. Use `WithoutDefault()` to remove a previously configured default:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewTernaryFilter("is_featured").
	Default(true)
```

<DynamicSetting language="go" methods="Default()" expressions="none" />

A callback may also return a `*bool`, where `nil` leaves the filter unselected.

## Using a ternary filter with your own records or the API

When you [supply your own records](overview#supplying-your-own-records), `options.Filters` contains `true` or `false` for a chosen ternary filter, and leaves it out when users choose all. With `Nullable()`, `true` means the attribute is filled.

Declare the filter on the [resource list](../resources/overview#filtering-and-sorting-a-list) to share it with the [resource API](../resources/api#reading-a-list). Pass `Filters: map[string]any{"is_featured": true}` in the `ListOptions` of `Paginate()` or use `?filter[is_featured]=true` on the API. The API also accepts `1` and `0`, and rejects any other value.
