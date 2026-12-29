import type { ReactNode } from 'react'

import type {
    RepeatableEntryProps,
    SchemaComponent,
    SchemaLayout,
} from '../../core/contract'
import { RepeatableTable } from '../repeatable-table'
import { Schema, useSchemaVisibility } from '../schema'
import { EntryLayout, EntryPlaceholder } from './entry'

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
    let value: ReactNode = <EntryPlaceholder placeholder={placeholder} />

    if (items.length && table?.length) {
        value = (
            <RepeatableTable label={entry.label} columns={table}>
                <Schema schema={items} layout={layout} unwrapped />
            </RepeatableTable>
        )
    } else if (items.length) {
        value = (
            <Schema
                schema={items}
                layout={layout}
                list="ul"
                className={
                    contained
                        ? 'fi-in-repeatable fi-contained'
                        : 'fi-in-repeatable'
                }
            />
        )
    }

    return <EntryLayout {...entry} value={value} />
}
