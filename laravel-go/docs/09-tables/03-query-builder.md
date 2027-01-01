---
title: Query builder
---

## Introduction

Add `filters.NewQueryBuilder()` to your table's `Filters()` to let users combine rules with AND and OR. For example, they can find projects whose name contains “migration” or whose code starts with “MIG”:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewQueryBuilder().
	Constraints(
		filters.NewTextConstraint("name"),
		filters.NewTextConstraint("code"),
	)
```

Each constraint must target a direct attribute the caller can view without a record on this table or API list. Filament excludes relationship paths such as `owner.name` and JSON paths such as `metadata->code`, except for [number constraints on related records](#comparing-related-records), and rejects rules on unavailable attributes.

Users can add, edit, clone and delete rules and nested groups. **Apply filters** updates the results and shows a summary of the applied rules. Removing the indicator clears the whole query.

## Inferring constraints from attributes

Omit `Constraints()` to offer text constraints for readable model attributes with a string type and no options, number constraints for integer, float and `numeric.Decimal` fields, date constraints for `date.Date` and `time.Time` fields, and boolean constraints for `bool` fields. Pointers such as `*string`, `*time.Time` and `*bool` qualify too. Number constraints for integers use [`Integer(true)`](#allowing-only-integers), and a table's [count and aggregate columns](#comparing-counts-and-aggregates) also get number constraints:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewQueryBuilder()
```

Filament doesn't infer a constraint for the model's key. Use `Constraints()` to replace inference. To use an [attribute](../resources/attributes)'s label and view rules, pass its case to `filters.NewTextConstraintFromAttribute()`, `filters.NewBooleanConstraintFromAttribute()`, `filters.NewNumberConstraintFromAttribute()` or `filters.NewDateConstraintFromAttribute()`.

## Using text constraints

Users can check whether the text contains, starts with, ends with or equals a value, or choose the opposite of each operator. Filament trims the search text and treats `%` and `_` literally.

Search text can't contain null bytes or produce a pattern longer than 50,000 bytes after escaping and adding wildcards.

Inferred text constraints also offer **Is blank** and **Is filled**. Use `Nullable(true)` to add these operators to an explicit constraint. Blank means `NULL` or an empty string, so `0` counts as filled:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewTextConstraint("code").
	Nullable(true)
```

<DynamicSetting language="go" methods="Nullable()" expressions="none" />

## Using boolean constraints

Use `filters.NewBooleanConstraint()` to filter true and false values. Users can check whether the value is true or false:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewBooleanConstraint("is_archived")
```

Neither operator matches blank values. Inferred boolean constraints also offer **Is blank** and **Is filled**, and `Nullable(true)` adds them to an explicit constraint. Blank means `NULL`, so `false` counts as filled.

<DynamicSetting language="go" methods="Nullable()" expressions="none" />

## Using number constraints

Use `filters.NewNumberConstraint()` to filter numbers. Users can check whether the number is a minimum, a maximum, between two numbers or equal to a number, or choose the opposite of each operator, such as “is less than” or “is not between”:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewNumberConstraint("total")
```

“Is minimum”, “is maximum” and “is between” include the numbers the user enters. Filament validates the numbers on the server and compares them with stored values at their full precision. Rules never match blank numbers, in either direction.

Inferred number constraints on attributes also offer **Is blank** and **Is filled**, and `Nullable(true)` adds them to an explicit constraint. Rules on related values, counts and aggregates don't offer them.

<DynamicSetting language="go" methods="Nullable()" expressions="none" />

### Allowing only integers

Use `Integer(true)` to accept only whole numbers:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewNumberConstraint("stock").
	Integer(true)
```

<DynamicSetting language="go" methods="Integer()" expressions="none" />

### Comparing related records

Target a related attribute that the table shows, such as a `lines.amount` column, to compare related records. Users can choose to compare the sum, average, minimum or maximum of the related values. Without an aggregate, a rule matches when any related record matches:

```go
import (
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("lines.amount")

filters.NewNumberConstraint("amount").
	Attribute("lines.amount").
	Label("Line amount")
```

Rules only compare related records the caller can read, through [relationships](overview#displaying-data-from-relationships) the resource or table allows, and need the caller to view the related attribute. Filament offers only the number operators and custom operators with `BaseQuery()` on these constraints. A `BaseQuery()` callback receives the model's query, not the related value, so it must add the relationship condition itself.

### Comparing counts and aggregates

A number constraint on a column that [counts](overview#counting-relationships) or [aggregates](overview#aggregating-relationships) related records compares the column's value, such as the number of lines on each order:

```go
import (
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("lines_count").
	Counts("lines")

filters.NewNumberConstraint("lines_count").
	Integer(true)
```

## Using date constraints

Use `filters.NewDateConstraint()` to filter dates. Users can check whether the date is after, before or on a date, in a month or in a year, or choose the opposite of each operator:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewDateConstraint("placed_on")
```

“Is after” and “is before” include the chosen date, so “is after 1 March” matches 1 March. Their opposites match the remaining dates. Rules never match blank dates, in either direction. Use `Nullable(true)` to add **Is blank** and **Is filled**. Inferred date constraints offer them already.

“Is after” and “is before” also accept a rolling window, such as the past month or the next 2 weeks, counted from today.

<DynamicSetting language="go" methods="Nullable()" expressions="none" />

### Filtering dates and times

Use `Time(true)` when the attribute stores a date and time, such as a `time.Time` field. Users can then pick a time for “is after” and “is before”, and windows such as the past hour. “Is after” and “is before” include the chosen second:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewDateConstraint("placed_at").
	Time(true)
```

Inferred constraints use `Time(true)` for `time.Time` fields.

<DynamicSetting language="go" methods="Time()" expressions="none" />

### Setting the time zone

Use `Timezone()` to filter in another time zone, such as the user's. Users pick times in it, rolling windows count from its current date and time, and days and years start at its midnight. Filament converts each boundary to UTC, the time zone of stored times, before comparing it with stored values:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewDateConstraint("placed_at").
	Time(true).
	Timezone("America/New_York")
```

Without one, the constraint uses UTC. A date constraint without `Time(true)` uses the time zone only to find today's date for rolling windows.

“Is month” reads the month from the stored value, in UTC.

<DynamicSetting language="go" methods="Timezone()" expressions="none" />

## Limiting the size of the rule tree

By default, Filament allows 50 rules across all groups and 5 levels of groups, counting the outer group as level 1. The server rejects queries that exceed either limit:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewQueryBuilder().
	MaxRules(10).
	MaxNestingDepth(2)
```

Use `WithoutMaxRules()` or `WithoutMaxNestingDepth()` to restore the default.

<DynamicSetting language="go" methods="MaxRules() MaxNestingDepth()" expressions="none" />

## Grouping constraints

Use `Group()` to group constraints in the picker:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewQueryBuilder().
	Constraints(
		filters.NewTextConstraint("name").
			Group("Project"),
		filters.NewTextConstraint("code").
			Group("Project"),
	)
```

## Customizing constraint names and labels

The constraint's name identifies it in submitted rules. Use `Attribute()` when it differs from the column, `Label()` to change the picker label and `AttributeLabel()` to change the label in summaries:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewTextConstraint("title").
	Attribute("name").
	Label("Project title").
	AttributeLabel("Title")
```

Use `WithoutAttribute()` to target the constraint's name again or `WithoutAttributeLabel()` to use its label in summaries.

<DynamicSetting language="go" methods="Attribute() AttributeLabel()" expressions="none" />

<DynamicSetting language="go" methods="Label()" expressions="server" />

## Customizing the constraint icon

Use `Icon()` to change the constraint's icon:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
)

filters.NewTextConstraint("name").
	Icon(filament.HeroiconDocumentText)
```

Use `WithoutIcon()` to remove the icon.

<DynamicSetting language="go" methods="Icon()" expressions="none" />

## Overriding the default operators

Use `Operators()` to replace the available operators. Use `PushOperators()` to append operators or `UnshiftOperators()` to put them first:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/filters"
)

filters.NewTextConstraint("code").
	Operators(
		filters.NewEqualsOperator(),
		filters.NewStartsWithOperator().
			Label(func(ctx context.Context, rule filters.Rule) (string, error) {
				if rule.IsInverse {
					return "Does not begin with", nil
				}
				return "Begins with", nil
			}),
	)
```

Use `Hidden(true)` or `Visible(false)` on an operator to prevent users from selecting or submitting it. An operator and its inverse share the same visibility and settings form.

<DynamicSetting language="go" methods="Label() Hidden() Visible()" expressions="none" />

## Creating custom constraints and operators

Use `Operators()` on a `Constraint` to define its operators. Use `Form()` to collect settings with [filter fields](filters#using-a-custom-filter-form), `Query()` to apply the rule and `Summary()` to describe it in the indicator:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"
)

type Project struct {
	ID int64
	Code string
}

filters.NewConstraint("code").
	Operators(
		filters.NewOperator("matches").
			Label(func(ctx context.Context, rule filters.Rule) (string, error) {
				if rule.IsInverse {
					return "Does not match", nil
				}
				return "Matches", nil
			}).
			Form([]filament.Component{
				forms.NewTextInput("value").
					Required(true).
					Trim(true),
			}).
			Query[Project](func(ctx context.Context, query *model.Builder[Project], rule filters.Rule) *model.Builder[Project] {
				if rule.IsInverse {
					return query.Where(rule.Column, "!=", rule.Settings["value"])
				}
				return query.WhereEq(rule.Column, rule.Settings["value"])
			}).
			Summary(func(ctx context.Context, rule filters.Rule) (string, error) {
				if rule.IsInverse {
					return "Code does not match " + rule.Settings["value"].(string), nil
				}
				return "Code matches " + rule.Settings["value"].(string), nil
			}),
	)
```

`Form()` accepts a callback with `context.Context`. The label and summary callbacks may also take a `filters.Rule`. `rule.Constraint`, `rule.Attribute` and `rule.Operator` identify the constraint, resolved field and operator.

The query and summary receive the validated `rule.Settings`. In the query, `rule.Column` is the qualified column name.

Use `WithoutForm()` to remove the fields or `WithoutSummary()` to restore the default indicator. Use `WithoutQuery()` and `WithoutBaseQuery()` to remove the respective callbacks.

An operator's `BaseQuery()` replaces its `Query()` for that rule.

When adding a blank check to a custom constraint for a numeric attribute, use `filters.NewIsFilledOperator().CastToString(true)` so MySQL and MariaDB don't treat zero as an empty string.

<DynamicSetting language="go" methods="Form() Summary()" expressions="none" />

## Passing rules to the API

Register the query builder on the [resource list](../resources/api#reading-a-list) and declare its readable attributes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
)

type Project struct {
	ID int64
	Name string
	Code string
}

filament.NewResource[Project]().
	Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"),
		filament.NewAttribute("code"),
	}).
	List(filament.NewRecordList().
		Filters([]filament.ListFilter{filters.NewQueryBuilder()})).
	API(true)
```

Send the following JSON as the URL-encoded value of `filter[queryBuilder]`. Each group needs a `boolean` of `and` or `or` and a non-empty `rules` array:

```json
{
    "boolean": "or",
    "rules": [
        { "constraint": "name", "operator": "contains", "settings": { "text": "migration" } },
        { "constraint": "code", "operator": "startsWith", "settings": { "text": "MIG" } }
    ]
}
```

The text operators are `contains`, `startsWith`, `endsWith` and `equals`. Append `.inverse` to negate an operator. `isFilled` and `isFilled.inverse` (blank) take no settings.

The boolean operators are `isTrue` and `isTrue.inverse` (false). They take no settings.

The number operators are `isMin`, `isMax` and `equals`, which take a `number`, and `isBetween`, which takes `from` and `to`. Send numbers as JSON numbers. On tables, rules on related records also take an `aggregate` of `sum`, `avg`, `max` or `min`.

The date operators take these settings:

| Operator | Settings |
| --- | --- |
| `isAfter`, `isBefore` | `date`, or `mode` set to `relative` with a `preset` such as `past_month` |
| `isDate` | `date` |
| `isMonth` | `month`, from `"1"` to `"12"` |
| `isYear` | `year`, from 1 to 9999 |

Send a `date` as `YYYY-MM-DD`, or as `YYYY-MM-DDTHH:MM:SS` in the constraint's time zone when it uses `Time(true)`. A `custom` preset also takes a `tense` of `past` or `future`, a `relative_value` and a `relative_unit` of `day`, `week`, `month`, `quarter` or `year`, or with `Time(true)` also `second`, `minute` or `hour`. Rolling windows must stay between the years 1 and 9999.

For example, find orders placed in the past 30 days:

```json
{
    "boolean": "and",
    "rules": [
        {
            "constraint": "placed_at",
            "operator": "isAfter",
            "settings": { "mode": "relative", "preset": "custom", "tense": "past", "relative_value": 30, "relative_unit": "day" }
        }
    ]
}
```

Use `Key("search")` on the query builder to change the parameter to `filter[search]`. The OpenAPI parameter lists the available operators by constraint in `x-constraints`.

## Filtering other data sources

For [your own records](overview#supplying-your-own-records), define constraints explicitly and apply `options.Filters["queryBuilder"]` in `Records()`. Filament passes the same groups with validated settings and adds the resolved `attribute` to each rule. It doesn't run the operators' database callbacks.

Boolean rules also receive the `value` to match: `true` for `isTrue` and `false` for `isTrue.inverse`. Neither matches `nil`.

Number rules receive their validated numbers as decimal text, such as `"19.99"`, or as `int64` values for [`Integer(true)`](#allowing-only-integers) constraints. Related records and aggregates are only available on model tables.

Date rules also receive the dates to compare, already resolved from rolling windows and time zones. `isMonth` rules receive the `month` number. Other date rules receive a `range` with an inclusive `from` and an exclusive `until`, either of which may be `nil`. Dates are `YYYY-MM-DD`, or ISO 8601 times in UTC with `Time(true)`. An inverse rule matches values outside the range:

```go
var rule = map[string]any{
	"constraint": "placed_at",
	"attribute":  "placed_at",
	"operator":   "isDate",
	"settings":   map[string]any{"date": "2026-03-01"},
	"range":      map[string]any{"from": "2026-02-28T22:00:00+00:00", "until": "2026-03-01T22:00:00+00:00"},
}
```
