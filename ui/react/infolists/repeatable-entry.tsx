import type { ReactNode } from 'react'

import type {
    RepeatableEntryProps,
    SchemaComponent,
    SchemaLayout,
} from '../../core/contract'
import { Schema, useSchemaVisibility } from '../schema'
import { renderKeys } from '../schema-values'
import { EntryLayout } from './entry'

/** Renders each item's child schema without creating or binding form fields. */
export function RepeatableEntry({
    schema,
    layout,
    table,
    contained,
    placeholder,
    ...entry
}: RepeatableEntryProps & {
    schema: SchemaComponent[]
    layout?: SchemaLayout
    slots?: Record<string, ReactNode>
}) {
    const isVisible = useSchemaVisibility()
    const items = schema.filter(isVisible)
    let value: ReactNode = placeholder

    if (items.length && table?.length) {
        const keys = renderKeys(items)

        value = (
            <div className="fi-repeatable-table">
                <table aria-label={entry.label}>
                    <thead>
                        <tr>
                            {table.map((column, index) => (
                                <th
                                    key={index}
                                    scope="col"
                                    data-alignment={column.alignment}
                                    data-wrap={
                                        column.wrapHeader ? '' : undefined
                                    }
                                    style={{ width: column.width ?? undefined }}
                                >
                                    <span
                                        data-hidden={
                                            column.hiddenHeaderLabel
                                                ? ''
                                                : undefined
                                        }
                                    >
                                        {column.label}
                                    </span>
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {items.map((item, index) => {
                            const cells = item.schema ?? []
                            const cellKeys = renderKeys(cells)

                            return (
                                <tr key={keys[index]}>
                                    {cells.map((cell, position) => (
                                        <td key={cellKeys[position]}>
                                            <Schema schema={[cell]} />
                                        </td>
                                    ))}
                                </tr>
                            )
                        })}
                    </tbody>
                </table>
            </div>
        )
    } else if (items.length) {
        value = (
            <Schema
                schema={items}
                layout={layout}
                list="ul"
                className={
                    contained ? 'fi-repeatable fi-contained' : 'fi-repeatable'
                }
            />
        )
    }

    return (
        <EntryLayout {...entry} isPlaceholder={!items.length} value={value} />
    )
}
