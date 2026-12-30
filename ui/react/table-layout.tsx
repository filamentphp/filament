import { createContext, type ReactNode, useContext } from 'react'

import type { SchemaComponent, TableFiltersProps } from '../core/contract'
import { Schema, useActionLayout, useSchemaVisibility } from './schema'

export interface TableControls {
    heading: ReactNode
    headerActions: ReactNode
    toolbarActions: ReactNode
    selectionIndicator: ReactNode
    reorderTrigger: ReactNode
    reorderingIndicator: ReactNode
    search: ReactNode
    grouping: ReactNode
    sorting: ReactNode
    filters: (props: TableFiltersProps) => ReactNode
    filterIndicators: ReactNode
    columnManager: ReactNode
    pagination: ReactNode
}

export const TableLayoutContext = createContext<TableControls | null>(null)

function TableControl({
    name,
    props,
}: {
    name: keyof TableControls
    props: TableFiltersProps
}) {
    const layout = useContext(TableLayoutContext)
    return layout && (name === 'filters' ? layout.filters(props) : layout[name])
}

function control(name: keyof TableControls) {
    return Object.assign(
        (props: TableFiltersProps) => (
            <TableControl name={name} props={props} />
        ),
        { control: name },
    )
}

export const tableControls = {
    'table-heading': control('heading'),
    'table-header-actions': control('headerActions'),
    'table-toolbar-actions': control('toolbarActions'),
    'table-selection-indicator': control('selectionIndicator'),
    'table-reorder-trigger': control('reorderTrigger'),
    'table-reordering-indicator': control('reorderingIndicator'),
    'table-search': control('search'),
    'table-grouping': control('grouping'),
    'table-sorting': control('sorting'),
    'table-filters': control('filters'),
    'table-filter-indicators': control('filterIndicators'),
    'table-column-manager': control('columnManager'),
    'table-pagination': control('pagination'),
}

export function TableArea({
    slot,
    layout,
}: {
    slot: SchemaComponent
    layout: TableControls
}) {
    const isVisible = useSchemaVisibility()
    function prepare(nodes: SchemaComponent[]): SchemaComponent[] {
        return nodes.map((node) => {
            if (!isVisible(node)) return node
            const name =
                tableControls[node.type as keyof typeof tableControls]?.control
            if (
                name &&
                !(name === 'filters'
                    ? layout.filters(node.props as TableFiltersProps)
                    : layout[name])
            )
                return {
                    type: node.type,
                    key: node.key,
                    hidden: true,
                    props: {},
                }
            if (name === 'headerActions' || name === 'toolbarActions')
                return { grow: false, ...node }
            if (!node.schema || node.type === 'table') return node
            return { ...node, schema: prepare(node.schema) }
        })
    }
    const visible = isVisible(slot) && slot.type === 'slot'
    const { actions: schema, owners } = useActionLayout(
        visible ? prepare(slot.schema ?? []) : [],
    )
    if (!visible) return null
    return (
        <TableLayoutContext value={layout}>
            {owners}
            {schema.some(isVisible) && (
                <div
                    className={
                        slot.props.slot === 'header'
                            ? 'fi-ta-header-ctn'
                            : 'fi-ta-footer'
                    }
                >
                    <Schema schema={schema} layout={slot.schemaLayout} />
                </div>
            )}
        </TableLayoutContext>
    )
}
