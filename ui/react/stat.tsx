import { useMemo } from 'react'

import { semanticColors } from '../core/colors'
import type { StatProps } from '../core/contract'
import { ChartCanvas } from './chart'
import { useComponentColor } from './colors'
import { Icon } from './icon'
import { isSafeUrl } from './infolists/entry'
import { localizeNumber } from './infolists/text-entry'
import { withAttributes } from './input-attributes'
import { useInlineContent } from './rich-content'
import { textColors } from './text'
import { useLocalization } from './translations'

const sparkline = {
    events: [],
    layout: { padding: 0 },
    elements: { point: { radius: 0, hoverRadius: 0 } },
    plugins: { legend: { display: false }, tooltip: { enabled: false } },
    scales: { x: { display: false }, y: { display: false } },
}

function Trend({
    values,
    labels,
    color,
}: NonNullable<StatProps['chart']> & { color: string }) {
    const { t, lang } = useLocalization()
    const data = useMemo(
        () => ({
            labels: labels ?? values.map((_, index) => index),
            datasets: [{ data: values }],
        }),
        [values, labels],
    )
    const format = new Intl.NumberFormat(lang)
    const points = new Intl.ListFormat(lang, {
        type: 'unit',
        style: 'short',
    }).format(
        values.map((value, index) => {
            const text =
                value === null
                    ? t('filament-widgets::chart.no_value')
                    : format.format(value)
            return labels ? `${labels[index]}: ${text}` : text
        }),
    )

    return (
        <div className="fi-wi-stats-overview-stat-chart">
            <ChartCanvas
                chartType="line"
                color={color}
                data={data}
                options={sparkline}
                maxHeight={null}
            />
            <span className="fi-sr-only">
                {t('filament-widgets::stats-overview.stat.trend.values', {
                    values: points,
                })}
            </span>
        </div>
    )
}

export function Stat({
    label,
    value,
    numberLocale,
    currency,
    prefix,
    suffix,
    placeholder,
    icon,
    description,
    descriptionIcon,
    descriptionIconPosition,
    descriptionColor,
    chart,
    chartColor,
    url,
    openUrlInNewTab,
    extraAttributes,
}: StatProps) {
    const labelContent = useInlineContent(label, false)
    const valueContent = useInlineContent(
        typeof value === 'string' && numberLocale
            ? localizeNumber(value, numberLocale, currency)
            : value,
        false,
    )
    const placeholderContent = useInlineContent(placeholder, false)
    const descriptionContent = useInlineContent(description, false)
    descriptionColor ??= 'gray'
    const semanticDescriptionColor = semanticColors.includes(descriptionColor)
    const descriptionReference = useComponentColor(
        descriptionColor,
        textColors,
        { themeDefault: semanticDescriptionColor },
    )
    const descriptionIconNode = descriptionIcon && (
        <Icon name={descriptionIcon} size="sm" />
    )
    const link = isSafeUrl(url) ? url : null

    return (
        <div
            {...withAttributes(extraAttributes, {
                className: [
                    'fi-wi-stats-overview-stat',
                    chart && 'fi-wi-stats-overview-stat-has-chart',
                ]
                    .filter(Boolean)
                    .join(' '),
            })}
        >
            <div className="fi-wi-stats-overview-stat-content">
                <div className="fi-wi-stats-overview-stat-label-ctn">
                    {icon && <Icon name={icon} size="sm" />}
                    <span className="fi-wi-stats-overview-stat-label">
                        <bdi>{labelContent.label}</bdi>
                    </span>
                </div>
                {value === null ? (
                    <div className="fi-wi-stats-overview-stat-placeholder">
                        {placeholderContent.label}
                    </div>
                ) : (
                    <div className="fi-wi-stats-overview-stat-value">
                        <bdi>
                            {prefix}
                            {valueContent.label}
                            {suffix}
                        </bdi>
                    </div>
                )}
                {description !== null && (
                    <div
                        ref={descriptionReference}
                        className={`fi-wi-stats-overview-stat-description fi-color-${semanticDescriptionColor ? descriptionColor : 'gray'}`}
                    >
                        {descriptionIconPosition === 'before' &&
                            descriptionIconNode}
                        <bdi>{descriptionContent.label}</bdi>
                        {descriptionIconPosition !== 'before' &&
                            descriptionIconNode}
                    </div>
                )}
            </div>
            {chart && <Trend {...chart} color={chartColor ?? 'gray'} />}
            {link && (
                <a
                    className="fi-wi-stats-overview-stat-link"
                    href={link}
                    target={openUrlInNewTab ? '_blank' : undefined}
                    rel={openUrlInNewTab ? 'noopener noreferrer' : undefined}
                >
                    <span className="fi-sr-only">{labelContent.plain}</span>
                </a>
            )}
        </div>
    )
}
