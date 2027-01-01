---
title: Stats
---

## Introduction

Use `Stat` in a page or form schema to show a labelled value, such as total revenue. Pass the label and the value to `make()`:

```php
use Filament\Schemas\Components\Stat;

Stat::make('Unique views', '192.1k');
```

The label, value, description and placeholder accept plain text or [filtered HTML](primes#rendering-html).

<DynamicSetting language="php" methods="make() label() value()" expressions="none" />

## Grouping stats

Put stats in a [section](sections) to give them a heading and description, and use `columns()` to arrange them responsively:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Stat;

Section::make('Analytics')
    ->description('An overview of this month.')
    ->contained(false)
    ->columns(['md' => 3])
    ->schema([
        Stat::make('Unique views', '192.1k'),
        Stat::make('Bounce rate', '21%'),
        Stat::make('Average time on page', '3:12'),
    ]);
```

Use a [grid](layouts) instead when the group needs no heading.

## Loading the value from your application

Pass a callback to `make()` or `value()` to read from your own models or services. Limit each read to records the current user may access, including on refresh. Showing a stat doesn't authorize reading its data.

This example counts the signed-in owner's open projects. It requires an [authenticated panel](../panels/overview#protecting-a-panel):

```php
use App\Models\Project;
use App\Models\User;
use Filament\Context;
use Filament\Schemas\Components\Stat;
use Illuminate\Container\Attributes\CurrentUser;

Stat::make('Open projects', static function (Context $context, #[CurrentUser] User $user): int {
    return $context->newQuery(Project::class)
        ->where('owner_id', $user->getAuthIdentifier())
        ->where('status', 'open')
        ->count();
});
```

### Filtering stats with the page's filters

To filter several stats by the same values, such as a date range on a dashboard, add [filters to the page](../panels/pages#filtering-the-pages-data) and read them with `$context->getPageFilters()`. Each stat that reads them refreshes when they change.

To show figures for the records a table on the page lists, such as above a resource's list, read [the page table's query](../resources/listing-records#showing-stats-for-the-listed-records).

## Formatting the value

Use `numeric()` and `money()` to format a number in the app's locale, as on a [text entry](../infolists/text-entry#number-formatting). Add a unit with `prefix()` or `suffix()`. Zero is a value, so it keeps its format and unit:

```php
use Filament\Schemas\Components\Stat;

Stat::make('Revenue', 0)
    ->money('EUR');

Stat::make('Response time', 0)
    ->numeric()
    ->suffix(' ms');
```

`numeric()`, `money()` and `formatStateUsing()` replace each other. A `formatStateUsing()` callback receives the value as `$state`, and a blank result shows the [placeholder](#setting-a-placeholder). HTML values aren't formatted.

<DynamicSetting language="php" methods="numeric() money() prefix() suffix()" expressions="none" />

## Setting a placeholder

Filament shows “No data” when the value is `null`, an empty string or only whitespace. Use `placeholder()` to show other text:

```php
use Filament\Schemas\Components\Stat;

Stat::make('Unique views', null)
    ->placeholder('Not tracked yet');
```

`0`, `'0'` and `false` are values, so they never show the placeholder. Pass `null` or an empty string to restore “No data”.

## Adding a description and icon

Use `description()` to add text below the value and `descriptionIcon()` to add an icon after it. Pass `IconPosition::Before` as the second argument to put the icon first. `icon()` adds an icon beside the label:

```php
use Filament\Heroicon;
use Filament\IconPosition;
use Filament\Schemas\Components\Stat;

Stat::make('Unique views', '192.1k')
    ->icon(Heroicon::OutlinedEye)
    ->description('32k increase')
    ->descriptionIcon(Heroicon::ArrowTrendingUp, IconPosition::Before);
```

<DynamicSetting language="php" methods="description() descriptionIcon() icon()" expressions="none" />

## Changing the color

Use `color()` to color the description and the [trend chart](#adding-a-trend-chart). Use `descriptionColor()` or `chartColor()` to color only one of them. You may use a semantic color like `'success'`, a palette like `Color::Indigo` or a [custom color](primes#using-custom-colors):

```php
use Filament\Schemas\Components\Stat;

Stat::make('Bounce rate', '21%')
    ->description('7% increase')
    ->color('danger');
```

Don't rely on color alone to show whether a change is good or bad. Say so in the description.

<DynamicSetting language="php" methods="color() descriptionColor() chartColor()" expressions="none" />

## Adding a trend chart

Use `chart()` to draw the stat's recent values as a small line chart. Pass the values in order, or keyed by their labels:

```php
use Filament\Schemas\Components\Stat;

Stat::make('Unique views', '192.1k')
    ->chart(['Mon' => 7, 'Tue' => 2, 'Wed' => 10, 'Thu' => 3, 'Fri' => 15])
    ->color('success');
```

Screen readers announce the values. Without a `description()`, Filament describes the trend in words, such as “Up overall”, by comparing the first and last values. `null` marks a missing value. Pass `null` to `chart()` to remove the chart.

A `chart()` callback runs on each read, like a `value()` callback.

<DynamicSetting language="php" methods="chart()" expressions="none" />

## Linking to a page

Use `url()` to make the whole stat a link, labelled by the stat's label. Pass `true` as the second argument, or use `openUrlInNewTab()`, to open it in a new tab:

```php
use Filament\Schemas\Components\Stat;

Stat::make('Open orders', 12)
    ->url('/admin/orders', shouldOpenInNewTab: true);
```

The browser allows only relative and HTTP(S) URLs. For other interactions, put an [action](../actions/overview) beside the stat.

<DynamicSetting language="php" methods="url() openUrlInNewTab()" expressions="none" />

## Lazy loading and refreshing a stat

By default, Filament reads the value when the page loads and doesn't poll. Use [`lazyLoaded()`](overview#lazy-loading-a-read-only-component) to wait until the stat is visible, [`poll()`](polling) to refresh it at an interval and [`realtime()`](realtime) to refresh it when its data changes:

```php
use App\Models\Project;
use Filament\Context;
use Filament\Schemas\Components\Stat;

Stat::make('Open projects', static function (Context $context): int {
    return $context->newQuery(Project::class)
        ->where('status', 'open')
        ->count();
})
    ->lazyLoaded()
    ->poll('10s');
```

The whole stat refreshes, including its chart. To refresh a stat about one record when its changes are committed, follow [Refreshing a read-only component](realtime#refreshing-a-read-only-component). To refresh a count of a resource's records, use [`realtimeList()`](realtime#refreshing-when-a-resources-records-change). For these settings, Filament infers a [key](overview#setting-component-keys) from the fixed plain-text label and state path, such as `open-projects::stat`. Use `key()` if the label is dynamic, HTML or repeated. Use `lazyLoaded(false)`, `poll(null)` and `realtimeList(null)` to turn these settings off.

If a load or refresh fails, users can retry with the current form values. Let errors propagate instead of returning `null`, which shows the placeholder.

<DynamicSetting language="php" methods="lazyLoaded() poll() realtime()" expressions="none" />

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

Use `extraAttributes()` to style one stat, for example with a class:

```php
use Filament\Schemas\Components\Stat;

Stat::make('Revenue', 0)
    ->extraAttributes(['class' => 'revenue-stat']);
```

## Sharing settings between stats

To give several stats the same settings, such as a placeholder, return a new stat from a function in your application:

```php
use Filament\Schemas\Components\Stat;

function moneyStat(string $label, int $cents): Stat
{
    return Stat::make($label, $cents)
        ->money('EUR', divideBy: 100)
        ->placeholder('Not available');
}

moneyStat('Revenue', 125_000)
    ->color('success');
```
