import type { Chart as ChartInstance, Plugin } from 'chart.js'
import {
    createContext,
    type ReactNode,
    useContext,
    useEffect,
    useRef,
    useState,
} from 'react'

import { observeColor } from '../core/color-resolver'
import type { ColorMap } from '../core/colors'
import type {
    ChartDataProps,
    ChartPlotProps,
    ChartProps,
    FormValue,
    TextContent,
} from '../core/contract'
import { Button } from './button'
import { EmptyState } from './empty-state'
import { withAttributes } from './input-attributes'
import { useLoadingPlaceholder } from './lazy-content'
import { sanitizeRichContent, useHydratedHtml } from './rich-content'
import { Section } from './section'
import { useLocalization, useTranslations } from './translations'

const plugins = new Map<string, Plugin>()

export function registerChartPlugin(plugin: Plugin) {
    plugins.set(plugin.id, plugin)
}

const ChartContext = createContext<{ label: string; emptyState?: ReactNode }>({
    label: '',
})

function plain(content: TextContent | null) {
    return typeof content === 'string' ? content : content?.plain
}

export function Chart({
    children,
    emptyState,
    extraAttributes,
    ...props
}: ChartProps & { children: ReactNode; emptyState?: ReactNode }) {
    const label = [plain(props.heading), plain(props.description)]
        .filter((part) => part?.trim())
        .join('. ')
    return (
        <div {...withAttributes(extraAttributes, { className: 'fi-wi-chart' })}>
            <Section {...props}>
                <ChartContext.Provider value={{ label, emptyState }}>
                    {children}
                </ChartContext.Provider>
            </Section>
        </div>
    )
}

function Alternative({ chartAssistiveContent, data }: ChartDataProps) {
    const t = useTranslations()
    const html = useHydratedHtml(
        typeof chartAssistiveContent === 'string'
            ? null
            : chartAssistiveContent?.html,
    )
    if (html) {
        const content = sanitizeRichContent(html, {
            links: false,
            applicationHtml: true,
        })
        if (content.plain)
            return <div dangerouslySetInnerHTML={{ __html: content.html }} />
    }
    const summary = plain(chartAssistiveContent)
    if (summary?.trim()) return summary
    function valueText(value: FormValue): string {
        if (value === null) return t('filament-widgets::chart.no_value')
        if (Array.isArray(value)) return value.map(valueText).join(', ')
        if (typeof value === 'object')
            return Object.entries(value)
                .map(([name, item]) => `${name}: ${valueText(item)}`)
                .join(', ')
        return String(value)
    }
    const labels = Array.isArray(data.labels) ? data.labels : []
    return (
        Array.isArray(data.datasets) &&
        data.datasets.map((dataset, index) => {
            if (
                !dataset ||
                typeof dataset !== 'object' ||
                Array.isArray(dataset) ||
                !dataset.data
            )
                return null
            const values = Array.isArray(dataset.data)
                ? dataset.data
                      .map((value, position) =>
                          labels[position] == null
                              ? valueText(value)
                              : `${valueText(labels[position])}: ${valueText(value)}`,
                      )
                      .join('; ')
                : valueText(dataset.data)
            return (
                <p key={index}>
                    {valueText(
                        dataset.label ??
                            t('filament-widgets::chart.series', {
                                number: index + 1,
                            }),
                    )}
                    : {values}
                </p>
            )
        })
    )
}

export function ChartPlot(props: ChartPlotProps) {
    const { label, emptyState } = useContext(ChartContext)
    if ('emptyStateHeading' in props) {
        return (
            emptyState ?? (
                <EmptyState
                    heading={props.emptyStateHeading}
                    description={null}
                    icon="schemas::chart.empty-state"
                    iconColor="gray"
                    contained={false}
                />
            )
        )
    }
    return (
        <div className="fi-wi-chart-image">
            <ChartCanvas {...props} label={label || undefined} />
            <div className="fi-wi-chart-assistive-content fi-sr-only">
                <Alternative {...props} />
            </div>
        </div>
    )
}

const chartColors: ColorMap = {
    authored: '--fi-chart-color',
    light: [
        {
            '--fi-chart-color': {
                shades: 'ascending',
                against: 'surface',
                minContrast: 3,
            },
        },
    ],
    dark: [
        {
            '--fi-chart-color': {
                shades: 'descending',
                against: 'surface',
                minContrast: 3,
            },
        },
    ],
}

const parts = [
    'bg',
    'border',
    'grid',
    'text',
    'tooltip-bg',
    'tooltip-text',
    'tooltip-border',
]

export function ChartCanvas({
    label,
    ...props
}: Omit<ChartDataProps, 'chartAssistiveContent'> & { label?: string }) {
    const { t, lang } = useLocalization()
    const canvas = useRef<HTMLCanvasElement>(null)
    const chart = useRef<ChartInstance | null>(null)
    const [status, setStatus] = useState<'loading' | 'ready' | 'failed'>(
        'loading',
    )
    const [attempt, setAttempt] = useState(0)
    const { chartType, color, data, options, maxHeight, placeholder } = props
    const loadingPlaceholder = useLoadingPlaceholder(
        status === 'loading' ? placeholder : undefined,
    )
    useEffect(
        () => () => {
            chart.current?.destroy()
            chart.current = null
        },
        [],
    )
    useEffect(() => {
        const target = canvas.current!
        const element = target.parentElement!
        let active = true
        let unsubscribe: (() => void) | undefined
        function fail(error: unknown) {
            if (!active) return
            console.error(error)
            chart.current?.destroy()
            chart.current = null
            setStatus('failed')
        }
        import('../core/chart')
            .then(({ drawChart }) => {
                if (!active) return
                unsubscribe = observeColor({
                    element,
                    name: color,
                    themeDefault: false,
                    map: chartColors,
                    prepare() {
                        element.style.removeProperty('--fi-chart-color')
                    },
                    apply({ styles }) {
                        if (!active) return
                        element.style.setProperty(
                            '--fi-chart-color',
                            styles['--fi-chart-color'],
                        )
                        try {
                            chart.current = drawChart(
                                target,
                                { chartType, data, options },
                                [...plugins.values()],
                                { t, lang },
                            )
                            setStatus('ready')
                        } catch (error) {
                            fail(error)
                        }
                    },
                })
            })
            .catch(fail)
        return () => {
            active = false
            unsubscribe?.()
        }
    }, [chartType, color, data, options, maxHeight, attempt, t, lang])

    return (
        <>
            {status === 'loading' && (
                <div className="fi-sc-loading-indicator" role="status">
                    <span className="fi-sr-only">
                        {t('filament-widgets::chart.loading')}
                    </span>
                    {loadingPlaceholder ?? (
                        <span aria-hidden="true">
                            {t('filament::loading.label')}
                        </span>
                    )}
                </div>
            )}
            {status === 'failed' && (
                <div className="fi-sc-loading-error">
                    <span role="alert">
                        {t('filament-widgets::chart.error')}
                    </span>
                    <Button
                        type="button"
                        size="sm"
                        color="gray"
                        onClick={() => {
                            setStatus('loading')
                            setAttempt((value) => value + 1)
                        }}
                    >
                        {t('filament::loading.retry')}
                    </Button>
                </div>
            )}
            <div
                role={label ? 'img' : undefined}
                aria-label={label}
                aria-hidden={!label || status !== 'ready'}
                className="fi-wi-chart-frame fi-wi-chart-canvas-ctn"
                data-chart-type={chartType}
                style={{ maxHeight: maxHeight ?? undefined }}
            >
                <canvas ref={canvas} aria-hidden="true" />
                {parts.map((part) => (
                    <span
                        key={part}
                        aria-hidden="true"
                        className={`fi-wi-chart-${part}-color`}
                    />
                ))}
            </div>
        </>
    )
}
