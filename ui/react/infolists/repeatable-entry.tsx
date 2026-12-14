import type { ReactNode } from 'react'

import type {
    RepeatableEntryProps,
    SchemaComponent,
    SchemaLayout,
} from '../../core/contract'
import { RepeatableTable } from '../repeatable-table'
import { Schema, useSchemaVisibility } from '../schema'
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
        value = (
            <RepeatableTable label={entry.label} columns={table}>
                <Schema schema={items} unwrapped />
            </RepeatableTable>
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
