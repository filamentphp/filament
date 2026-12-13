import type { ReactNode } from 'react'

import type {
    SchemaComponent,
    SchemaLayout,
    TextSize,
    UnorderedListProps,
} from '../core/contract'
import { gridAttributes, useSchemaItems } from './schema'
import { textSizeClass } from './text'

export function UnorderedList({
    size,
    schema,
    layout,
}: UnorderedListProps & { schema: SchemaComponent[]; layout?: SchemaLayout }) {
    const items = useSchemaItems(schema, layout, 'li')

    return items.length ? list(size, items, layout) : null
}

export function renderUnorderedList(
    { size }: UnorderedListProps,
    children: ReactNode,
    _schema: SchemaComponent[],
    _key: string,
    layout?: SchemaLayout,
) {
    return children && list(size, children, layout)
}

function list(
    size: TextSize | null,
    children: ReactNode,
    layout?: SchemaLayout,
) {
    return (
        <ul
            className={`fi-sc fi-sc-unordered-list${textSizeClass(size)}`}
            {...gridAttributes(layout)}
        >
            {children}
        </ul>
    )
}
