---
title: Summaries
---

## Introduction

You may show summaries, such as sums, averages, counts and ranges, below a table's records. Define them on the resource's [list](../resources/overview#filtering-and-sorting-a-list), so the table, the [API](../resources/api#summarizing-records) and your own code read the same figures. Each summary appears under the column with the same name:

```rust
use crate::models::{Project, User};
use filament::resources::RecordList;
use filament::tables::summarizers::{Average, Sum};

RecordList::<User>::new()
    .summarize(Project::budget, (Sum::new(), Average::new()))
```

Filament calculates summaries in the database over the records the list matches, after tenancy, the list's query, filters and searches. A table only shows summaries of visible columns.

[Data sources](../resources/data-sources) don't support summaries, so declaring one on a data source's list, or on a resource or table that reads from a data source, is a configuration error.

By default, a table with numbered pagination shows a summary of the current page and of all matching records. When every record fits on one page, it shows one summary. Simple and cursor pagination only summarize the current page, unless you [summarize all records](#choosing-which-summaries-to-show).

## Available summarizers

Filament ships with four summarizers: [average](#average), [count](#count), [range](#range) and [sum](#sum). You may also [create your own](#custom-summaries).

`summarize()` accepts one summarizer, an array or `Vec` of the same kind, or a tuple of different kinds. Each summary has an ID, which defaults to the attribute and the summarizer's name, such as `budget_sum` or `budget_average`. Use `id()` to choose another one. A summary with the same ID replaces an earlier one:

```rust
use filament::tables::summarizers::Sum;
use filament::Context;

Sum::<Context>::new()
    .id("revenue")
```

IDs must start with a letter or number, may contain only letters, numbers, `_` and `-`, and can't be only digits.

## Average

`Average` calculates the average of the non-null values:

```rust
use crate::models::{Project, User};
use filament::resources::RecordList;
use filament::tables::summarizers::Average;

RecordList::<User>::new()
    .summarize(Project::spent, Average::new())
```

## Count

`Count` counts the records. To count only some of them, [scope the dataset](#scoping-the-dataset):

```rust
use crate::models::{Project, User};
use filament::resources::RecordList;
use filament::tables::summarizers::Count;
use laravel::db::Builder;

RecordList::<User>::new()
    .summarize(Project::active, Count::new()
        .label("Active")
        .query(|_, query: Builder<Project>| query.filter(Project::active.eq(true))))
```

## Range

`Range` finds the lowest and highest values:

```rust
use crate::models::{Project, User};
use filament::resources::RecordList;
use filament::tables::summarizers::Range;

RecordList::<User>::new()
    .summarize(Project::budget, Range::new())
```

A range over a single value shows it once.

### Date range

Use `minimal_date_time_difference()` to show dates when they fall on different days, and dates with times on the same day. Identical dates and times appear once:

```rust
use filament::tables::summarizers::Range;
use filament::Context;

Range::<Context>::new()
    .minimal_date_time_difference()
```

Timestamps appear in UTC, unless you pass a timezone to `minimal_date_time_difference_timezone()`. Date-only values never move to another day.

### Text range

Use `minimal_textual_difference()` to show only the beginning of each text, up to the first character that differs:

```rust
use filament::tables::summarizers::Range;
use filament::Context;

Range::<Context>::new()
    .minimal_textual_difference()
```

### Including null values in the range

A range leaves out `null` values by default. Use `exclude_null(false)` to treat `null` as the lowest value.

## Sum

`Sum` adds up the values:

```rust
use crate::models::{Project, User};
use filament::resources::RecordList;
use filament::tables::summarizers::Sum;

RecordList::<User>::new()
    .summarize(Project::budget, Sum::new())
```

The sum and average of no values are empty, while the count is zero. Use a [placeholder](#adding-a-placeholder) to show text instead.

## Setting a label

Use `label()` to replace the default label, or pass an empty string to remove it. `without_label()` restores the default:

```rust
use filament::tables::summarizers::Sum;
use filament::Context;

Sum::<Context>::new()
    .label("Revenue")
```

### Hiding a summary's label

Use `hidden_label(true)` to hide the label visually while keeping it for assistive technology.

## Scoping the dataset

Use `query()` to narrow the records a summary covers. The callback receives the caller and a query of the summarized records, named after the model's table:

```rust
use crate::models::Project;
use filament::tables::summarizers::Sum;
use filament::Context;
use laravel::db::Builder;

Sum::<Context>::new()
    .id("active_budget")
    .query(|_, query: Builder<Project>| query.filter(Project::active.eq(true)))
```

The callback may only add conditions to the query it receives. Filament rejects a callback that changes anything else, such as adding a join, grouping or limit, and always runs the query on the summarized records' connection.

## Formatting

Summaries have their own formatting, like [text entries](../infolists/text-entry). `Average`, `Count` and `Sum` format numbers by default, on the server and in the application's locale, while `TextEntry::numeric()` formats them in English unless you set a locale.

### Number formatting

Use `numeric()` with `numeric_decimal_places()`, `numeric_max_decimal_places()`, `numeric_decimal_separator()`, `numeric_thousands_separator()` or `numeric_locale()` to change how numbers appear:

```rust
use filament::tables::summarizers::Average;
use filament::Context;

Average::<Context>::new()
    .numeric_decimal_places(1)
```

### Currency formatting

Use `money()` to format the value as a currency. `money_divide_by()` divides it first, such as by `100` for cents, and `money_locale()` and `money_decimal_places()` change how it appears:

```rust
use filament::tables::summarizers::Sum;
use filament::Context;

Sum::<Context>::new()
    .money("EUR")
    .money_divide_by(100)
```

### Limiting text length

Use `limit()` to shorten long values, and `limit_end()` to replace the `...` after them.

### Adding a prefix or suffix

Use `prefix()` and `suffix()` to add text around the value. A range adds them to both ends.

### Adding a placeholder

Use `placeholder()` to show text when the summary is empty.

### Rendering HTML and Markdown

Use `html(true)` or `markdown(true)` to render the formatted value as HTML or Markdown, which the browser sanitizes. `format_state_using()` receives the caller and the raw value:

```rust
use filament::tables::summarizers::Sum;
use filament::Context;

Sum::<Context>::new()
    .format_state_using(|_, state| format!("<strong>{state}</strong>"))
    .html(true)
```

<DynamicSetting language="rust" methods="label() hidden_label() numeric_locale() numeric_decimal_places() numeric_max_decimal_places() numeric_decimal_separator() numeric_thousands_separator() money() money_locale() money_divide_by() money_decimal_places() limit() limit_end() prefix() suffix() placeholder() html() markdown()" expressions="none" />

## Summarizing related values

A table may summarize a related value it displays, such as `organization.marker`, through a readable to-one relationship.

On a many-to-many relationship table, [allow duplicate records](../resources/managing-relationships#allowing-duplicate-records) to include the related record's value once for each link. To summarize a column on the pivot table itself, base the list on a pivot model with its own key.

## Custom summaries

Use `using()` to calculate a summary yourself. The callback receives the caller, a query of the summarized records and the attribute's column, and returns any value that serializes to JSON:

```rust
use crate::models::Project;
use filament::tables::summarizers::Summarizer;
use filament::Context;
use laravel::db::Builder;

Summarizer::<Context>::new()
    .id("first_name")
    .label("First name")
    .using(|_, query: Builder<Project>, column| async move {
        query.min::<String>(column).await
    })
```

`using()` also replaces the calculation of a built-in summarizer.

## Conditionally hiding a summary

Use `hidden()` or `visible()` to hide a summary from the table, the API and your own code:

```rust
use crate::models::User;
use filament::tables::summarizers::Sum;

Sum::<User>::new()
    .hidden(|user: &User| !user.is_admin)
```

<DynamicSetting language="rust" methods="hidden() visible()" expressions="none" />

## Restricting summaries to readable attributes

A summary needs an attribute the caller may view without a specific record. Filament leaves out a summary whose attribute has a per-record view decision, because the decision can't apply to a total. For the same reason, a table grouped by such an attribute has no group summaries.

## Choosing which summaries to show

Use `summaries_page_condition()` and `summaries_all_table_condition()` to choose whether the table shows the current page and all matching records. Pass `summaries_all_table_condition(true)` to summarize all records with simple or cursor pagination:

```rust
use filament::resources::RecordList;
use filament::tables::PaginationMode;
use filament::Context;

RecordList::<Context>::new()
    .pagination_mode(PaginationMode::Simple)
    .summaries_all_table_condition(true)
```

A standalone table also has `summaries_page_condition()` and `summaries_all_table_condition()`. On a resource table, they apply when the list doesn't set them.

<DynamicSetting language="rust" methods="summaries_page_condition() summaries_all_table_condition()" expressions="none" />

## Summarizing groups of records

A [grouped](grouping) table also summarizes each group. A group's summary covers all its records and appears after its last one, so a group that continues on the next page shows its summary there. Cursor pagination doesn't summarize groups.

### Showing group summaries in the group heading

Use `summaries_in_header(true)` to show a group's summary in its heading instead. It stays visible on every page and when the group is collapsed:

```rust
use crate::models::{Project, User};
use filament::tables::Group;

Group::<User>::new(Project::status)
    .summaries_in_header(true)
```

### Showing only group summaries

Use `groups_only(true)` on the table to hide the records and show one row per group. Pagination then counts groups:

```rust
use filament::tables::Table;
use filament::Context;

Table::<Context>::new()
    .groups_only(true)
```

A groups-only table needs numbered or simple pagination and a query, since Filament summarizes its groups in the database. Using it with cursor pagination, [your own records](overview#supplying-your-own-records) or a [data source](../resources/data-sources) is a configuration error. It orders groups by their keys and ignores `order_query_using()`. When the current grouping can't be summarized, for example because the caller can't see any summarized column, the table shows its records instead.

### Summarizing groups with a custom key

When a group uses [`get_key_from_record_using()`](grouping#setting-a-group-key), use `group_query_using()` to group the summary query by an expression that gives the same key. Without it, the group has no summaries:

```rust
use crate::models::{Project, User};
use filament::tables::Group;
use laravel::db::{self, Expr};

Group::<User>::new(Project::status)
    .get_key_from_record_using(|_, record| {
        record.attributes.get("status").and_then(|value| value.as_str()).unwrap_or_default().to_ascii_lowercase()
    })
    .group_query_using(|_| Expr::from(db::raw!("lower(projects.status)")))
```

## Summarizing records in your own code

Use `summarize()` on a resource to read summaries of all matching records, for example in a widget. Use `list()`, `filter()`, `search()` and `column_search()` to match what the table would show:

```rust
use crate::models::{Project, User};
use filament::resources::Resource;

async fn open_budget(projects: &Resource<Project, User>, user: &User) -> laravel::Result<serde_json::Value> {
    projects.summarize(user, "budget_sum")
        .filter("status", "open")
        .await
}
```

Pass an array or `Vec` of IDs to receive their values keyed by ID. The values are raw, such as a number or `null`, or the lowest and highest values of a range. An ID the caller can't read returns an error.

## Summarizing a standalone table

Pass a list with summaries to `list()` on a standalone table:

```rust
use crate::models::Project;
use filament::resources::RecordList;
use filament::tables::summarizers::Sum;
use filament::tables::{Table, TextColumn};
use filament::Context;

Table::<Context>::new()
    .query(Project::query())
    .list(RecordList::new().summarize(Project::budget, Sum::new()))
    .columns([
        TextColumn::new(Project::name),
        TextColumn::new(Project::budget),
    ])
```

If you [supply your own records](overview#supplying-your-own-records), only summaries with `using_records()` apply. The callback receives the same context and options as your records callback, plus a `SummaryScope`, which is `All` or `Page` with the current page's records:

```rust
use filament::tables::summarizers::{Summarizer, SummaryScope};
use filament::Context;

Summarizer::<Context>::new()
    .id("total")
    .label("Total")
    .using_records(|_, _, scope| async move {
        Ok(match scope {
            SummaryScope::All => 999,
            SummaryScope::Page(records) => records.len() as i64,
        })
    })
```
