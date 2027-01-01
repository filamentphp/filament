import Chart from 'chart.js/auto'
import { color as parseColor, merge } from 'chart.js/helpers'
import type {
    ChartData,
    ChartOptions,
    Plugin,
    ScriptableContext,
} from 'chart.js'
import 'chartjs-adapter-luxon'

import type { ChartDataProps, FormValue } from './contract'
import type { Translate } from './translations'

function darken(value: string, amount: number): string
function darken(value: FormValue, amount: number): FormValue
function darken(value: FormValue, amount: number): FormValue {
    if (Array.isArray(value)) return value.map((item) => darken(item, amount))
    if (typeof value !== 'string') return value
    const parsed = parseColor(value)
    return parsed.valid ? (parsed.darken(amount).rgbString() ?? value) : value
}

// Chart.js tracks a series by object identity and a slice by index. Match each
// occurrence of a label so a reorder doesn't move a user's legend selection.
function legendSelections(
    labels: unknown[],
    hidden: (index: number) => boolean | null,
) {
    const selections = new Map<string, (boolean | null)[]>()
    labels.forEach((label, index) => {
        const key = JSON.stringify(label)
        const group = selections.get(key) ?? []
        group.push(hidden(index))
        selections.set(key, group)
    })
    return (label: unknown) => selections.get(JSON.stringify(label))?.shift()
}

export function drawChart(
    canvas: HTMLCanvasElement,
    {
        chartType,
        data,
        options,
    }: Pick<ChartDataProps, 'chartType' | 'data' | 'options'>,
    plugins: Plugin[],
    { t, lang }: { t: Translate; lang?: string },
) {
    const frame = canvas.parentElement!
    const style = getComputedStyle(frame)
    const color = (part: string) =>
        getComputedStyle(frame.querySelector(`.fi-wi-chart-${part}-color`)!)
            .color
    const setting = (name: string) =>
        style.getPropertyValue(`--chart-${name}`).trim()
    const number = (name: string, fallback: number) =>
        Number(setting(name) || fallback)
    const grid = color('grid')
    const text = options?.color ?? color('text')
    const surface = style.getPropertyValue('--fi-color-surface')
    const background = color('bg')
    const border = color('border')
    const tooltip = color('tooltip-text')
    const line = chartType === 'line'
    const radial = chartType === 'radar' || chartType === 'polarArea'
    const arcs =
        chartType === 'doughnut' ||
        chartType === 'pie' ||
        chartType === 'polarArea'

    const defaults = {
        animation: { duration: 0 },
        maintainAspectRatio: false,
        locale: lang,
        font: { family: style.fontFamily },
        color: text,
        backgroundColor: line
            ? ({ chart, type }: ScriptableContext<'line'>) => {
                  const area = chart.chartArea
                  if (!area || type !== 'dataset') return background
                  const fill = chart.ctx.createLinearGradient(
                      0,
                      area.top,
                      0,
                      area.bottom,
                  )
                  fill.addColorStop(0, background)
                  // Canvas interpolates toward black for a plain `transparent` stop.
                  fill.addColorStop(
                      1,
                      `color-mix(in srgb, ${background} 1%, transparent)`,
                  )
                  return fill
              }
            : background,
        borderColor: border,
        borderWidth: number('border-width', line ? 1.75 : 2),
        tension: number('line-tension', 0),
        ...(line && { interaction: { intersect: false } }),
        elements: {
            ...(line &&
                setting('fill') && {
                    line: {
                        fill:
                            setting('fill') === 'none'
                                ? false
                                : setting('fill'),
                    },
                }),
            point: {
                backgroundColor: options?.borderColor ?? border,
                pointStyle: setting('point-style') || 'circle',
                hitRadius: 4,
            },
        },
        ...(chartType === 'bar' && {
            borderRadius: number('bar-border-radius', 2),
        }),
        scales: radial
            ? {
                  r: {
                      grid: { color: grid },
                      angleLines: { color: grid },
                      ticks: {
                          backdropColor: surface,
                          color: text,
                          z: 1,
                      },
                      pointLabels: { color: text },
                  },
              }
            : arcs
              ? {}
              : {
                    x: {
                        border: { display: false },
                        grid: { display: false, color: grid },
                        ticks: { color: text },
                    },
                    y: {
                        border: { display: false },
                        grid: { color: grid },
                        ticks: {
                            color: text,
                            ...(line && { autoSkipPadding: 22 }),
                        },
                    },
                },
        plugins: {
            colors: { enabled: false },
            legend: {
                position: 'bottom',
                rtl: style.direction === 'rtl',
                labels: {
                    color: text,
                    boxWidth: number('legend-box-width', 12),
                    borderRadius: number('legend-border-radius', 2),
                },
            },
            tooltip: {
                rtl: style.direction === 'rtl',
                backgroundColor: color('tooltip-bg'),
                titleColor: tooltip,
                bodyColor: tooltip,
                footerColor: tooltip,
                borderColor: color('tooltip-border'),
                borderWidth: number('tooltip-border-width', 1),
                cornerRadius: number('tooltip-corner-radius', 6),
            },
        },
    }
    const config = merge<ChartOptions>({}, [defaults, options ?? {}])
    const lineOptions = config.datasets?.line
    // Custom scales and gap limits can split even numeric data into isolated points.
    let continuous =
        line &&
        Object.keys(config.scales ?? {}).every((axis) => {
            const type = config.scales?.[axis]?.type
            return !type || type === 'linear' || type === 'category'
        }) &&
        typeof (lineOptions?.spanGaps ?? options?.spanGaps) !== 'number' &&
        (lineOptions?.showLine ?? options?.showLine) !== false &&
        (lineOptions?.borderWidth ??
            config.elements?.line?.borderWidth ??
            config.borderWidth) !== 0

    // Chart.js mutates both objects. Never let a plugin change the page's props.
    const copy = structuredClone(data)
    if (Array.isArray(copy.datasets)) {
        for (const series of copy.datasets) {
            if (!series || typeof series !== 'object' || Array.isArray(series))
                continue
            const type = series.type ?? chartType
            continuous &&=
                type === 'line' &&
                typeof series.spanGaps !== 'number' &&
                series.showLine !== false &&
                series.borderWidth !== 0 &&
                Array.isArray(series.data) &&
                series.data.length > 1 &&
                series.data.every((value) => typeof value === 'number')
            if (type === 'bar' && series.backgroundColor != null) {
                series.borderColor ??= darken(series.backgroundColor, 0.2)
                series.hoverBorderColor ??= darken(series.backgroundColor, 0.3)
            }
            if (type === 'scatter' && series.backgroundColor != null)
                series.borderColor ??= series.backgroundColor
            if (
                (type === 'line' || type === 'scatter') &&
                series.borderColor != null
            )
                series.pointBackgroundColor ??= series.borderColor
        }
    }
    const next = copy as unknown as ChartData
    next.datasets ??= []
    if (config.elements?.point)
        config.elements.point.radius ??= number(
            'point-radius',
            continuous ? 0 : 2,
        )

    const labels = config.plugins?.legend && config.plugins.legend.labels
    if (labels) {
        labels.useBorderRadius ??= Boolean(labels.borderRadius)
        labels.generateLabels ??= (chart: Chart) => {
            const items = arcs
                ? Chart.overrides[
                      chartType
                  ].plugins.legend.labels.generateLabels(chart)
                : Chart.defaults.plugins.legend.labels.generateLabels(chart)
            for (const item of items) {
                // Only label the legend: selection follows the original dataset on refresh.
                if (item.datasetIndex != null)
                    item.text ??= t('filament-widgets::chart.series', {
                        number: item.datasetIndex + 1,
                    })
                if (arcs && typeof item.fillStyle === 'string')
                    item.strokeStyle = darken(item.fillStyle, 0.2)
            }
            return items
        }
    }

    const current = Chart.getChart(canvas)
    if (
        current &&
        'type' in current.config &&
        current.config.type === chartType
    ) {
        const series = legendSelections(
            current.data.datasets.map((dataset) => dataset.label),
            (index) => current.getDatasetMeta(index).hidden,
        )
        if (arcs) {
            const previous = current.data.labels ?? []
            const slices = legendSelections(
                previous,
                (index) => !current.getDataVisibility(index),
            )
            for (
                let index = 0;
                index < Math.max(previous.length, next.labels?.length ?? 0);
                index++
            ) {
                const hidden = slices(next.labels?.[index]) ?? false
                if (hidden === current.getDataVisibility(index))
                    current.toggleDataVisibility(index)
            }
        }

        // Fresh datasets let Chart.js apply new parsing options on the first update.
        current.data = next
        next.datasets.forEach((dataset, index) => {
            const hidden = series(dataset.label)
            if (hidden != null) current.setDatasetVisibility(index, !hidden)
        })
        current.options = config
        current.update('resize')
        return current
    }
    current?.destroy()
    if (!canvas.getContext('2d'))
        throw new Error('Chart canvas is unavailable.')
    try {
        return new Chart(canvas, {
            type: chartType,
            data: next,
            options: config,
            plugins,
        })
    } catch (error) {
        Chart.getChart(canvas)?.destroy()
        throw error
    }
}
