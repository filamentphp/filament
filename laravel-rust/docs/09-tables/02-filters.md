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

To match an attribute exactly, use [a `TextFilter`](../resources/overview#filtering-and-sorting-a-list) or a [`SelectFilter`](select-filters) instead. To choose between true, false and all records, use a [ternary filter](ternary-filters). A named condition doesn't depend on a readable attribute, so only register it for callers who may filter by it.

Use the [query builder](query-builder) to let users combine rules with AND and OR.

## Applying a filter by default

Use `default()` on a `SelectFilter` or `TextFilter` to filter the table when it first loads. Users can remove the filter and choose **Reset** to restore the default:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

Table::new()
    .filters([SelectFilter::new("status")
        .options([("open", "Open"), ("closed", "Closed")])
        .default("open")])
```

Filament ignores a default that isn't in the select's options. Use `without_default()` to remove an earlier default.

You may also pass a closure to `default()`. It receives the caller by reference and can return `None` for no default.

## Applying filters as users edit

By default, changes take effect when users choose **Apply filters**. Use `defer_filters(false)` to apply changes as users edit, after a short pause for text input:

```rust
use filament::tables::Table;

Table::new()
    .defer_filters(false)
```

<DynamicSetting language="rust" methods="defer_filters()" expressions="none" />

## Positioning filters

By default, filters open in a dropdown. To display them above the table, pass `FiltersLayout::AboveContent` to `filters_layout()`:

```rust
use filament::resources::filters::TextFilter;
use filament::tables::{FiltersLayout, Table};

Table::new()
    .filters([
        TextFilter::new("customer"),
        TextFilter::new("reference"),
        TextFilter::new("country"),
    ])
    .filters_layout(FiltersLayout::AboveContent)
    .filters_form_columns(3)
```

Use `FiltersLayout::Modal` to open the filters in a modal, or `without_filters_layout()` to restore the dropdown.

<DynamicSetting language="rust" methods="filters_layout()" expressions="none" />

### Displaying filters above or below the table

Use `AboveContentCollapsible` for a panel above the table that starts collapsed, or `BelowContent` to display filters below pagination.

### Displaying filters beside the table

`BeforeContent` and `AfterContent` place filters beside the table. Use `BeforeContentCollapsible` or `AfterContentCollapsible` for a side panel that starts collapsed. When the table is narrow, the filters open in a dropdown instead.

### Hiding the filter controls

Use `Hidden` to hide the default controls. Filters you place in the header or footer stay visible. Users can still remove applied filters using their indicators.

### Arranging filters in columns

Above and below the table, filters use one column by default, two at `sm`, three at `lg`, four at `xl` and five at `2xl`. Other layouts use one column.

Pass an integer to `filters_form_columns()` to set the number of columns from the `lg` breakpoint up. To use different counts at different breakpoints, pass an array:

```rust
use filament::schemas::Breakpoint;
use filament::tables::Table;

Table::new()
    .filters_form_columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 3)])
```

Use `without_filters_form_columns()` to restore the layout's default column counts.

<DynamicSetting language="rust" methods="filters_form_columns()" expressions="none" />

## Customizing the filters trigger action

Use `filters_trigger_action()` to customize the button that opens the filters. You may also use the action's [modal](../actions/modals) to open the filters in a slide-over:

```rust
use filament::resources::filters::TextFilter;
use filament::schemas::Modal;
use filament::tables::Table;

Table::new()
    .filters([TextFilter::new("customer")])
    .filters_trigger_action(|action| {
        action
            .button()
            .label("Refine")
            .modal(
                Modal::new()
                    .slide_over(true),
            )
    })
```

The trigger action controls how the button and modal look. The table supplies the filter fields and footer actions, so you can't add custom modal content or extra footer actions here.

Use `without_filters_trigger_action()` to restore the default icon button.

## Displaying filters in multiple places

Define the filters once on the table. In the [header or footer](overview#replacing-the-header-and-footer), pass their names to `names()` to display just those filters. For example, display the [query builder](query-builder) inline, the status in a dropdown and the remaining filters in a modal:

```rust
use filament::tables::{FilterIndicators, Filters, Table, Toolbar};

Table::new()
    .filters_trigger_action(|action| action.button())
    .header((
        Filters::new()
            .names(["queryBuilder"])
            .columns(1),
        Toolbar::new([
            Filters::new()
                .names(["status"])
                .dropdown()
                .trigger_action(|action| action.label("Status")),
            Filters::new()
                .modal()
                .columns(2)
                .trigger_action(|action| action.label("More filters")),
        ]),
        FilterIndicators::new(),
    ))
```

Filters display inline unless you call `dropdown()` or `modal()`. Each filter appears in the first visible panel that names it. The first visible panel without names shows the rest.

**Apply filters**, **Reset** and the trigger's badge apply only to that panel. Unsaved edits in other panels stay in place. `defer_filters()` and `FilterIndicators` apply to the whole table.

### Overriding the table's settings

Each panel uses its own `columns()`, then the table's `filters_form_columns()`, then the default for that panel's layout. `trigger_action()` customizes the action after the table's `filters_trigger_action()` runs.

Use `without_columns()` or `without_trigger_action()` to inherit the table's settings again. Use `without_layout()` to restore inline controls.

Replacing the header removes its default controls. Replacing the footer removes the `BelowContent` panel. Side panels keep any filters you haven't placed elsewhere.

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

Set `default()` on individual fields to fill them when the table first loads and when users choose **Reset**. If the defaults don't pass validation, Filament shows them in the form without applying the condition. A form whose fields are all blank or unchecked doesn't apply the condition.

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

### Hiding the filter indicators

Use `hidden_filter_indicators(true)` to hide the filter and search indicators above the table. The conditions still apply:

```rust
use filament::tables::Table;

Table::new()
    .hidden_filter_indicators(true)
```

<DynamicSetting language="rust" methods="hidden_filter_indicators()" expressions="none" />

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
