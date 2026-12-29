---
title: Filters
---

## Introduction

Pass a list of filters to `Filters()`. By default, `NewFilter()` displays a checkbox. Filament applies its `Query()` only when the user enables the filter:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

type Project struct {
	ID int64
	Name string
	Featured bool
}

tables.NewTable().
	Query[Project](model.Query[Project]()).
	Columns(tables.NewTextColumn("name")).
	Filters([]filament.ListFilter{
		filters.NewFilter("featured").
			Label("Featured only").
			Query[Project](func(ctx context.Context, query *model.Builder[Project]) *model.Builder[Project] {
				return query.WhereEq("featured", true)
			}),
	})
```

Filament groups each `Query()` callback's conditions so that an `OrWhere()` stays inside that filter. A named condition doesn't depend on a readable attribute, so only register it for callers who may filter by it.

Use `NewTextFilter()` for an exact match on a readable attribute, or `NewSelectFilter()` to [limit the available values](../resources/overview#filtering-and-sorting-a-list). A select filter can use an [enum's labels and descriptions](../resources/enums#using-an-enum-for-options).

To let users combine conditions with AND and OR, add a [query builder](query-builder) to the table.

## Using a toggle instead of a checkbox

Use `Toggle()` instead of a checkbox and `Default(true)` to enable the filter when the table first loads:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/filters"
	"go.laravel.com/model"
)

type Project struct {
	ID int64
	Featured bool
}

filters.NewFilter("featured").
	Toggle().
	Default(true).
	Query[Project](func(ctx context.Context, query *model.Builder[Project]) *model.Builder[Project] {
		return query.WhereEq("featured", true)
	})
```

Use `Checkbox()` to restore the checkbox, `FormComponent()` to supply a boolean field constructor or `ModifyFormFieldUsing()` to customize the field.

<DynamicSetting language="go" methods="Label() Default()" expressions="none" />

## Using a custom filter form

Pass fields and layouts to `Form()`. The query receives the validated data, including any field transformations:

```go
import (
	"context"
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"
)

type Project struct {
	ID int64
	Budget int64
}

filters.NewFilter("cost").
	Form([]filament.Component{
		forms.NewTextInput("from").
			Integer(),
		forms.NewTextInput("until").
			Integer(),
	}).
	Query[Project](func(ctx context.Context, query *model.Builder[Project], data map[string]any) *model.Builder[Project] {
		if data["from"] != nil {
			query = query.Where("budget", ">=", data["from"])
		}
		if data["until"] != nil {
			query = query.Where("budget", "<=", data["until"])
		}
		return query
	}).
	IndicateUsing(func(ctx context.Context, data map[string]any) ([]*filters.Indicator, error) {
		var indicators []*filters.Indicator
		if data["from"] != nil {
			indicators = append(indicators, filters.NewIndicator(fmt.Sprint("From ", data["from"])).
				RemoveField("from"))
		}
		if data["until"] != nil {
			indicators = append(indicators, filters.NewIndicator(fmt.Sprint("Until ", data["until"])).
				RemoveField("until"))
		}
		return indicators, nil
	})
```

Use fields suitable for direct submission. Use fixed select options instead of server search. Uploads, repeaters, lazy loading and polling aren't supported.

Field defaults apply only when the table first loads. If the defaults fail validation, the filter form shows them as a draft without filtering the records. For example, you may set `Default("30")` on `until` and require the user to fill `from` before applying the filter.

Use `WithoutForm()` to return to a boolean filter.

<DynamicSetting language="go" methods="Form()" expressions="none" />

## Customizing the filter indicators

By default, an active filter displays its label above the table. Use `Indicator()` to change it, or `IndicateUsing()` to return one indicator for each filled field as shown above.

Call `RemoveField("from")` to clear just that field when the user removes the indicator. Without a field name, removing the indicator clears the whole filter.

To hide the remove button, use `Removable(false)`. Users can still edit or reset the filter:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
)

filters.NewIndicator("Featured only").
	Color(filament.ColorSuccess).
	Removable(false)
```

<DynamicSetting language="go" methods="Label() Color() Removable() RemoveField()" expressions="none" />

## Modifying the base query

Use `BaseQuery[Project]()` to modify the builder before any grouped filter conditions run. For example, join the `tasks` table in `BaseQuery()` and filter by `tasks.status` in `Query()`:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/filters"
	"go.laravel.com/model"
)

type Project struct {
	ID int64
}

filters.NewFilter("hasOpenTasks").
	BaseQuery[Project](func(ctx context.Context, query *model.Builder[Project]) *model.Builder[Project] {
		return query.Join("tasks", "tasks.project_id", "=", "id")
	}).
	Query[Project](func(ctx context.Context, query *model.Builder[Project]) *model.Builder[Project] {
		return query.WhereEq("tasks.status", "open")
	})
```

Add conditions to the supplied builder. For alternatives, use `OrWhere()` or pass a subquery to `WhereIn()`. Returning a `Union()` or `UnionAll()` directly adds a separate branch that other filters won't constrain.

The resource, list and tenant restrictions still apply. Never rely on an optional filter to restrict access to records.

## Filtering other data sources

Declare filters on the [resource list](../resources/overview#filtering-and-sorting-a-list) to share them with the [resource API](../resources/api#reading-a-list). Pass filter values to `Paginate()` using `ListOptions`. Neither read applies a table filter's default value:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.ListOptions{Filters: map[string]any{
	"featured": true,
	"cost": map[string]any{"from": 30},
}}
```

For [custom records](overview#supplying-your-own-records), apply the validated filters in `options.Filters` yourself.
