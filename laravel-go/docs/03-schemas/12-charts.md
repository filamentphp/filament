---
title: Charts
---

## Introduction

Use `Chart` in a page or form schema to plot data with [Chart.js](https://www.chartjs.org/). Pass the chart type to `NewChart()` and the labels and datasets to `Data()`:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewChart("line").
	Heading("Orders").
	Description("Monthly orders by sales channel").
	Data(map[string]any{
		"labels": []string{"Jan", "Feb", "Mar"},
		"datasets": []map[string]any{
			{"label": "Online", "data": []int{16, 29, 23}},
			{"label": "In store", "data": []int{12, 14, 18}, "borderColor": "#0d9488"},
		},
	})
```

The heading and description accept plain text or [filtered HTML](primes#rendering-html). Use `WithoutHeading()` and `WithoutDescription()` to remove them.

<DynamicSetting language="go" methods="NewChart() Heading() Description() Data()" expressions="none" />

## Choosing a chart type

Use `line`, `bar`, `pie`, `doughnut`, `scatter`, `bubble`, `radar` or `polarArea`. Follow the [Chart.js data structures](https://www.chartjs.org/docs/latest/general/data-structures.html) for your chart type. For example, a bubble has an x coordinate, a y coordinate and a radius:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewChart("bubble").
	Heading("Products").
	Data(map[string]any{"datasets": []map[string]any{{
		"label": "Price and sales",
		"data":  []map[string]int{{"x": 12, "y": 40, "r": 8}, {"x": 25, "y": 18, "r": 5}},
	}}})
```

## Loading data from your application

Pass a callback to `Data()` to read from your own models or services. Limit each read to records the current user may access, including on refresh.

This example counts projects by status for the signed-in owner. It requires an [authenticated panel](../panels/overview#protecting-a-panel):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

schemas.NewChart("bar").
	Heading("Projects").
	Data(func(ctx *filament.Context) (map[string]any, error) {
		query, err := ctx.NewQuery[models.Project]()
		if err != nil {
			return nil, err
		}
		projects := query.WhereEq("owner", auth.ID(ctx))
		open, err := projects.WhereEq("status", "open").Count(ctx)
		if err != nil {
			return nil, err
		}
		closed, err := projects.WhereEq("status", "closed").Count(ctx)
		if err != nil || (open == 0 && closed == 0) {
			return nil, err
		}

		return map[string]any{
			"labels":   []string{"Open", "Closed"},
			"datasets": []map[string]any{{"label": "Projects", "data": []int{open, closed}}},
		}, nil
	})
```

## Describing values and trends

Filament lists each series and its values for screen readers. Use `ChartAssistiveContent()` to replace the list with a meaningful summary, especially when the chart uses custom units or complex points:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewChart("line").
	Heading("Sales").
	Data(map[string]any{
		"labels":   []string{"Jan", "Feb"},
		"datasets": []map[string]any{{"data": []int{3, 9}}},
	}).
	ChartAssistiveContent(func(ctx *filament.Context, data map[string]any) (string, error) {
		sales := data["datasets"].([]map[string]any)[0]["data"].([]int)

		return fmt.Sprintf("Sales rose from %d in January to %d in February.", sales[0], sales[1]), nil
	})
```

The callback receives the data already loaded for the plot. Pass or return a `string` or `filament.HTMLString`. Use `WithoutChartAssistiveContent()` to restore the list.

<DynamicSetting language="go" methods="ChartAssistiveContent()" expressions="none" />

## Changing the chart color

Use `Color()` to change the primary color. Set `backgroundColor` and `borderColor` on individual datasets to override the chart color. For pie and doughnut charts, pass a slice of colors to distinguish slices:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewChart("doughnut").
	Heading("Orders").
	Color(filament.ColorInfo).
	Data(map[string]any{
		"labels":   []string{"Paid", "Pending"},
		"datasets": []map[string]any{{"data": []int{35, 11}, "backgroundColor": []string{"#0d9488", "#6366f1"}}},
	})
```

<DynamicSetting language="go" methods="Color()" expressions="none" />

## Setting a maximum height and collapsing the chart

Use `MaxHeight()` to limit the plot's height and `Collapsible(true)` to let users hide it:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewChart("line").
	Heading("Orders").
	MaxHeight("18rem").
	Collapsible(true)
```

Use `WithoutMaxHeight()` to remove the height limit.

<DynamicSetting language="go" methods="MaxHeight() Collapsible()" expressions="none" />

## Setting chart options

Pass [Chart.js options](https://www.chartjs.org/docs/latest/configuration/) to `Options()`. Use JSON values only. Register [plugins and JavaScript callbacks](../../../ui/docs/13-charts.md) in your frontend.

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewChart("bar").
	Heading("Orders").
	Options(map[string]any{
		"plugins": map[string]any{"legend": map[string]any{"display": false}},
		"scales":  map[string]any{"y": map[string]any{"min": 0}},
	})
```

An `Options()` callback may also accept `data map[string]any` after `ctx`. Use `WithoutOptions()` to restore the defaults.

<DynamicSetting language="go" methods="Options()" expressions="none" />

## Filtering chart data

### Choosing from a list of filters

Use `Filters()` to let the user choose which data the chart displays, such as a time period, and `Filter()` to set the default choice. Call `ctx.ChartFilter()` in `Data()` to read the choice:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

schemas.NewChart("line").
	Heading("Orders").
	Filters([][2]string{
		{"week", "Last week"},
		{"month", "Last month"},
		{"year", "This year"},
	}).
	Filter("week").
	Data(func(ctx *filament.Context) (map[string]any, error) {
		since := time.Now().AddDate(0, 0, -7)
		switch ctx.ChartFilter() {
		case "month":
			since = time.Now().AddDate(0, -1, 0)
		case "year":
			since = time.Date(time.Now().Year(), time.January, 1, 0, 0, 0, 0, time.Local)
		}
		query, err := ctx.NewQuery[models.Order]()
		if err != nil {
			return nil, err
		}
		orders, err := query.Where("created_at", ">=", since).Count(ctx)
		if err != nil {
			return nil, err
		}

		return map[string]any{
			"labels":   []string{"Orders"},
			"datasets": []map[string]any{{"label": "Orders", "data": []int{orders}}},
		}, nil
	})
```

Filament rejects any choice that isn't one of the filters, so `ctx.ChartFilter()` always returns one of their values or `""`. Only the plot refreshes when the choice changes. Use `WithoutFilter()` to remove the default choice while keeping the options, or `WithoutFilters()` to remove the choice list.

<DynamicSetting language="go" methods="Filters() Filter()" expressions="none" />

### Adding custom filters

Use `FiltersForm()` to add fields that filter the chart. They open in a dropdown beside the heading. Call `ctx.ChartFilters()` in `Data()` to read their validated values:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

schemas.NewChart("bar").
	Heading("Orders").
	FiltersForm([]filament.Component{
		forms.NewDatePicker("startDate").
			Default(func(ctx *filament.Context) (any, error) {
				return time.Now().AddDate(0, 0, -30).Format(time.DateOnly), nil
			}),
		forms.NewDatePicker("endDate").
			Default(func(ctx *filament.Context) (any, error) {
				return time.Now().Format(time.DateOnly), nil
			}),
	}).
	Data(func(ctx *filament.Context) (map[string]any, error) {
		filters := ctx.ChartFilters()
		query, err := ctx.NewQuery[models.Order]()
		if err != nil {
			return nil, err
		}
		if date, _ := filters["startDate"].(string); date != "" {
			query = query.WhereDate("created_at", ">=", date)
		}
		if date, _ := filters["endDate"].(string); date != "" {
			query = query.WhereDate("created_at", "<=", date)
		}
		orders, err := query.Count(ctx)
		if err != nil {
			return nil, err
		}

		return map[string]any{
			"labels":   []string{"Orders"},
			"datasets": []map[string]any{{"label": "Orders", "data": []int{orders}}},
		}, nil
	})
```

The chart applies each change as the user makes it. While a value is invalid, the field shows its error and the chart keeps the last valid filters. `Options()`, `Empty()` and `ChartAssistiveContent()` callbacks may also call `ctx.ChartFilter()` and `ctx.ChartFilters()`. Use `WithoutFiltersForm()` to remove the fields.

Filter fields can't search the server or use server callbacks that depend on draft field values. Browser expressions can still depend on other fields.

To filter several charts and stats at once, add [filters to the page](../panels/pages#filtering-the-pages-data) instead.

<DynamicSetting language="go" methods="FiltersForm()" expressions="none" />

#### Deferring filter updates

Use `DeferFilters()` to apply the custom filters only when the user clicks **Apply**. **Reset** restores each field's default value:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewChart("bar").
	Heading("Orders").
	FiltersForm([]filament.Component{
		forms.NewDatePicker("startDate"),
	}).
	DeferFilters(true)
```

Closing the dropdown without applying discards the changes.

<DynamicSetting language="go" methods="DeferFilters()" expressions="none" />

#### Customizing the filters button

Use `FiltersTriggerAction()` to customize the button that opens the custom filters. It receives the default icon button:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewChart("bar").
	Heading("Orders").
	FiltersForm([]filament.Component{
		forms.NewDatePicker("startDate"),
	}).
	FiltersTriggerAction(func(action *actions.Action) *actions.Action {
		return action.
			Button().
			Label("Date range")
	})
```

Use `WithoutFiltersTriggerAction()` to restore the default button.

## Customizing the empty state

Filament shows “No data to display” when `Data()` returns an empty map or `nil`. Use `Empty()` to decide when the chart is empty and `EmptyState()` to supply an [empty state](empty-states) with actions or another schema component:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewChart("line").
	Heading("Orders").
	Empty(func(ctx *filament.Context, data map[string]any) (bool, error) {
		datasets, _ := data["datasets"].([]map[string]any)
		if len(datasets) == 0 {
			return true, nil
		}
		orders, _ := datasets[0]["data"].([]int)

		return len(orders) == 0, nil
	}).
	EmptyState(schemas.NewEmptyState("No orders yet").
		Footer([]filament.Component{
			actions.NewAction("createOrder").
				URL("/admin/orders/create"),
		}))
```

An `EmptyState()` callback may customize the default empty state using `func(ctx *filament.Context, emptyState *schemas.EmptyState) (filament.Component, error)`. Use `WithoutEmptyCondition()` and `WithoutEmptyState()` to restore the defaults.

Authorize actions independently of whether the chart is empty. The empty state can't contain fields bound to the surrounding form.

<DynamicSetting language="go" methods="Empty() EmptyState()" expressions="none" />

## Lazy loading and refreshing the chart

By default, Filament reads the data when the page loads and doesn't poll. Use `LazyLoaded(true)` to wait until the plot is visible and `Poll()` to refresh it at an interval:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewChart("line").
	Heading("Orders").
	LazyLoaded(true).
	LazyLoadingPlaceholder(filament.HTMLString("<span>Loading orders…</span>")).
	Poll(10 * time.Second)
```

For a custom empty state, lazy loading or polling, Filament infers a [key](overview#setting-component-keys) from the fixed plain-text heading and state path, such as `orders::chart`. Use `Key()` if the heading is dynamic, HTML, missing or repeated.

Only the plot and its accessible alternative refresh. Use [LazyLoaded(false)](overview#lazy-loading-a-read-only-component) and [WithoutPolling()](polling) to turn these settings off.

If a lazy load or refresh fails temporarily, users can retry with the current form values. Return errors instead of an empty map.

<DynamicSetting language="go" methods="LazyLoaded() LazyLoadingPlaceholder() Poll()" expressions="none" />
