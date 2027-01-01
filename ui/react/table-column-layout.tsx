import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@ui-sdk/react/collapsible'
import {
    type ReactNode,
    type RefObject,
    useLayoutEffect,
    useState,
} from 'react'

import type {
    SchemaLayout,
    TableColumnVisibility,
    TableLayout,
    TableProps,
} from '../core/contract'
import { breakpoints, gridStyle } from './grid'
import { Icon } from './icon'
import { withAttributes } from './input-attributes'
import { useTranslations } from './translations'

export function useTableColumnLayout(
    root: RefObject<HTMLDivElement | null>,
    table: TableProps,
) {
    const [width, setWidth] = useState(0)
    const overrides = table.records.flatMap(({ columnVisibility }) =>
        columnVisibility ? [columnVisibility] : [],
    )
    const responsive = !!(
        table.hasColumnsLayout ||
        table.stackedOnMobile ||
        overrides.length ||
        table.columns.some((column) => column.visibleFrom || column.hiddenFrom)
    )
    useLayoutEffect(() => {
        const element = root.current
        if (!responsive || !element) return
        const update = () => {
            const viewport = getComputedStyle(element)
                .getPropertyValue('--fi-viewport')
                .trim()
            setWidth(
                Math.max(
                    0,
                    breakpoints.findIndex((key) => key === viewport),
                ),
            )
        }
        update()
        window.addEventListener('resize', update)
        return () => window.removeEventListener('resize', update)
    }, [root, responsive])

    function visible({ visibleFrom, hiddenFrom }: TableColumnVisibility) {
        return (
            (!visibleFrom || width >= breakpoints.indexOf(visibleFrom)) &&
            (!hiddenFrom || width < breakpoints.indexOf(hiddenFrom))
        )
    }

    const stacked = !!table.stackedOnMobile && width === 0
    const isList = !!table.hasColumnsLayout || stacked
    const indices = new Map(
        table.columns.map(({ name }, index) => [name, index]),
    )
    const visibleColumns = table.columns.filter(
        (column) =>
            visible(column) ||
            overrides.some(
                (bounds) =>
                    Object.hasOwn(bounds, column.name) &&
                    visible(bounds[column.name]),
            ),
    )

    function firstColumn(
        nodes: TableLayout[],
        shown: (index: number) => boolean,
        topLevel = true,
    ): number | undefined {
        for (const node of nodes) {
            if (!visible(node) || (topLevel && 'collapsed' in node)) continue
            if ('children' in node) {
                const index = firstColumn(node.children, shown, false)
                if (index !== undefined) return index
                continue
            }
            const index = indices.get(node.name)
            if (index !== undefined && shown(index)) return index
        }
    }

    return { visible, visibleColumns, stacked, isList, indices, firstColumn }
}

type Column = TableProps['columns'][number]

/** A body or summary cell's classes, lining its content up with the column's heading. */
export function cellClassName({ alignment, verticalAlignment }: Column) {
    return [
        'fi-ta-cell',
        alignment && `fi-align-${alignment}`,
        verticalAlignment && `fi-vertical-align-${verticalAlignment}`,
    ]
        .filter(Boolean)
        .join(' ')
}

/** Adjacent visible columns under one group heading, or one ungrouped column. */
export function columnRuns(columns: Column[]) {
    const runs: { group?: number; columns: Column[] }[] = []
    for (const column of columns) {
        const last = runs.at(-1)
        if (last && column.group !== undefined && last.group === column.group)
            last.columns.push(column)
        else runs.push({ group: column.group, columns: [column] })
    }
    return runs
}

function groupClass(node: Exclude<TableLayout, { name: string }>) {
    switch (node.type) {
        case 'split':
            return `fi-ta-split fi-sc fi-sc-flex fi-vertical-align-center fi-from-${node.from ?? 'default'}`
        case 'grid':
            return 'fi-ta-grid fi-sc'
        case 'panel':
            return 'fi-ta-panel'
        case 'stack': {
            const alignment = node.alignment ?? 'start'
            const gap =
                typeof node.space === 'number'
                    ? ['', 'fi-gap-sm', 'fi-gap-md', 'fi-gap-lg'][node.space]
                    : node.space
            return [
                'fi-ta-stack',
                [
                    'start',
                    'center',
                    'end',
                    'left',
                    'right',
                    'between',
                    'justify',
                ].includes(alignment)
                    ? `fi-align-${alignment}`
                    : alignment,
                gap,
            ]
                .filter(Boolean)
                .join(' ')
        }
    }
}

export function RecordLayout({
    record,
    reordering,
    fallback,
    visible,
    renderCell,
    children,
    controls,
}: {
    record: TableProps['records'][number]
    reordering?: boolean
    fallback: ReactNode
    visible: (node: TableColumnVisibility) => boolean
    renderCell: (name: string) => ReactNode
    children: ReactNode
    controls: ReactNode
}) {
    const t = useTranslations()

    function item(
        node: TableLayout,
        columns?: SchemaLayout['columns'],
    ): ReactNode {
        if (!visible(node)) return null
        let content
        if ('name' in node) {
            content = renderCell(node.name)
            if (!content) return null
        } else {
            const grid = node.type === 'grid' ? node.columns : undefined
            const items = node.children.map((child) => item(child, grid))
            if (!items.some(Boolean)) return null
            content = (
                <div
                    {...withAttributes(node.extraAttributes, {
                        className: groupClass(node),
                        style: grid && gridStyle({ columns: grid }),
                    })}
                    data-columns={grid && ''}
                >
                    {items}
                </div>
            )
        }

        let first = node
        while ('children' in first) first = first.children[0]
        return (
            <div
                key={first.name}
                className={
                    node.grow === false
                        ? 'fi-sc-item'
                        : 'fi-sc-item fi-growable'
                }
                style={
                    columns &&
                    node.columnSpan &&
                    gridStyle({ columnSpan: node.columnSpan })
                }
            >
                {content}
            </div>
        )
    }

    const layout = record.layout ?? []
    const details =
        !reordering && layout.findLast((node) => 'collapsed' in node)
    const panel = details && item(details)
    const content = (
        <div className="fi-ta-record-content-ctn">
            {children}
            <div className="fi-ta-record-content">
                {fallback}
                {layout.map((node) =>
                    'collapsed' in node ? null : item(node),
                )}
            </div>
            {controls}
            {panel && (
                <CollapsibleTrigger
                    className="fi-ta-record-collapse-btn"
                    aria-label={t(
                        'filament-tables::table.actions.toggle_record_content.label',
                        { key: record.key },
                    )}
                >
                    <Icon alias="tables::columns.collapse-button" />
                </CollapsibleTrigger>
            )}
        </div>
    )

    return details && 'collapsed' in details ? (
        <Collapsible defaultOpen={!details.collapsed}>
            {content}
            {panel && <CollapsiblePanel keepMounted>{panel}</CollapsiblePanel>}
        </Collapsible>
    ) : (
        content
    )
}
