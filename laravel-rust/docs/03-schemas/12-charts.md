---
title: Charts
---

## Introduction

Use `Chart` in a page or form schema to plot data with [Chart.js](https://www.chartjs.org/). Pass the chart type to `new()` and the labels and datasets to `data()`:

```rust
use filament::schemas::Chart;
use serde_json::json;

Chart::new("line")
    .heading("Orders")
    .description("Monthly orders by sales channel")
    .data(json!({
        "labels": ["Jan", "Feb", "Mar"],
        "datasets": [
            {"label": "Online", "data": [16, 29, 23]},
            {"label": "In store", "data": [12, 14, 18], "borderColor": "#0d9488"}
        ]
    }))
```

The heading and description accept plain text or [filtered HTML](primes#rendering-html). Use `without_heading()` or `without_description()` to remove them.

<DynamicSetting language="rust" methods="new() heading() description() data()" expressions="none" />

## Choosing a chart type

Use `line`, `bar`, `pie`, `doughnut`, `scatter`, `bubble`, `radar` or `polarArea`. Follow the [Chart.js data structures](https://www.chartjs.org/docs/latest/general/data-structures.html) for your chart type. For example, a bubble has an x coordinate, a y coordinate and a radius:

```rust
use filament::schemas::Chart;
use serde_json::json;

Chart::new("bubble")
    .heading("Products")
    .data(json!({"datasets": [{
        "label": "Price and sales",
        "data": [{"x": 12, "y": 40, "r": 8}, {"x": 25, "y": 18, "r": 5}]
    }]}))
```

## Loading data from your application

Pass a callback to `data()` to read from your own models or services. Limit each read to records the current user may access, including on refresh.

To count projects for the user's organization in this example, enable Filament's `database` feature and a Laravel database driver such as `database-sqlite`:

```rust
use filament::Context;
use filament::schemas::Chart;
use laravel::OrAbort;
use serde_json::json;

use crate::models::{Project, User};

Chart::new("bar")
    .heading("Projects")
    .data(|context: Context| async move {
        let user = context.request().user::<User>().await?.or_abort(401)?;
        let projects = context.new_query::<Project>()?
            .filter(Project::organization_id.eq(user.organization_id));
        let open = projects.clone().filter(Project::status.eq("open")).count().await?;
        let closed = projects.filter(Project::status.eq("closed")).count().await?;

        if open == 0 && closed == 0 {
            return Ok(json!({}));
        }

        Ok(json!({
            "labels": ["Open", "Closed"],
            "datasets": [{"label": "Projects", "data": [open, closed]}]
        }))
    })
```

## Describing values and trends

Filament lists each series and its values for screen readers. Use `chart_assistive_content()` to replace the list with a meaningful summary, especially when the chart uses custom units or complex points:

```rust
use filament::Context;
use filament::schemas::Chart;
use serde_json::{Value, json};

Chart::new("line")
    .heading("Sales")
    .data(json!({"labels": ["Jan", "Feb"], "datasets": [{"data": [3, 9]}]}))
    .chart_assistive_content(|_: Context, data: Value| async move {
        let sales = &data["datasets"][0]["data"];

        Ok(format!("Sales rose from {} in January to {} in February.", sales[0], sales[1]))
    })
```

The callback receives the data already loaded for the plot. Return text or filtered HTML. Use `without_chart_assistive_content()` to restore the list.

<DynamicSetting language="rust" methods="chart_assistive_content()" expressions="none" />

## Changing the chart color

Use `color()` to change the primary color. Set `backgroundColor` and `borderColor` on individual datasets to override the chart color. For pie and doughnut charts, pass an array of colors to distinguish slices:

```rust
use filament::Color;
use filament::schemas::Chart;
use serde_json::json;

Chart::new("doughnut")
    .heading("Orders")
    .color(Color::Info)
    .data(json!({
        "labels": ["Paid", "Pending"],
        "datasets": [{"data": [35, 11], "backgroundColor": ["#0d9488", "#6366f1"]}]
    }))
```

<DynamicSetting language="rust" methods="color()" expressions="none" />

## Setting a maximum height and collapsing the chart

Use `max_height()` to limit the plot's height and `collapsible(true)` to let users hide it. Use `without_max_height()` to remove the limit:

```rust
use filament::schemas::Chart;

Chart::new("line")
    .heading("Orders")
    .max_height("18rem")
    .collapsible(true)
```

<DynamicSetting language="rust" methods="max_height() collapsible()" expressions="none" />

## Setting chart options

Pass [Chart.js options](https://www.chartjs.org/docs/latest/configuration/) to `options()`. Use JSON values only. Register [plugins and JavaScript callbacks](../../../ui/docs/13-charts.md) in your frontend.

```rust
use filament::schemas::Chart;
use serde_json::json;

Chart::new("bar")
    .heading("Orders")
    .options(json!({
        "plugins": {"legend": {"display": false}},
        "scales": {"y": {"min": 0}}
    }))
```

An `options()` callback can also take the chart's data as its second argument, like `chart_assistive_content()`. Use `without_options()` to restore the defaults.

<DynamicSetting language="rust" methods="options()" expressions="none" />

## Filtering chart data

### Choosing from a list of filters

Use `filters()` to let the user choose which data the chart displays, such as a time period, and `filter()` to set the default choice. Read the choice in `data()` using `context.chart_filter()`:

```rust
use filament::Context;
use filament::schemas::Chart;
use laravel::db::col;
use laravel::time::{ToSpan, today};
use serde_json::json;

use crate::models::Project;

Chart::new("line")
    .heading("Projects")
    .filters([
        ("week", "Last week"),
        ("month", "Last month"),
        ("year", "Last year"),
    ])
    .filter("week")
    .data(|context: Context| async move {
        let since = today().checked_sub(match context.chart_filter().as_deref() {
            Some("month") => 1.month(),
            Some("year") => 1.year(),
            _ => 1.week(),
        })?;
        let projects = context.new_query::<Project>()?
            .filter(col("created_at").date().ge(since))
            .count()
            .await?;

        Ok(json!({
            "labels": ["Projects"],
            "datasets": [{"label": "Projects", "data": [projects]}]
        }))
    })
```

Filament rejects any choice that isn't one of the filters, so `chart_filter()` always returns one of their values or `None`. Only the plot refreshes when the choice changes.

Use `without_filter()` to remove the default choice while keeping the options, or `without_filters()` to remove the choice list.

<DynamicSetting language="rust" methods="filters() filter()" expressions="none" />

### Adding custom filters

Use `filters_form()` to add fields that filter the chart. They open in a dropdown beside the heading. Read their validated values in `data()` using `context.chart_filters()`:

```rust
use filament::Context;
use filament::forms::DatePicker;
use filament::schemas::Chart;
use laravel::db::col;
use laravel::time::civil::Date;
use serde_json::{Value, json};

use crate::models::Project;

Chart::new("bar")
    .heading("Projects")
    .filters_form([
        DatePicker::new("startDate"),
        DatePicker::new("endDate"),
    ])
    .data(|context: Context| async move {
        let filters = context.chart_filters();
        let mut projects = context.new_query::<Project>()?;
        if let Some(date) = filters.get("startDate").and_then(Value::as_str) {
            projects = projects.filter(col("created_at").date().ge(date.parse::<Date>()?));
        }
        if let Some(date) = filters.get("endDate").and_then(Value::as_str) {
            projects = projects.filter(col("created_at").date().le(date.parse::<Date>()?));
        }

        Ok(json!({
            "labels": ["Projects"],
            "datasets": [{"label": "Projects", "data": [projects.count().await?]}]
        }))
    })
```

The chart applies each change as the user makes it. While a value is invalid, the field shows its error and the chart keeps the last valid filters. `options()`, `empty()` and `chart_assistive_content()` callbacks may also read `context.chart_filter()` and `context.chart_filters()`.

Filter fields don't support server searching or server callbacks that depend on draft field values. Browser expressions may depend on other filter fields.

Use `without_filters_form()` to remove a previously configured form.

To filter several charts and stats at once, add [filters to the page](../panels/pages#filtering-the-pages-data) instead.

<DynamicSetting language="rust" methods="filters_form()" expressions="none" />

#### Deferring filter updates

Use `defer_filters()` to apply the custom filters only when the user clicks **Apply**. **Reset** restores each field's default value:

```rust
use filament::forms::DatePicker;
use filament::schemas::Chart;

Chart::new("bar")
    .heading("Projects")
    .filters_form([
        DatePicker::new("startDate"),
    ])
    .defer_filters(true)
```

Closing the dropdown without applying discards the changes.

<DynamicSetting language="rust" methods="defer_filters()" expressions="none" />

#### Customizing the filters button

Use `filters_trigger_action()` to customize the button that opens the custom filters. It receives the default icon button. Use `without_filters_trigger_action()` to restore the default:

```rust
use filament::actions::Action;
use filament::forms::DatePicker;
use filament::schemas::Chart;

Chart::new("bar")
    .heading("Projects")
    .filters_form([
        DatePicker::new("startDate"),
    ])
    .filters_trigger_action(|action: Action| {
        action
            .button()
            .label("Date range")
    })
```

## Customizing the empty state

Filament shows “No data to display” when `data()` returns an empty object. Use `empty()` to decide when the chart is empty and `empty_state()` to supply an [empty state](empty-states) with actions or another schema component:

```rust
use filament::Context;
use filament::actions::Action;
use filament::schemas::{Chart, EmptyState};
use serde_json::Value;

Chart::new("line")
    .heading("Orders")
    .empty(|_: Context, data: Value| async move {
        Ok(data["datasets"][0]["data"].as_array().is_none_or(Vec::is_empty))
    })
    .empty_state(
        EmptyState::new("No orders yet")
            .footer([
                Action::new("createOrder")
                    .url("/admin/orders/create"),
            ]),
    )
```

An `empty_state()` callback may customize the default `EmptyState` passed after the `Context`. Use `without_empty_condition()` or `without_empty_state()` to restore either default.

Authorize actions independently of whether the chart is empty. The empty state can't contain fields bound to the surrounding form.

<DynamicSetting language="rust" methods="empty() empty_state()" expressions="none" />

## Lazy loading and refreshing the chart

By default, Filament reads the data when the page loads and doesn't poll. Use `lazy_loaded(true)` to wait until the plot is visible and `poll()` to refresh it at an interval:

```rust
use std::time::Duration;

use filament::HtmlString;
use filament::schemas::Chart;

Chart::new("line")
    .heading("Orders")
    .lazy_loaded(true)
    .lazy_loading_placeholder(HtmlString::new("<span>Loading orders…</span>"))
    .poll(Duration::from_secs(10))
```

For a custom empty state, lazy loading or polling, Filament infers a [key](overview#setting-component-keys) from the fixed plain-text heading and state path, such as `orders::chart`. Use `key()` if the heading is dynamic, HTML, missing or repeated.

Only the plot and its accessible alternative refresh. Use [lazy_loaded(false)](overview#lazy-loading-a-read-only-component) and [without_polling()](polling) to turn these settings off.

If a lazy load or refresh fails temporarily, users can retry with the current form values. Let errors propagate instead of returning an empty object.

<DynamicSetting language="rust" methods="lazy_loaded() lazy_loading_placeholder() poll()" expressions="none" />
