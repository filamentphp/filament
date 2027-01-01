import { useMemo } from 'react'

import type {
    TableProps,
    TableSummary,
    TableSummaryValue,
} from '../core/contract'
import { sanitizeRichContent } from './rich-content'
import { cellClassName } from './table-column-layout'
import { localizeNumber } from './text-values'

type Column = TableProps['columns'][number]

/** The visible columns a summary lines up with, and the empty cells around them. */
export interface SummaryLayout {
    columns: Column[]
    before: number
    after: number
}

export interface KeyedSummary {
    key: string
    summary: TableSummary
}

function localize(text: string, value: TableSummaryValue) {
    if (!value.numberLocale) return text

    return [
        value.prefix,
        localizeNumber(text, value.numberLocale, value.currency),
        value.suffix,
    ].join('')
}

function SummaryState({ value }: { value: TableSummaryValue }) {
    const { state, html, markdown } = value
    const displayed = useMemo(() => {
        if (state === null || state === undefined) return null
        if (typeof state !== 'string') return sanitizeRichContent(state.html)
        if (html || markdown) return sanitizeRichContent(state, { markdown })
        return { html: null, plain: localize(state, value) }
    }, [state, html, markdown, value])

    if (!displayed?.plain.trim()) return null

    return displayed.html !== null ? (
        <div
            className="fi-ta-text-summary-html"
            dangerouslySetInnerHTML={{ __html: displayed.html }}
        />
    ) : (
        <span>{displayed.plain}</span>
    )
}

function SummaryValue({ value }: { value: TableSummaryValue }) {
    const kind = value.range ? 'range' : 'text'
    const label = value.label && (
        <span
            className={[
                `fi-ta-${kind}-summary-label`,
                value.labelHidden && 'fi-sr-only',
            ]
                .filter(Boolean)
                .join(' ')}
        >
            {value.label}
        </span>
    )

    if (value.range) {
        const [from, to] = value.range

        return (
            <div className="fi-ta-range-summary">
                {label}
                {(from || to) && (
                    <span>
                        {from && <bdi>{localize(from, value)}</bdi>}
                        {from && to && ' - '}
                        {to && <bdi>{localize(to, value)}</bdi>}
                    </span>
                )}
            </div>
        )
    }

    return (
        <div className="fi-ta-text-summary">
            {label}
            <SummaryState value={value} />
        </div>
    )
}

function SummaryValues({ values }: { values: TableSummaryValue[] }) {
    return (
        <div className="fi-ta-summary-values">
            {values.map((value, index) => (
                // Values have no identity beyond their server order.
                <SummaryValue key={index} value={value} />
            ))}
        </div>
    )
}

function hasValues(summary: TableSummary, column: Column) {
    return !!summary.columns[column.name]?.length
}

function placeholders(count: number, className = 'fi-ta-cell') {
    return Array.from({ length: count }, (_, index) => (
        <td key={index} className={className} />
    ))
}

/** A row of the records table: the heading covers the leading columns without summaries. */
export function SummaryRow({
    summary,
    layout,
    hidden,
}: {
    summary: TableSummary
    layout: SummaryLayout
    hidden?: boolean
}) {
    const { columns } = layout
    if (!columns.some((column) => hasValues(summary, column))) return null

    let span = 1
    while (span < columns.length && !hasValues(summary, columns[span])) span++
    const first = summary.columns[columns[0].name]

    return (
        <tr className="fi-ta-row fi-ta-summary-row" hidden={hidden}>
            {placeholders(layout.before)}
            <th
                scope="row"
                colSpan={span > 1 ? span : undefined}
                className="fi-ta-cell fi-ta-summary-row-heading-cell"
            >
                <bdi>{summary.heading}</bdi>
                {!!first?.length && <SummaryValues values={first} />}
            </th>
            {columns.slice(span).map((column) => (
                <td key={column.name} className={cellClassName(column)}>
                    {hasValues(summary, column) && (
                        <SummaryValues values={summary.columns[column.name]} />
                    )}
                </td>
            ))}
            {placeholders(layout.after)}
        </tr>
    )
}

/** How many leading columns the group title covers in its header row, or 0 when the first column has summaries. */
export function summaryHeaderSpan(summary: TableSummary, columns: Column[]) {
    const span = columns.findIndex((column) => hasValues(summary, column))
    return span < 0 ? columns.length : span
}

/** The cells after the group title in a group header row. */
export function SummaryHeaderCells({
    summary,
    layout,
    span,
}: {
    summary: TableSummary
    layout: SummaryLayout
    span: number
}) {
    return (
        <>
            {layout.columns.slice(span).map((column) => (
                <td
                    key={column.name}
                    className={`${cellClassName(column)} fi-ta-group-header-summary-cell`}
                >
                    {hasValues(summary, column) && (
                        <SummaryValues values={summary.columns[column.name]} />
                    )}
                </td>
            ))}
            {placeholders(
                layout.after,
                'fi-ta-cell fi-ta-group-header-summary-cell',
            )}
        </>
    )
}

/** A separate table for list layouts: a heading column, then only the columns with summaries, each named because list layouts have no column headers. */
export function SummaryTable({
    summaries,
    columns,
    className,
}: {
    summaries: KeyedSummary[]
    columns: Column[]
    className?: string
}) {
    const rows = summaries.filter(({ summary }) =>
        columns.some((column) => hasValues(summary, column)),
    )
    const shown = columns.filter((column) =>
        rows.some(({ summary }) => hasValues(summary, column)),
    )
    if (!rows.length) return null

    return (
        <table
            className={['fi-ta-table fi-ta-summary-table', className]
                .filter(Boolean)
                .join(' ')}
        >
            <tbody>
                {rows.map(({ key, summary }) => (
                    <tr key={key} className="fi-ta-row fi-ta-summary-row">
                        <th
                            scope="row"
                            className="fi-ta-cell fi-ta-summary-row-heading-cell"
                        >
                            <bdi>{summary.heading}</bdi>
                        </th>
                        {shown.map((column) => (
                            <td key={column.name} className="fi-ta-cell">
                                {hasValues(summary, column) && (
                                    <>
                                        {column.label && (
                                            <span className="fi-ta-cell-label">
                                                {column.label}
                                            </span>
                                        )}
                                        <SummaryValues
                                            values={
                                                summary.columns[column.name]
                                            }
                                        />
                                    </>
                                )}
                            </td>
                        ))}
                    </tr>
                ))}
            </tbody>
        </table>
    )
}
