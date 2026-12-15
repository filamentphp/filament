import type {
    SchemaComponent,
    SchemaLayout,
    UnorderedListProps,
} from '../core/contract'
import { Schema } from './schema'
import { textSizeClass } from './text'

export function UnorderedList({
    size,
    schema,
    layout,
    extraAttributes,
}: UnorderedListProps & { schema: SchemaComponent[]; layout?: SchemaLayout }) {
    return (
        <Schema
            schema={schema}
            layout={layout}
            list="ul"
            className={`fi-sc-unordered-list${textSizeClass(size)}`}
            attributes={extraAttributes}
        />
    )
}
