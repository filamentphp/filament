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

Use `NewTextFilter()` for an exact match on a readable attribute, or [`NewSelectFilter()`](select-filters) to [limit the available values](../resources/overview#filtering-and-sorting-a-list). A select filter can use an [enum's labels and descriptions](../resources/enums#using-an-enum-for-options). To choose between true, false and all records, use a [ternary filter](ternary-filters).

To let users combine conditions with AND and OR, add a [query builder](query-builder) to the table.

## Applying a filter by default

Use `Default()` on a `SelectFilter` or `TextFilter` to filter the table when it first loads. Users can remove the filter and choose **Reset** to restore the default:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewSelectFilter("status").
	Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}).
	Default("open")
```

Filament ignores a default that isn't in the select's options. Use `WithoutDefault()` to remove a previously configured default.

You may also pass a callback to `Default()`. It receives `context.Context` and returns a `string`, `int` or `int64` and an `error`.

## Applying filters as users edit

By default, changes take effect when users choose **Apply filters**. Use `DeferFilters(false)` to apply changes as users edit, after a short pause for text input:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	DeferFilters(false)
```

<DynamicSetting language="go" methods="DeferFilters()" expressions="none" />

## Positioning filters

By default, filters open in a dropdown. To display them above the table, pass `filament.FiltersLayoutAboveContent` to `FiltersLayout()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Filters([]filament.ListFilter{
		filters.NewTextFilter("customer"),
		filters.NewTextFilter("reference"),
		filters.NewTextFilter("country"),
	}).
	FiltersLayout(filament.FiltersLayoutAboveContent).
	FiltersFormColumns(3)
```

Use `filament.FiltersLayoutModal` to open the filters in a modal, or `WithoutFiltersLayout()` to restore the dropdown.

<DynamicSetting language="go" methods="FiltersLayout()" expressions="none" />

### Displaying filters above or below the table

Use `filament.FiltersLayoutAboveContentCollapsible` for a panel above the table that starts collapsed, or `filament.FiltersLayoutBelowContent` to display filters below pagination.

### Displaying filters beside the table

`filament.FiltersLayoutBeforeContent` and `filament.FiltersLayoutAfterContent` place filters beside the table. Use `filament.FiltersLayoutBeforeContentCollapsible` or `filament.FiltersLayoutAfterContentCollapsible` for a side panel that starts collapsed. When the table is narrow, the filters open in a dropdown instead.

### Hiding the filter controls

Use `filament.FiltersLayoutHidden` to hide the default controls. Filters you place in the header or footer stay visible. Users can still remove applied filters using their indicators.

### Arranging filters in columns

Above and below the table, filters use one column by default, two at `sm`, three at `lg`, four at `xl` and five at `2xl`. Other layouts use one column.

Pass an integer to `FiltersFormColumns()` to set the number of columns from the `lg` breakpoint up. To use different counts at different breakpoints, pass `filament.Columns`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	FiltersFormColumns(filament.Columns{"md": 2, "xl": 3})
```

Use `WithoutFiltersFormColumns()` to restore the default columns for the current layout.

<DynamicSetting language="go" methods="FiltersFormColumns()" expressions="none" />

## Customizing the filters trigger action

Use `FiltersTriggerAction()` to customize the button that opens the filters. You may also use the action's [modal](../actions/modals) to open the filters in a slide-over:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Filters([]filament.ListFilter{filters.NewTextFilter("customer")}).
	FiltersTriggerAction(func(action *filament.Action) {
		action.Button().
			Label("Refine").
			Modal(schemas.NewModal().
				SlideOver(true))
	})
```

The trigger action controls how the button and modal look. The table supplies the filter fields and footer actions, so you can't add custom modal content or extra footer actions here.

Use `WithoutFiltersTriggerAction()` to restore the default icon button.

## Displaying filters in multiple places

Define the filters once on the table. In the [header or footer](overview#replacing-the-header-and-footer), pass their names to `tables.NewFilters()` to display just those filters. For example, display the [query builder](query-builder) inline, the status in a dropdown and the remaining filters in a modal:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	FiltersTriggerAction(func(action *filament.Action) {
		action.Button()
	}).
	Header(filament.NewSchema(
		tables.NewFilters("queryBuilder").
			Columns(1),
		tables.NewToolbar(
			tables.NewFilters("status").
				Dropdown().
				TriggerAction(func(action *filament.Action) {
					action.Label("Status")
				}),
			tables.NewFilters().
				Modal().
				Columns(2).
				TriggerAction(func(action *filament.Action) {
					action.Label("More filters")
				}),
		),
		tables.NewFilterIndicators(),
	))
```

Filters display inline unless you call `Dropdown()` or `Modal()`. Each filter appears in the first visible panel that names it. The first visible panel without names shows the rest.

**Apply filters**, **Reset** and the trigger's badge apply only to that panel. Unsaved edits in other panels stay in place. `DeferFilters()` and `tables.NewFilterIndicators()` apply to the whole table.

### Overriding the table's settings

Each panel uses its own `Columns()`, then the table's `FiltersFormColumns()`, then the default for that panel's layout. `TriggerAction()` customizes the action after the table's `FiltersTriggerAction()` runs.

Use `WithoutColumns()` or `WithoutTriggerAction()` to restore the table's settings. Use `WithoutLayout()` to restore inline controls.

Replacing the header removes its default controls. Replacing the footer removes the `filament.FiltersLayoutBelowContent` panel. Side panels keep any filters you haven't placed elsewhere.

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

Field defaults apply when the table first loads and when users choose **Reset**. If the defaults fail validation, the filter form shows them as a draft without filtering the records. For example, you may set `Default("30")` on `until` and require the user to fill `from` before applying the filter.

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

### Hiding the filter indicators

Use `HiddenFilterIndicators(true)` to hide the filter and search indicators above the table. The conditions still apply:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	HiddenFilterIndicators(true)
```

<DynamicSetting language="go" methods="HiddenFilterIndicators()" expressions="none" />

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
