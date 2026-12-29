---
title: Charts
---

## Introduction

Use `Chart` in a page or form schema to plot data with [Chart.js](https://www.chartjs.org/). Pass the chart type to `make()` and the labels and datasets to `data()`:

```php
use Filament\Schemas\Components\Chart;

Chart::make('line')
    ->heading('Orders')
    ->description('Monthly orders by sales channel')
    ->data([
        'labels' => ['Jan', 'Feb', 'Mar'],
        'datasets' => [
            ['label' => 'Online', 'data' => [16, 29, 23]],
            ['label' => 'In store', 'data' => [12, 14, 18], 'borderColor' => '#0d9488'],
        ],
    ]);
```

The heading and description accept plain text or [filtered HTML](primes#rendering-html).

<DynamicSetting language="php" methods="make() heading() description() data()" expressions="none" />

## Choosing a chart type

Use `line`, `bar`, `pie`, `doughnut`, `scatter`, `bubble`, `radar` or `polarArea`. Follow the [Chart.js data structures](https://www.chartjs.org/docs/latest/general/data-structures.html) for your chart type. For example, a bubble has an x coordinate, a y coordinate and a radius:

```php
use Filament\Schemas\Components\Chart;

Chart::make('bubble')
    ->heading('Products')
    ->data(['datasets' => [[
        'label' => 'Price and sales',
        'data' => [['x' => 12, 'y' => 40, 'r' => 8], ['x' => 25, 'y' => 18, 'r' => 5]],
    ]]]);
```

## Loading data from your application

Pass a callback to `data()` to read from your own models or services. Limit each read to records the current user may access, including on refresh.

This example counts projects by status for the signed-in owner. It requires an [authenticated panel](../panels/overview#protecting-a-panel):

```php
use App\Models\Project;
use App\Models\User;
use Filament\Context;
use Filament\Schemas\Components\Chart;
use Illuminate\Container\Attributes\CurrentUser;

Chart::make('bar')
    ->heading('Projects')
    ->data(static function (Context $context, #[CurrentUser] User $user): array {
        $totals = $context->newQuery(Project::class)
            ->where('owner_id', $user->getAuthIdentifier())
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return $totals->isEmpty() ? [] : [
            'labels' => $totals->keys()->all(),
            'datasets' => [['label' => 'Projects', 'data' => $totals->values()->all()]],
        ];
    });
```

## Describing values and trends

Filament lists each series and its values for screen readers. Use `chartAssistiveContent()` to replace the list with a meaningful summary, especially when the chart uses custom units or complex points:

```php
use Filament\Schemas\Components\Chart;

Chart::make('line')
    ->heading('Sales')
    ->data(['labels' => ['Jan', 'Feb'], 'datasets' => [['data' => [3, 9]]]])
    ->chartAssistiveContent(static function (array $data): string {
        [$january, $february] = $data['datasets'][0]['data'];

        return "Sales rose from {$january} in January to {$february} in February.";
    });
```

The callback receives the data already loaded for the plot. Return text, filtered HTML or a view. Pass `null` to restore the list.

<DynamicSetting language="php" methods="chartAssistiveContent()" expressions="none" />

## Changing the chart color

Use `color()` to change the primary color. Set `backgroundColor` and `borderColor` on individual datasets to override the chart color. For pie and doughnut charts, pass an array of colors to distinguish slices:

```php
use Filament\Color;
use Filament\Schemas\Components\Chart;

Chart::make('doughnut')
    ->heading('Orders')
    ->color(Color::Info)
    ->data([
        'labels' => ['Paid', 'Pending'],
        'datasets' => [['data' => [35, 11], 'backgroundColor' => ['#0d9488', '#6366f1']]],
    ]);
```

<DynamicSetting language="php" methods="color()" expressions="none" />

## Setting a maximum height and collapsing the chart

Use `maxHeight()` to limit the plot's height and `collapsible()` to let users hide it:

```php
use Filament\Schemas\Components\Chart;

Chart::make('line')
    ->heading('Orders')
    ->maxHeight('18rem')
    ->collapsible();
```

<DynamicSetting language="php" methods="maxHeight() collapsible()" expressions="none" />

## Setting chart options

Pass [Chart.js options](https://www.chartjs.org/docs/latest/configuration/) to `options()`. Use JSON values only. Register [plugins and JavaScript callbacks](../../../ui/docs/13-charts.md) in your frontend.

```php
use Filament\Schemas\Components\Chart;

Chart::make('bar')
    ->heading('Orders')
    ->options([
        'plugins' => ['legend' => ['display' => false]],
        'scales' => ['y' => ['min' => 0]],
    ]);
```

An `options()` callback may also request `array $data` to use the chart's loaded data. Pass `null` to restore the defaults.

<DynamicSetting language="php" methods="options()" expressions="none" />

## Customizing the empty state

Filament shows “No data to display” when `data()` returns an empty array. Use `empty()` to decide when the chart is empty and `emptyState()` to supply an [empty state](empty-states) with actions or another schema component:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Chart;
use Filament\Schemas\Components\EmptyState;

Chart::make('line')
    ->heading('Orders')
    ->empty(static fn (array $data): bool => empty($data['datasets'][0]['data']))
    ->emptyState(
        EmptyState::make('No orders yet')
            ->footer([
                Action::make('createOrder')
                    ->url('/admin/orders/create'),
            ]),
    );
```

An `emptyState()` callback may customize the default `EmptyState $emptyState`. Pass `null` to restore either default.

Authorize actions independently of whether the chart is empty. The empty state can't contain fields bound to the surrounding form.

<DynamicSetting language="php" methods="empty() emptyState()" expressions="none" />

## Lazy loading and refreshing the chart

By default, Filament reads the data when the page loads and doesn't poll. Use `lazyLoaded()` to wait until the plot is visible and `poll()` to refresh it at an interval:

```php
use Filament\Schemas\Components\Chart;
use Illuminate\Support\HtmlString;

Chart::make('line')
    ->heading('Orders')
    ->lazyLoaded()
    ->lazyLoadingPlaceholder(new HtmlString('<span>Loading orders…</span>'))
    ->poll('10s');
```

For a custom empty state, lazy loading or polling, Filament infers a [key](overview#setting-component-keys) from the fixed plain-text heading and state path, such as `orders::chart`. Use `key()` if the heading is dynamic, HTML, missing or repeated.

Only the plot and its accessible alternative refresh. Use [lazyLoaded(false)](overview#lazy-loading-a-read-only-component) and [poll(null)](polling) to turn these settings off.

If a lazy load or refresh fails temporarily, users can retry with the current form values. Let errors propagate instead of returning an empty array.

<DynamicSetting language="php" methods="lazyLoaded() lazyLoadingPlaceholder() poll()" expressions="none" />
