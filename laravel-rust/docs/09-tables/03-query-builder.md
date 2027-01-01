---
title: Query builder
---

## Introduction

Add `QueryBuilder` to an existing table's `filters()` to let users combine rules with AND and OR. For example, they can find projects whose name contains “migration” or whose status starts with “open”:

```rust
use filament::query_builder::TextConstraint;
use filament::resources::filters::QueryBuilder;

use crate::models::Project;

let filter: QueryBuilder = QueryBuilder::new()
    .constraints([
        TextConstraint::new(Project::name),
        TextConstraint::new(Project::status),
    ]);
```

Each constraint must target an attribute the caller can view without a record on this table or API list. Filament omits unavailable constraints and rejects submitted rules that use them.

Use direct attributes only. Relationship paths such as `owner.name` and JSON paths such as `metadata->code` aren't supported, except for [number constraints on related records](#comparing-related-records).

Users can add, edit, clone and delete rules and nested groups. **Apply filters** updates the results and shows a summary of the applied rules. Removing the indicator clears the whole query.

## Inferring constraints from attributes

Omit `constraints()` to offer text constraints for readable model attributes with a known string type and no options, number constraints for integer, float and `Decimal` attributes, date constraints for date and date-time attributes, and boolean constraints for `bool` attributes. Pass typed columns such as `Project::name` so Filament can recognize `String`, integer types, `f32`, `f64`, `Decimal`, `Date`, `DateTime`, `Timestamp`, `ZonedDateTime` and `bool`, with or without `Option`. Inferred number and date constraints are nullable, integer attributes get [`integer(true)`](#allowing-only-integers), and `Timestamp`, `ZonedDateTime` and civil `DateTime` attributes get `time(true)`. A table's [count and aggregate columns](#comparing-counts-and-aggregates) also get number constraints:

```rust
use filament::resources::filters::QueryBuilder;
use filament::tables::{Table, TextColumn};

use crate::models::Project;

Table::new()
    .columns([TextColumn::new(Project::name)])
    .filters([QueryBuilder::new()])
```

Filament doesn't infer a constraint for the model's key. Use `constraints()` to replace inference, including for columns declared by name alone. To use an [attribute](../resources/attributes)'s label and view rules, pass its enum variant to `TextConstraint::from_attribute()`, `BooleanConstraint::from_attribute()`, `NumberConstraint::from_attribute()` or `DateConstraint::from_attribute()`.

## Using text constraints

Users can check whether the text contains, starts with, ends with or equals a value, or choose the opposite of each operator. Filament trims the search text and treats `%` and `_` literally.

Search text can't contain null bytes or produce a pattern longer than 50,000 bytes after escaping and adding wildcards.

Inferred text constraints also offer **Is blank** and **Is filled**. Use `nullable(true)` to add these operators to an explicit constraint. Blank means `null` or an empty string, so `0` counts as filled:

```rust
use filament::query_builder::{Constraint, TextConstraint};

let name: Constraint = TextConstraint::new("name")
    .nullable(true);
```

`nullable()` also accepts a callback receiving the caller.

## Using boolean constraints

Use `BooleanConstraint` to filter true and false values. Users can check whether the value is true or false:

```rust
use filament::query_builder::{BooleanConstraint, Constraint};

let is_archived: Constraint = BooleanConstraint::new("is_archived");
```

Neither operator matches blank values. Inferred boolean constraints also offer **Is blank** and **Is filled**, and `nullable(true)` adds them to an explicit constraint. Blank means `null`, so `false` counts as filled.

`nullable()` also accepts a callback receiving the caller.

## Using number constraints

Use `NumberConstraint` to filter numbers. Users can check whether the number is a minimum, a maximum, between two numbers or equal to a number, or choose the opposite of each operator, such as “is less than” or “is not between”:

```rust
use filament::query_builder::{Constraint, NumberConstraint};

use crate::models::Project;

let budget: Constraint = NumberConstraint::new(Project::budget);
```

“Is minimum”, “is maximum” and “is between” include the numbers the user enters. Filament validates the numbers on the server and compares them with stored values at their full precision. Rules never match blank numbers, in either direction.

Inferred number constraints on attributes also offer **Is blank** and **Is filled**, and `nullable(true)` adds them to an explicit constraint. Rules on related values, counts and aggregates don't offer them.

`nullable()` also accepts a callback receiving the caller.

### Allowing only integers

Use `integer(true)` to accept only whole numbers:

```rust
use filament::query_builder::{Constraint, NumberConstraint};

let stock: Constraint = NumberConstraint::new("stock")
    .integer(true);
```

`integer()` also accepts a callback receiving the caller. It only affects the number operators.

### Comparing related records

Target a related field that the table shows, such as a `tasks.hours` column, to compare related records. Users can choose to compare the sum, average, minimum or maximum of the related values. Without an aggregate, a rule matches when any related record matches:

```rust
use filament::query_builder::NumberConstraint;
use filament::resources::filters::QueryBuilder;
use filament::tables::{Table, TextColumn};

let table: Table = Table::new()
    .columns([TextColumn::new("tasks.hours")])
    .filters([QueryBuilder::new()
        .constraints([
            NumberConstraint::new("hours")
                .attribute("tasks.hours")
                .label("Task hours"),
        ])]);
```

Rules only compare related records the caller can read, through relationships the resource or table allows, and need the caller to view the related field. Filament offers only the number operators and custom operators with `base_query()` on these constraints. A `base_query()` callback receives the model's query, not the related value, so it must add the relationship condition itself.

### Comparing counts and aggregates

A number constraint on a column that [counts](overview#counting-relationships) or [aggregates](overview#aggregating-relationships) related records compares the column's value, such as the number of tasks in each project:

```rust
use filament::query_builder::NumberConstraint;
use filament::resources::filters::QueryBuilder;
use filament::tables::{Table, TextColumn};

use crate::models::Project;

let table: Table = Table::new()
    .columns([TextColumn::new("tasks_count")
        .counts(Project::tasks)])
    .filters([QueryBuilder::new()
        .constraints([
            NumberConstraint::new("tasks_count")
                .integer(true),
        ])]);
```

## Using date constraints

Use `DateConstraint` to filter dates. Users can check whether the date is after, before or on a date, in a month or in a year, or choose the opposite of each operator:

```rust
use filament::query_builder::{Constraint, DateConstraint};

let placed_on: Constraint = DateConstraint::new("placed_on");
```

“Is after” and “is before” include the chosen date, so “is after 1 March” matches 1 March. Their opposites match the remaining dates. Rules never match blank dates, in either direction. Use `nullable(true)` to add **Is blank** and **Is filled**.

“Is after” and “is before” also accept a rolling window, such as the past month or the next 2 weeks, counted from today.

`nullable()` also accepts a callback receiving the caller.

### Filtering dates and times

Use `time(true)` when the attribute stores a date and time. Users can then pick a time for “is after” and “is before”, and windows such as the past hour. “Is after” and “is before” include the chosen second:

```rust
use filament::query_builder::{Constraint, DateConstraint};

let placed_at: Constraint = DateConstraint::new("placed_at")
    .time(true);
```

On a civil `DateTime` field, pass the typed column to `DateConstraint::new()`, such as `DateConstraint::new(Order::placed_at)`, rather than a name, so Filament compares it as stored.

`time()` also accepts a callback receiving the caller. It only affects the date operators.

### Setting the time zone

Use `timezone()` to filter in another IANA time zone, such as the user's. Users pick times in it, rolling windows count from its current date and time, and days and years start at its midnight. Filament converts each boundary to UTC before comparing it with stored values:

```rust
use filament::query_builder::{Constraint, DateConstraint};

let placed_at: Constraint = DateConstraint::new("placed_at")
    .time(true)
    .timezone("America/New_York");
```

Without one, the constraint uses UTC. A date constraint without `time(true)` uses the time zone only to find today's date for rolling windows.

“Is month” reads the month from the stored value, in UTC.

`timezone()` also accepts a callback receiving the caller. It only affects the date operators.

## Limiting the size of the rule tree

By default, Filament allows 50 rules across all groups and 5 levels of groups, counting the outer group as level 1. The server rejects queries that exceed either limit:

```rust
use filament::resources::filters::QueryBuilder;

let filter: QueryBuilder = QueryBuilder::new()
    .max_rules(10)
    .max_nesting_depth(2);
```

Both limits accept a callback receiving the caller. Use `without_max_rules()` or `without_max_nesting_depth()` to restore the corresponding default.

## Grouping constraints

Use `group()` to group constraints in the picker:

```rust
use filament::query_builder::TextConstraint;
use filament::resources::filters::QueryBuilder;

use crate::models::Project;

let filter: QueryBuilder = QueryBuilder::new()
    .constraints([
        TextConstraint::new(Project::name)
            .group("Project"),
        TextConstraint::new(Project::status)
            .group("Project"),
    ]);
```

## Customizing constraint names and labels

The constraint's name identifies it in submitted rules. Use `attribute()` when it differs from the column, `label()` to change the picker label and `attribute_label()` to change the label in summaries:

```rust
use filament::query_builder::{Constraint, TextConstraint};

use crate::models::Project;

let title: Constraint = TextConstraint::new("title")
    .attribute(Project::name)
    .label("Project title")
    .attribute_label("Title");
```

`attribute()` also accepts a callback receiving the caller and returning a field name or typed column. Use `without_attribute()` to target the constraint's own name again.

`attribute_label()` also accepts a callback receiving the caller and an `&OperatorContext` for each applied rule. Use `without_attribute_label()` to restore the picker label in summaries.

<DynamicSetting language="rust" methods="label()" expressions="server" />

## Customizing the constraint icon

Use `icon()` to change the constraint's icon:

```rust
use filament::Heroicon;
use filament::query_builder::{Constraint, TextConstraint};

use crate::models::Project;

let name: Constraint = TextConstraint::new(Project::name)
    .icon(Heroicon::DocumentText);
```

Use `without_icon()` to remove the icon.

<DynamicSetting language="rust" methods="icon()" expressions="server" />

## Overriding the default operators

Use `operators()` to replace the available operators. Use `push_operators()` to append operators or `unshift_operators()` to put them first:

```rust
use filament::query_builder::{Constraint, EqualsOperator, OperatorContext, StartsWithOperator, TextConstraint};

use crate::models::{Project, User};

let status: Constraint<User> = TextConstraint::new(Project::status)
    .operators([
        EqualsOperator::new(),
        StartsWithOperator::new()
            .label(|_: &User, rule: &OperatorContext| {
                if rule.is_inverse { "Does not begin with" } else { "Begins with" }.to_owned()
            }),
    ]);
```

Use `hidden()` or `visible()` on an operator to control whether users can select it or submit it. Each accepts a boolean or a callback receiving the caller.

## Creating custom constraints and operators

Use `operators()` on a `Constraint` to define its operators. Use `form()` to collect settings with [filter fields](filters#using-a-custom-filter-form), `query()` to apply the rule and `summary()` to describe it in the indicator:

```rust
use filament::forms::TextInput;
use filament::query_builder::{Constraint, Operator, OperatorContext};

use crate::models::{Project, User};

fn status() -> Constraint<User> {
    Constraint::new(Project::status)
        .operators([
            Operator::new("matches")
                .label(|_: &User, rule: &OperatorContext| {
                    if rule.is_inverse { "Does not match" } else { "Matches" }.to_owned()
                })
                .form([
                    TextInput::new("value")
                        .required(true)
                        .trim(true),
                ])
                .query(|_, column, rule| {
                    let matches = column.eq(rule.settings["value"].as_str().unwrap());
                    if rule.is_inverse { !matches } else { matches }
                })
                .summary(|_: &User, rule: &OperatorContext| {
                    let comparison = if rule.is_inverse { "does not match" } else { "matches" };
                    format!("Status {comparison} {}", rule.settings["value"].as_str().unwrap())
                }),
        ])
}
```

Both directions use the same settings form. `column` is the qualified column expression and `rule.settings` contains the validated form values. `rule.constraint`, `rule.attribute` and `rule.operator` identify the constraint, resolved field and operator.

Use `without_form()` to remove the settings form and `without_summary()` to restore the operator's default summary.

<DynamicSetting language="rust" methods="form()" expressions="none" />

An operator's `base_query()` replaces its `query()` for that rule and returns a scoped model builder instead of a condition.

Use `without_query()` or `without_base_query()` to remove the respective callback.

When adding `IsFilledOperator` to a custom constraint on a numeric column, use `cast_to_string(true)` so zero counts as filled:

```rust
use filament::query_builder::{Constraint, IsFilledOperator};

use crate::models::Project;

let budget: Constraint = Constraint::new(Project::budget)
    .operators([
        IsFilledOperator::new()
            .cast_to_string(true),
    ]);
```

## Passing rules to the API

Declare the attributes and filter on the [resource list](../resources/overview#filtering-and-sorting-a-list) you expose through the [API](../resources/api):

```rust
use filament::resources::{Attribute, RecordList, Resource};
use filament::resources::filters::QueryBuilder;

use crate::models::{Project, User};

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query)
        .attributes([
            Attribute::new(Project::name),
            Attribute::new(Project::status),
        ])
        .list(RecordList::new()
            .filters([QueryBuilder::new()]))
        .api(true)
}
```

Send the following JSON as the URL-encoded value of `filter[queryBuilder]`. Each group needs a `boolean` of `and` or `or` and a non-empty `rules` array:

```json
{
    "boolean": "or",
    "rules": [
        { "constraint": "name", "operator": "contains", "settings": { "text": "migration" } },
        { "constraint": "status", "operator": "startsWith", "settings": { "text": "open" } }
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

Send a `date` as `YYYY-MM-DD`, or as `YYYY-MM-DDTHH:MM:SS` in the constraint's time zone when it uses `time(true)`. A `custom` preset also takes a `tense` of `past` or `future`, a `relative_value` and a `relative_unit` of `day`, `week`, `month`, `quarter` or `year`, or with `time(true)` also `second`, `minute` or `hour`. Rolling windows must stay between the years 1 and 9999.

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

The OpenAPI parameter's `x-constraints` lists the constraints and operator names available to the caller, without the `.inverse` suffix.

With `paginate()`, pass the group as a `serde_json::Value` to `.filter("queryBuilder", group)`. To change the filter name, use `QueryBuilder::named("search")` and send `filter[search]` instead.

## Filtering other data sources

For [your own records](overview#supplying-your-own-records), define constraints explicitly and apply `options.filters["queryBuilder"]` in `records()`. Filament passes the same groups with validated settings and adds the resolved `attribute` to each rule. It doesn't run the operators' database callbacks.

Boolean rules also receive the `value` to match: `true` for `isTrue` and `false` for `isTrue.inverse`. Neither matches `null`.

Number rules receive their validated numbers as decimal text, such as `"19.99"`, or as integers for [`integer(true)`](#allowing-only-integers) constraints. Related records and aggregates are only available on model tables.

Date rules also receive the dates to compare, already resolved from rolling windows and time zones. `isMonth` rules receive the `month` number. Other date rules receive a `range` with an inclusive `from` and an exclusive `until`, either of which may be `null`. Dates are `YYYY-MM-DD`, or ISO 8601 times in UTC with `time(true)`. An inverse rule matches values outside the range:

```json
{
    "constraint": "placed_at",
    "attribute": "placed_at",
    "operator": "isDate",
    "settings": { "date": "2026-03-01" },
    "range": { "from": "2026-02-28T22:00:00+00:00", "until": "2026-03-01T22:00:00+00:00" }
}
```
