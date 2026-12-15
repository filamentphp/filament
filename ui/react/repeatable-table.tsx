import { createContext, type ReactNode, useContext } from 'react'

import type { SchemaComponent, TableColumn } from '../core/contract'
import { Schema, useSchemaVisibility } from './schema'
import { renderKeys } from './schema-values'

const TableColumns = createContext<TableColumn[] | null>(null)

/** Provides the column headings to registered row renderers. */
export function RepeatableTable({
    label,
    columns,
    actions,
    children,
}: {
    label: string
    columns: TableColumn[]
    actions?: boolean
    children: ReactNode
}) {
    return (
        <div className="fi-repeatable-table">
            <table aria-label={label}>
                <thead>
                    <tr>
                        {columns.map((column, index) => (
                            <th
                                key={index}
                                scope="col"
                                data-alignment={column.alignment}
                                data-wrap={column.wrapHeader ? '' : undefined}
                                style={{ width: column.width ?? undefined }}
                            >
                                <span
                                    data-hidden={
                                        column.hiddenHeaderLabel
                                            ? ''
                                            : undefined
                                    }
                                    data-required={column.required || undefined}
                                >
                                    {column.label}
                                </span>
                            </th>
                        ))}
                        {actions && (
                            <th
                                scope="col"
                                className="fi-repeatable-table-actions"
                            >
                                <span data-hidden="">Actions</span>
                            </th>
                        )}
                    </tr>
                </thead>
                <tbody>
                    <TableColumns.Provider value={columns}>
                        {children}
                    </TableColumns.Provider>
                </tbody>
            </table>
        </div>
    )
}

export function RepeatableItem({
    schema,
    children,
}: {
    schema: SchemaComponent[]
    children: ReactNode
}) {
    return useContext(TableColumns) ? (
        <tr>
            <RepeatableTableCells schema={schema} />
        </tr>
    ) : (
        children
    )
}

/** Keeps hidden cells in column order without passing the layout to nested lists. */
export function RepeatableTableCells({
    schema,
}: {
    schema: SchemaComponent[]
}) {
    const columns = useContext(TableColumns)
    const isVisible = useSchemaVisibility()
    const keys = renderKeys(schema)

    return schema.map((cell, index) => {
        const column = columns?.[index]

        return (
            <td
                key={keys[index]}
                data-vertical-alignment={column?.verticalAlignment}
            >
                {isVisible(cell) && (
                    <TableColumns.Provider value={null}>
                        {column && !column.hiddenHeaderLabel && (
                            <span
                                className="fi-repeatable-table-label"
                                aria-hidden="true"
                            >
                                {column.label}
                            </span>
                        )}
                        <Schema schema={[cell]} />
                    </TableColumns.Provider>
                )}
            </td>
        )
    })
}
