---
title: Charts
---

## Registering a Chart.js plugin

Filament loads Chart.js and its Luxon time adapter when a chart needs them. Call `registerChartPlugin()` in your application entry point before mounting the page. For example, this plugin formats y-axis ticks when a chart enables the `currency` option:

```ts
import { registerChartPlugin } from '@filament-hq/ui/react'

registerChartPlugin({
    id: 'currency',
    beforeUpdate(chart, _args, options) {
        const axis = chart.options.scales?.y
        if (!options.currency || !axis?.ticks) return

        const format = new Intl.NumberFormat('en', {
            style: 'currency',
            currency: options.currency,
        })
        axis.ticks.callback = (value) => format.format(Number(value))
    },
})
```

Pass the plugin's settings under its ID in the chart's `options`:

```json
{ "plugins": { "currency": { "currency": "EUR" } } }
```

The server sends JSON only. Keep callback functions in your frontend and never evaluate settings as code. To register a plugin for every Chart.js instance in the application, use [Chart.js global registration](https://www.chartjs.org/docs/latest/developers/plugins.html#global-plugins) instead.

## Styling charts

For continuous numeric lines, Filament shows the nearest point on hover. Set `pointRadius` to keep markers visible, or set `--chart-point-radius` in your theme. For a solid fill instead of a gradient, set `backgroundColor` on the filled dataset.

Set colors in your [theme](themes) using the plot's color classes. For example:

```css
.fi-wi-chart {
    --chart-line-tension: 0.3;
    --chart-point-radius: 3;
    --chart-legend-box-width: 14;
}

.fi-wi-chart-text-color {
    color: var(--fi-text-color);
}

.fi-wi-chart-tooltip-bg-color {
    color: var(--fi-surface-bg);
}
```

Use `.fi-wi-chart-bg-color`, `.fi-wi-chart-border-color` and `.fi-wi-chart-grid-color` for the fill, stroke and grid. `.fi-wi-chart-text-color` styles the legend and axes. Use `.fi-wi-chart-tooltip-text-color` and `.fi-wi-chart-tooltip-border-color` for the tooltip's text and outline.

You can also set `--chart-border-width`, `--chart-fill`, `--chart-point-style`, `--chart-bar-border-radius`, `--chart-legend-border-radius`, `--chart-tooltip-corner-radius` and `--chart-tooltip-border-width`. Use numbers without units for sizes. Explicit Chart.js options take precedence.

## Drawing a chart in a custom component

Use `Chart` for the collapsible frame and `ChartPlot` for the plot, loading indicator, empty state and accessible values. Pass your own empty display to `Chart` as `emptyState`:

```tsx
import { Chart, ChartPlot, type ChartPlotProps } from '@filament-hq/ui/react'

export function Sales({ plot }: { plot: ChartPlotProps }) {
    return (
        <Chart heading="Sales" description="Weekly totals" collapsible={true}>
            <ChartPlot {...plot} />
        </Chart>
    )
}
```

To draw a plot without a frame, use `ChartCanvas`. Give it a `label` and provide an equivalent summary beside it, or omit the label for a decorative plot that repeats nearby information.

## Showing a stat in a custom component

Use `Stat` to render a stat in your own component. Pass it the props your backend sends for a `stat` component:

```tsx
import { Stat, type StatProps } from '@filament-hq/ui/react'

export function Revenue({ stat }: { stat: StatProps }) {
    return <Stat {...stat} />
}
```

Set `--stat-chart-border-width`, `--stat-chart-line-tension` and `--stat-chart-fill` on `.fi-wi-stats-overview-stat` in your [theme](themes) to change how its trend draws.
