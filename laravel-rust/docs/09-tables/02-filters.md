---
title: Filters
---

## Introduction

Use `Filter` to apply a condition when a user checks a box. The `query()` callback receives the caller, the scoped builder and the validated filter data:

```rust
use filament::resources::filters::Filter;
use laravel::db::Builder;

use crate::models::{Project, User};

fn featured() -> Filter<User> {
    Filter::new("featured")
        .label("Featured only")
        .query(|_, query: Builder<Project>, _| query.filter(Project::budget.gt(85)))
}
```

Pass filters to a table's `filters()`, such as `table.filters([featured()])`. To mix filter types, pass a tuple, such as `table.filters((featured(), TextFilter::new(Project::status)))`.

To match an attribute exactly, use [a `TextFilter` or `SelectFilter`](../resources/overview#filtering-and-sorting-a-list) instead. A named condition doesn't depend on a readable attribute, so only register it for callers who may filter by it.

Use the [query builder](query-builder) to let users combine rules with AND and OR.

## Using a toggle instead of a checkbox

Use `toggle()` to display a switch. To enable the filter when the table first loads, use `default(true)`:

```rust
use filament::resources::filters::Filter;
use laravel::db::Builder;

use crate::models::{Project, User};

fn featured() -> Filter<User> {
    Filter::new("featured")
        .toggle()
        .default(true)
        .query(|_, query: Builder<Project>, _| query.filter(Project::budget.gt(85)))
}
```

Use `checkbox()` to restore the checkbox or `form_component()` to build a boolean field from its name and label. `toggle()` and `checkbox()` replace an earlier `form_component()`. `default()` also accepts a callback receiving the caller.

<DynamicSetting language="rust" methods="label()" expressions="server" />

## Using a custom filter form

Pass fields to `form()` to collect several values for one condition. Filament validates the fields on the server before passing them to `query()` as `data`:

```rust
use filament::forms::TextInput;
use filament::resources::filters::{Filter, Indicator};
use laravel::db::Builder;

use crate::models::{Project, User};

fn cost() -> Filter<User> {
    Filter::new("cost")
        .form([
            TextInput::new("from")
                .integer(),
            TextInput::new("until")
                .integer(),
        ])
        .query(|_, query: Builder<Project>, data| query
            .filter(data["from"].as_i64().map(|from| Project::budget.ge(from)))
            .filter(data["until"].as_i64().map(|until| Project::budget.le(until))))
        .indicate_using(|_, data| [
            data["from"].as_i64().map(|from| Indicator::new(format!("From {from}"))
                .remove_field("from")),
            data["until"].as_i64().map(|until| Indicator::new(format!("Until {until}"))
                .remove_field("until")),
        ].into_iter().flatten())
}
```

Use fields and layouts that support `submit_directly(true)`, without uploads, repeaters, polling or lazy loading. Give selects fixed options instead of searching on the server.

Set initial values with `default()` on the individual fields. If the defaults don't pass validation, Filament shows them in the form without applying the condition. A form whose fields are all blank or unchecked doesn't apply the condition.

<DynamicSetting language="rust" methods="form()" expressions="none" />

## Customizing the filter indicators

By default, an active filter displays its label above the table. Use `indicator()` to change it, or `indicate_using()` to return one indicator for each filled field as shown above. The callback may also return labels, such as `["Expensive"]`, and takes precedence over `indicator()`.

Use `remove_field("from")` to clear just that field when the user removes the indicator. Without a field name, removing the indicator clears the whole filter.

To hide the remove button, use `removable(false)`. Users can still edit or reset the filter:

```rust
use filament::Color;
use filament::resources::filters::Indicator;

Indicator::new("Featured only")
    .color(Color::Success)
    .removable(false)
```

<DynamicSetting language="rust" methods="label() color() removable() remove_field()" expressions="server" />

## Modifying the base query

Use `base_query()` to modify the builder before the active filters' `query()` callbacks run. For example, join the `tasks` table in `base_query()` and filter by `tasks.status` in `query()`:

```rust
use filament::resources::filters::Filter;
use laravel::db::{self, Builder};

use crate::models::{Project, User};

fn has_open_tasks() -> Filter<User> {
    Filter::new("hasOpenTasks")
        .base_query(|_, query: Builder<Project>, _| query.join(
            "tasks",
            db::col("tasks.project_id").eq(db::col("projects.id")),
        ))
        .query(|_, query: Builder<Project>, _| query.filter(db::col("tasks.status").eq("open")))
}
```

Add conditions to the builder that `query()` receives, so conditions from several filters on the joined table match the same joined row. Returning a new builder drops the join, and the other filters' conditions then match separately. Group alternatives with `|` inside a single `filter()` call.

The resource, list and tenant restrictions still apply. Never rely on an optional filter to restrict access to records.

## Filtering other data sources

When you [supply your own records](overview#supplying-your-own-records), apply the validated `options.filters` in `records()` yourself. For example, `{"featured": true, "cost": {"from": 0, "until": 60}}` enables the condition and sets both bounds.

Pass the same values to `paginate()` with `.filter("featured", true).filter("cost", serde_json::json!({"from": 0, "until": 60}))`. To expose these filters through the [resource API](../resources/api#filtering-records), register them on the list and use `?filter[featured]=true&filter[cost][from]=0&filter[cost][until]=60`. Table defaults don't apply to either interface.

For a multiple select, repeat the field name with `[]`, as in `?filter[matching][status][]=open&filter[matching][status][]=closed`.
