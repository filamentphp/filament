---
title: Summaries
---

## Introduction

You may show summaries, such as sums, averages, counts and ranges, below a table's records. Define them on the resource's [list](../resources/overview#filtering-and-sorting-a-list), so the table, the [API](../resources/api#summarizing-records) and your own code read the same figures. Each summary appears under the column with the same name:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

filament.NewResource[models.Order]().
	List(filament.NewRecordList().
		Summarize("total",
			tables.NewSum(),
			tables.NewAverage(),
		))
```

Filament calculates summaries in the database over the records the list matches, after tenancy, the list's query, filters and searches. A table only shows summaries of visible columns.

By default, a table with numbered pagination shows a summary of the current page and of all matching records. When every record fits on one page, it shows one summary. Simple and cursor pagination only summarize the current page, unless you [summarize all records](#choosing-which-summaries-to-show).

## Available summarizers

Filament ships with four summarizers: [average](#average), [count](#count), [range](#range) and [sum](#sum). You may also [create your own](#custom-summaries).

Each summary has an ID, which defaults to the attribute and the summarizer's name, such as `total_sum` or `total_average`. Use `ID()` to choose another one. A summary with the same ID replaces an earlier one:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSum().
	ID("revenue")
```

## Average

`NewAverage()` calculates the average of the non-null values:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

filament.NewRecordList().
	Summarize("rating", tables.NewAverage())
```

## Count

`NewCount()` counts the records. To count only some of them, [scope the dataset](#scoping-the-dataset):

```go
import (
	"context"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
)

filament.NewRecordList().
	Summarize("is_published", tables.NewCount().
		Label("Published").
		Query(func(ctx context.Context, query *db.Query) *db.Query {
			return query.WhereEq("is_published", true)
		}))
```

## Range

`NewRange()` finds the lowest and highest values:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

filament.NewRecordList().
	Summarize("price", tables.NewRange())
```

A range over a single value shows it once.

### Date range

Use `MinimalDateTimeDifference()` to show dates when they fall on different days, and dates with times on the same day. Identical dates and times appear once:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewRange().
	MinimalDateTimeDifference().
	MinimalDateTimeDifferenceTimezone("Europe/Amsterdam")
```

Timestamps display in UTC, unless you set a `MinimalDateTimeDifferenceTimezone()`. Date-only values never move to another day.

### Text range

Use `MinimalTextualDifference()` to show only the beginning of each text, up to the first character that differs:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewRange().
	MinimalTextualDifference()
```

### Including null values in the range

A range leaves out null by default. Use `ExcludeNull(false)` to treat null as the lowest value.

## Sum

`NewSum()` adds up the values:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

filament.NewRecordList().
	Summarize("total", tables.NewSum())
```

The sum and average of no values are empty, while the count is zero. Use a [placeholder](#adding-a-placeholder) to show text instead.

## Setting a label

Use `Label()` to replace the default label, or pass an empty string to remove it. `WithoutLabel()` restores the default:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSum().
	Label("Revenue")
```

### Hiding a summary's label

Use `HiddenLabel(true)` to hide the label visually while keeping it for assistive technology.

## Scoping the dataset

Use `Query()` to narrow the records a summary covers. The callback receives a database query of the summarized records, from a table named after the model's table:

```go
import (
	"context"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
)

tables.NewSum().
	ID("paid").
	Query(func(ctx context.Context, query *db.Query) *db.Query {
		return query.WhereEq("status", "paid")
	})
```

## Formatting

Summaries have their own formatting, like [text entries](../infolists/text-entry). `NewAverage()`, `NewCount()` and `NewSum()` format numbers by default, in English with commas between thousands and up to three decimal places, unless you choose a locale.

### Number formatting

Use `Numeric()` to format a number, and `NumericDecimalPlaces()`, `NumericMaxDecimalPlaces()`, `NumericDecimalSeparator()` or `NumericThousandsSeparator()` to adjust it:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewAverage().
	NumericDecimalPlaces(1)
```

You may choose another locale using `NumericLocale()`, such as the request's locale:

```go
import (
	"context"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/lang"
)

tables.NewAverage().
	NumericDecimalPlaces(1).
	NumericLocale(func(ctx context.Context) (string, error) {
		return lang.Locale(ctx), nil
	})
```

Setting `NumericDecimalSeparator()` or `NumericThousandsSeparator()` overrides the locale.

### Currency formatting

Use `Money()` to format the value as an amount of a currency, with `MoneyDivideBy()` for amounts stored in minor units and `MoneyDecimalPlaces()` to override the currency's decimal places:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSum().
	Money("EUR").
	MoneyDivideBy(100)
```

Use `MoneyLocale()` to choose a locale for the amount:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSum().
	Money("EUR").
	MoneyLocale("de-DE")
```

With `NumericLocale()` or `MoneyLocale()`, the browser formats the rounded number and adds any prefix and suffix. If `Limit()`, HTML or Markdown changes it, the summary shows the formatted text in English instead.

### Limiting text length

Use `Limit()` to shorten long values, and `LimitEnd()` to change the `...` it adds.

### Adding a prefix or suffix

Use `Prefix()` and `Suffix()` to add text around the value. A range adds them to both ends.

### Adding a placeholder

Use `Placeholder()` to show text when the summary is empty.

### Rendering HTML and Markdown

Use `HTML(true)` or `Markdown(true)` to render the formatted value as HTML or Markdown, which the browser sanitizes. `FormatStateUsing()` replaces the number format:

```go
import (
	"context"
	"fmt"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewSum().
	FormatStateUsing(func(ctx context.Context, state any) (any, error) {
		return fmt.Sprintf("<strong>%v</strong>", state), nil
	}).
	HTML(true)
```

<DynamicSetting language="go" methods="Label() HiddenLabel() NumericDecimalPlaces() NumericLocale() Money() MoneyDivideBy() MoneyLocale() Limit() Prefix() Suffix() Placeholder() HTML() Markdown()" expressions="none" />

## Custom summaries

Use `Using()` to calculate a summary yourself. The callback receives the database query of the summarized records and the attribute's column:

```go
import (
	"context"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
)

tables.NewSummarizer().
	ID("first_name").
	Label("First name").
	Using(func(ctx context.Context, query *db.Query, attribute string) (*string, error) {
		return query.Min[*string](ctx, attribute)
	})
```

## Conditionally hiding a summary

Use `Hidden()` or `Visible()` to hide a summary from the table, the API and your own code.

## Restricting summaries to readable attributes

A summary needs an attribute the caller may view without a specific record. Filament leaves out a summary whose attribute has a per-record view rule, because the rule can't apply to a total. For the same reason, a table grouped by such an attribute has no group summaries.

[Data sources](../resources/data-sources) don't support summaries, so adding one to a source's list, or to a resource or table that reads a source, returns a configuration error.

A resource may also summarize a related value, such as `customer.credit`, through a readable to-one relationship, and a table may summarize a relationship aggregate column it displays.

On a many-to-many relationship table, [allow duplicate records](../resources/managing-relationships#allowing-duplicate-records) to include the related record's value once for each link. To summarize a column on the pivot table itself, base the list on a pivot model with its own key.

## Choosing which summaries to show

Use `SummariesPageCondition()` and `SummariesAllTableCondition()` to choose whether the table shows the current page and all matching records. Pass `SummariesAllTableCondition(true)` to summarize all records with simple or cursor pagination:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewRecordList().
	PaginationMode(filament.PaginationModeSimple).
	SummariesAllTableCondition(true)
```

<DynamicSetting language="go" methods="SummariesPageCondition() SummariesAllTableCondition()" expressions="none" />

A standalone table also has `SummariesPageCondition()` and `SummariesAllTableCondition()`. On a resource table, they apply when the list doesn't set them.

## Summarizing groups of records

A [grouped](grouping) table also summarizes each group. A group's summary covers all its records and appears after its last one, so a group that continues on the next page shows its summary there. Cursor pagination doesn't support grouping.

### Showing group summaries in the group heading

Use `SummariesInHeader(true)` to show a group's summary in its heading instead. It stays visible on every page and when the group is collapsed:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewGroup("status").
	SummariesInHeader(true)
```

### Showing only group summaries

Use `GroupsOnly(true)` on the table to hide the records and show one row per group. Pagination then counts groups:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	GroupsOnly(true)
```

Cursor pagination and [supplied records](overview#supplying-your-own-records) are configuration errors on a groups-only table. It orders groups by their keys and ignores `OrderQueryUsing()`. When no group can be summarized, such as a [custom key](#summarizing-groups-with-a-custom-key) group without `GroupQueryUsing()` or a group attribute with a per-record view rule, the table lists its records instead.

### Summarizing groups with a custom key

When a group uses [`GetKeyFromRecordUsing()`](grouping#setting-a-group-key), use `GroupQueryUsing()` to group the summary query by an SQL expression with the same keys. Without it, the group has no summaries:

```go
import (
	"context"
	"strings"
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
)

filament.NewGroup("country").
	GetKeyFromRecordUsing(func(ctx context.Context, record filament.Record) (string, error) {
		country, _ := record.Attributes["country"].(string)
		return strings.ToLower(country), nil
	}).
	GroupQueryUsing(func(ctx context.Context) (db.Expr, error) {
		return db.Raw("lower(country)"), nil
	})
```

The expression reads the records' columns, under the model's table name, and can't take arguments.

## Summarizing records in your own code

Use `Summarize()` on a resource to read summaries of all matching records, for example in a widget. Pass the IDs, and optionally the list, filters and searches the table would use:

```go
import (
	"app/models"
	"context"
	"github.com/filamentphp/filament-laravel-go"
)

func revenue(ctx context.Context, orders *filament.Resource[models.Order]) (any, error) {
	values, err := orders.Summarize(ctx, []string{"revenue"}, filament.ListOptions{
		Filters: map[string]any{"status": "paid"},
	})

	return values["revenue"], err
}
```

The values are raw and keyed by ID, such as a number or nil, or the lowest and highest values of a range. An ID the caller can't read returns `filament.InvalidSelection("summaries")`.

## Summarizing a standalone table

Pass a list with summaries to `List()` on a standalone table:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

tables.NewTable().
	Query[models.Order](model.Query[models.Order]()).
	List(filament.NewRecordList().
		Summarize("total", tables.NewSum())).
	Columns(
		tables.NewTextColumn("number"),
		tables.NewTextColumn("total"),
	)
```

Summaries run on the request's database connection, so a table query that uses `On()` and has summaries is a configuration error.

If you [supply your own records](overview#supplying-your-own-records), only summaries with `UsingRecords()` apply. The callback receives the attribute, the `filament.SummaryScopePage` or `filament.SummaryScopeAll` scope, the current page's records in the page scope, and the options your records callback received:

```go
import (
	"context"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

var tasks []filament.Record

tables.NewSummarizer().
	ID("tasks").
	Label("Tasks").
	UsingRecords(func(ctx context.Context, summary filament.SummaryRecords) (int, error) {
		if summary.Scope == filament.SummaryScopePage {
			return len(summary.Records), nil
		}

		return len(tasks), nil
	})
```
