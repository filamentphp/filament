---
title: Stats
---

## Introduction

Use `Stat` in a page or form schema to show a labelled value, such as total revenue. Pass the label and the value to `NewStat()`:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewStat("Unique views", "192.1k")
```

The label, value, description and placeholder accept plain text or [filtered HTML](primes#rendering-html).

<DynamicSetting language="go" methods="NewStat() Label() Value()" expressions="none" />

## Grouping stats

Put stats in a [section](sections) to give them a heading and description, and use `Columns()` to arrange them responsively:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Analytics").
	Description("An overview of this month.").
	Contained(false).
	Columns(filament.Columns{"md": 3}).
	Schema([]filament.Component{
		schemas.NewStat("Unique views", "192.1k"),
		schemas.NewStat("Bounce rate", "21%"),
		schemas.NewStat("Average time on page", "3:12"),
	})
```

Use a [grid](layouts) instead when the group needs no heading.

## Loading the value from your application

Pass a callback to `NewStat()` or `Value()` to read from your own models or services. Limit each read to records the current user may access, including on refresh. Showing a stat doesn't authorize reading its data.

The value may be text, a number, a bool, a `filament.HTMLString`, a `numeric.Decimal` or a pointer to one of these, and a callback returns one of them. A `nil` pointer shows the [placeholder](#setting-a-placeholder).

This example counts the signed-in owner's open projects. It requires an [authenticated panel](../panels/overview#protecting-a-panel):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

schemas.NewStat("Open projects", func(ctx *filament.Context) (int, error) {
	query, err := ctx.NewQuery[models.Project]()
	if err != nil {
		return 0, err
	}

	return query.
		WhereEq("owner", auth.ID(ctx)).
		WhereEq("status", "open").
		Count(ctx)
})
```

### Filtering stats with the page's filters

To filter several stats by the same values, such as a date range on a dashboard, add [filters to the page](../panels/pages#filtering-the-pages-data) and read them with `ctx.PageFilters()`. Each stat that reads them refreshes when they change.

### Showing stats for a table's records

To show figures for the records a table on the page lists, such as above a resource's list, read [the page table's query](../resources/listing-records#showing-stats-for-the-listed-records).

## Formatting the value

Use `Numeric()` and `Money()` to format a number in English, as on a [text entry](../infolists/text-entry#number-formatting), with the same `Numeric...()` and `Money...()` options. Add a unit with `Prefix()` or `Suffix()`. Zero is a value, so it keeps its format and unit:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewStat("Revenue", 0).
	Money("EUR")

schemas.NewStat("Response time", 0).
	Numeric().
	Suffix(" ms")
```

`Numeric()`, `Money()` and `FormatStateUsing()` replace each other. A `FormatStateUsing()` callback receives the value after `ctx` and returns text, an integer, a bool or a `filament.HTMLString`. A blank result shows the [placeholder](#setting-a-placeholder), and HTML values aren't formatted. Use `WithoutFormatStateUsing()` to show the value unformatted.

Use `NumericLocale()` or `MoneyLocale()` to display the number in another locale, such as the app's current locale. Use `WithoutNumericLocale()` or `WithoutMoneyLocale()` to restore English:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/lang"
)

schemas.NewStat("Revenue", 123_450).
	Money("EUR").
	MoneyDivideBy(100).
	MoneyLocale(func(ctx *filament.Context) (string, error) { return lang.Locale(ctx), nil })
```

<DynamicSetting language="go" methods="NumericDecimalPlaces() NumericMaxDecimalPlaces() NumericLocale() NumericDecimalSeparator() NumericThousandsSeparator() Money() MoneyDivideBy() MoneyLocale() MoneyDecimalPlaces() Prefix() Suffix()" expressions="none" />

## Setting a placeholder

Filament shows “No data” when the value is `nil`, an empty string or only whitespace. Use `Placeholder()` to show other text:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewStat("Unique views", nil).
	Placeholder("Not tracked yet")
```

`0`, `"0"` and `false` are values, so they never show the placeholder. Use `WithoutPlaceholder()` to restore “No data”.

## Adding a description and icon

Use `Description()` to add text below the value and `DescriptionIcon()` to add an icon after it. Use `DescriptionIconPosition(filament.IconPositionBefore)` to put the icon first. `Icon()` adds an icon beside the label:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewStat("Unique views", "192.1k").
	Icon(filament.HeroiconOutlinedEye).
	Description("32k increase").
	DescriptionIcon(filament.HeroiconArrowTrendingUp).
	DescriptionIconPosition(filament.IconPositionBefore)
```

Use `WithoutIcon()`, `WithoutDescription()` or `WithoutDescriptionIcon()` to remove them.

<DynamicSetting language="go" methods="Description() DescriptionIcon() DescriptionIconPosition() Icon()" expressions="none" />

## Changing the color

Use `Color()` to color the description and the [trend chart](#adding-a-trend-chart). Use `DescriptionColor()` or `ChartColor()` to color only one of them. You may use a semantic color like `filament.ColorSuccess`, a palette like `filament.ColorIndigo` or a [custom color](primes#using-custom-colors):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewStat("Bounce rate", "21%").
	Description("7% increase").
	Color(filament.ColorDanger)
```

Don't rely on color alone to show whether a change is good or bad. Say so in the description.

<DynamicSetting language="go" methods="Color() DescriptionColor() ChartColor()" expressions="none" />

## Adding a trend chart

Use `Chart()` to draw the stat's recent values as a small line chart. Pass the values in order, as a `[]int`, `[]int64` or `[]float64`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewStat("Unique views", "192.1k").
	Chart([]float64{7, 2, 10, 3, 15}).
	Color(filament.ColorSuccess)
```

To label the values, pass `schemas.StatChartPoint` values. A `nil` value marks a missing point, as it does in a `[]*float64`:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewStat("Unique views", "192.1k").
	Chart([]schemas.StatChartPoint{
		{Label: "Mon", Value: new(7.0)},
		{Label: "Tue"},
		{Label: "Wed", Value: new(10.0)},
	})
```

Screen readers announce the values. Without a `Description()`, Filament describes the trend in words, such as “Up overall”, by comparing the first and last values. Use `WithoutChart()` to remove the chart.

A `Chart()` callback runs on each read, like a `Value()` callback, and returns one of the same slices.

<DynamicSetting language="go" methods="Chart()" expressions="none" />

## Linking to a page

Use `URL()` to make the whole stat a link, labelled by the stat's label. Use `OpenURLInNewTab(true)` to open it in a new tab:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewStat("Open orders", 12).
	URL("/admin/orders").
	OpenURLInNewTab(true)
```

The browser allows only relative and HTTP(S) URLs. Use `WithoutURL()` to remove the link. For other interactions, put an [action](../actions/overview) beside the stat.

<DynamicSetting language="go" methods="URL() OpenURLInNewTab()" expressions="none" />

## Lazy loading and refreshing a stat

By default, Filament reads the value when the page loads and doesn't poll. Use [`LazyLoaded(true)`](overview#lazy-loading-a-read-only-component) to wait until the stat is visible, [`Poll()`](polling) to refresh it at an interval and [`Realtime(true)`](realtime) to refresh it when its data changes:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

schemas.NewStat("Open projects", func(ctx *filament.Context) (int, error) {
	query, err := ctx.NewQuery[models.Project]()
	if err != nil {
		return 0, err
	}

	return query.
		WhereEq("status", "open").
		Count(ctx)
}).
	LazyLoaded(true).
	Poll(10 * time.Second)
```

The whole stat refreshes, including its chart. To refresh a stat about one record when its changes are committed, follow [Refreshing a read-only component](realtime#refreshing-a-read-only-component). To refresh a count of a resource's records, use [`RealtimeList()`](realtime#refreshing-when-a-resources-records-change). For these settings, Filament infers a [key](overview#setting-component-keys) from the fixed plain-text label and state path, such as `open-projects::stat`. Use `Key()` if the label is dynamic, HTML or repeated. Use `LazyLoaded(false)`, `WithoutPolling()` and `WithoutRealtimeList()` to turn these settings off.

If a load or refresh fails, users can retry with the current form values. Return errors instead of `nil`, which shows the placeholder.

<DynamicSetting language="go" methods="LazyLoaded() Poll() Realtime()" expressions="none" />

## Styling stats

Stats use the `.fi-wi-stats-overview-stat` class. Its parts use `-label`, `-value`, `-placeholder`, `-description` and `-chart` suffixes. To change how the trend chart draws in your theme, set these properties as unitless numbers or keywords:

```css
.fi-wi-stats-overview-stat {
    --stat-chart-border-width: 1;
    --stat-chart-line-tension: 0;
    --stat-chart-fill: none;
}
```

`--stat-chart-fill` accepts `start`, `end`, `origin`, `stack` or `none`. The chart takes its color from [`Color()`](#changing-the-color). To change it in your theme, style `.fi-wi-chart-border-color` and `.fi-wi-chart-bg-color` inside `.fi-wi-stats-overview-stat-chart`.

Use `ExtraAttributes()` to style one stat, for example with a class:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewStat("Revenue", 0).
	ExtraAttributes(map[string]string{"class": "revenue-stat"})
```

## Sharing settings between stats

To give several stats the same settings, such as a placeholder, return a new stat from a function in your application:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func moneyStat(label string, cents int) *schemas.Stat {
	return schemas.NewStat(label, cents).
		Money("EUR").
		MoneyDivideBy(100).
		Placeholder("Not available")
}

moneyStat("Revenue", 125_000).
	Color(filament.ColorSuccess)
```
