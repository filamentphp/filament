---
title: Stats
---

## Introduction

Use `Stat` in a page or form schema to show a labelled value, such as total revenue. Pass the label and the value to `new()`:

```rust
use filament::schemas::Stat;

Stat::new("Unique views", "192.1k")
```

The label, value, description and placeholder accept plain text or [filtered HTML](primes#rendering-html).

<DynamicSetting language="rust" methods="new() label() value()" expressions="none" />

## Grouping stats

Put stats in a [section](sections) to give them a heading and description, and use `columns()` to arrange them responsively:

```rust
use filament::schemas::{Breakpoint, Section, Stat};

Section::new("Analytics")
    .description("An overview of this month.")
    .contained(false)
    .columns([(Breakpoint::Md, 3)])
    .schema([
        Stat::new("Unique views", "192.1k"),
        Stat::new("Bounce rate", "21%"),
        Stat::new("Average time on page", "3:12"),
    ])
```

Use a [grid](layouts) instead when the group needs no heading.

## Loading the value from your application

Pass a callback to `new()` or `value()` to read from your own models or services. Limit each read to records the current user may access, including on refresh. Showing a stat doesn't authorize reading its data.

To count projects for the user's organization in this example, enable Filament's `database` feature and a Laravel database driver such as `database-sqlite`:

```rust
use filament::Context;
use filament::schemas::Stat;
use laravel::OrAbort;

use crate::models::{Project, User};

Stat::new("Open projects", |context: Context| async move {
    let user = context.request().user::<User>().await?.or_abort(401)?;

    let open = context.new_query::<Project>()?
        .filter(Project::organization_id.eq(user.organization_id))
        .filter(Project::status.eq("open"))
        .count()
        .await?;

    Ok(open)
})
```

### Filtering stats with the page's filters

To filter several stats by the same values, such as a date range on a dashboard, add [filters to the page](../panels/pages#filtering-the-pages-data) and read them with `context.page_filters()`. Each stat that reads them refreshes when they change.

### Filtering stats with the page's table

To show figures for the records a table on the page lists, such as above a resource's list, read [the page table's query](../resources/listing-records#showing-stats-for-the-listed-records).

## Formatting the value

Use `numeric()` and `money()` to format a number in English, as on a [text entry](../infolists/text-entry#number-formatting). Add a unit with `prefix()` or `suffix()`. Zero is a value, so it keeps its format and unit:

```rust
use filament::schemas::Stat;

Stat::new("Revenue", 0)
    .money("EUR");

Stat::new("Response time", 0)
    .numeric()
    .suffix(" ms");
```

`numeric()`, `money()` and `format_state_using()` replace each other. A `format_state_using()` callback receives the value after the `Context`, and a blank result shows the [placeholder](#setting-a-placeholder). HTML values aren't formatted. Use `without_format_state_using()` to show the value unformatted.

Use `numeric_locale()` or `money_locale()` to display the number in another locale, such as the app's current locale. Use `without_numeric_locale()` or `without_money_locale()` to restore English:

```rust
use filament::Context;
use filament::schemas::Stat;

Stat::new("Revenue", 123_450)
    .money("EUR")
    .money_divide_by(100)
    .money_locale(|_: Context| async { Ok(laravel::lang::locale()) })
```

<DynamicSetting language="rust" methods="numeric_decimal_places() numeric_max_decimal_places() numeric_locale() numeric_decimal_separator() numeric_thousands_separator() money() money_divide_by() money_locale() money_decimal_places() prefix() suffix()" expressions="none" />

## Setting a placeholder

Filament shows “No data” when the value is `()`, `None`, empty text or only whitespace. Use `placeholder()` to show other text:

```rust
use filament::schemas::Stat;

Stat::new("Unique views", ())
    .placeholder("Not tracked yet")
```

`0`, `"0"` and `false` are values, so they never show the placeholder. Use `without_placeholder()` to restore “No data”.

## Adding a description and icon

Use `description()` to add text below the value and `description_icon()` to add an icon after it. Use `description_icon_position(IconPosition::Before)` to put the icon first. `icon()` adds an icon beside the label:

```rust
use filament::schemas::Stat;
use filament::{Heroicon, IconPosition};

Stat::new("Unique views", "192.1k")
    .icon(Heroicon::OutlinedEye)
    .description("32k increase")
    .description_icon(Heroicon::ArrowTrendingUp)
    .description_icon_position(IconPosition::Before)
```

Use `without_icon()`, `without_description()` or `without_description_icon()` to remove them.

<DynamicSetting language="rust" methods="description() description_icon() description_icon_position() icon()" expressions="none" />

## Changing the color

Use `color()` to color the description and the [trend chart](#adding-a-trend-chart). Use `description_color()` or `chart_color()` to color only one of them. You may use a semantic color like `Color::Success`, a palette like `Color::Indigo` or a [custom color](primes#using-custom-colors):

```rust
use filament::Color;
use filament::schemas::Stat;

Stat::new("Bounce rate", "21%")
    .description("7% increase")
    .color(Color::Danger)
```

Don't rely on color alone to show whether a change is good or bad. Say so in the description.

<DynamicSetting language="rust" methods="color() description_color() chart_color()" expressions="none" />

## Adding a trend chart

Use `chart()` to draw the stat's recent values as a small line chart. Pass the values in order, or as pairs of labels and values:

```rust
use filament::Color;
use filament::schemas::Stat;

Stat::new("Unique views", "192.1k")
    .chart([("Mon", 7), ("Tue", 2), ("Wed", 10), ("Thu", 3), ("Fri", 15)])
    .color(Color::Success)
```

Screen readers announce the values. Without a `description()`, Filament describes the trend in words, such as “Up overall”, by comparing the first and last values. `None` marks a missing value, such as in `[Some(3), None, Some(5)]`. Use `without_chart()` to remove the chart.

A `chart()` callback runs on each read, like a `value()` callback.

<DynamicSetting language="rust" methods="chart()" expressions="none" />

## Linking to a page

Use `url()` to make the whole stat a link, labelled by the stat's label. Use `open_url_in_new_tab(true)` to open it in a new tab:

```rust
use filament::schemas::Stat;

Stat::new("Open orders", 12)
    .url("/admin/orders")
    .open_url_in_new_tab(true)
```

The browser allows only relative and HTTP(S) URLs. Use `without_url()` to remove the link. For other interactions, put an [action](../actions/overview) beside the stat.

<DynamicSetting language="rust" methods="url() open_url_in_new_tab()" expressions="none" />

## Lazy loading and refreshing a stat

By default, Filament reads the value when the page loads and doesn't poll. Use [`lazy_loaded(true)`](overview#lazy-loading-a-read-only-component) to wait until the stat is visible, [`poll()`](polling) to refresh it at an interval and [`realtime(true)`](realtime) to refresh it when its data changes:

```rust
use std::time::Duration;

use filament::Context;
use filament::schemas::Stat;

use crate::models::Project;

Stat::new("Open projects", |context: Context| async move {
    let open = context.new_query::<Project>()?
        .filter(Project::status.eq("open"))
        .count()
        .await?;

    Ok(open)
})
.lazy_loaded(true)
.poll(Duration::from_secs(10))
```

The whole stat refreshes, including its chart. To refresh a stat about one record when its changes are committed, follow [Refreshing a read-only component](realtime#refreshing-a-read-only-component). To refresh a count of a resource's records, use [`realtime_list()`](realtime#refreshing-when-a-resources-records-change). For these settings, Filament infers a [key](overview#setting-component-keys) from the fixed plain-text label and state path, such as `open-projects::stat`. Use `key()` if the label is dynamic, HTML or repeated. Use `lazy_loaded(false)`, `without_polling()` and `without_realtime_list()` to turn these settings off.

If a load or refresh fails, users can retry with the current form values. Let errors propagate instead of returning `()`, which shows the placeholder.

<DynamicSetting language="rust" methods="lazy_loaded() poll() realtime()" expressions="none" />

## Styling stats

Stats use the `.fi-wi-stats-overview-stat` class. Its parts use `-label`, `-value`, `-placeholder`, `-description` and `-chart` suffixes. To change how the trend chart draws in your theme, set these properties as unitless numbers or keywords:

```css
.fi-wi-stats-overview-stat {
    --stat-chart-border-width: 1;
    --stat-chart-line-tension: 0;
    --stat-chart-fill: none;
}
```

`--stat-chart-fill` accepts `start`, `end`, `origin`, `stack` or `none`. The chart takes its color from [`color()`](#changing-the-color). To change it in your theme, style `.fi-wi-chart-border-color` and `.fi-wi-chart-bg-color` inside `.fi-wi-stats-overview-stat-chart`.

Use `extra_attributes()` to style one stat, for example with a class:

```rust
use filament::schemas::Stat;

Stat::new("Revenue", 0)
    .extra_attributes([("class", "revenue-stat")])
```

## Sharing settings between stats

To give several stats the same settings, such as a placeholder, return a new stat from a function in your application:

```rust
use filament::Color;
use filament::schemas::Stat;

fn money_stat(label: &str, cents: i64) -> Stat {
    Stat::new(label, cents)
        .money("EUR")
        .money_divide_by(100)
        .placeholder("Not available")
}

money_stat("Revenue", 125_000)
    .color(Color::Success)
```
