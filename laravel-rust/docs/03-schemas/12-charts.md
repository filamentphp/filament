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
