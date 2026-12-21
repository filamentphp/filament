import type { FlexProps, SchemaComponent, SchemaLayout } from '../core/contract'
import { Schema } from './schema'

export function Flex({
    from,
    alignment,
    verticalAlignment,
    extraAttributes,
    schema,
    layout,
}: FlexProps & { schema: SchemaComponent[]; layout?: SchemaLayout }) {
    return (
        <Schema
            schema={schema}
            layout={layout?.gap ? { gap: layout.gap } : undefined}
            attributes={extraAttributes}
            growable
            className={[
                'fi-sc-flex',
                `fi-from-${from}`,
                `fi-align-${alignment}`,
                `fi-vertical-align-${verticalAlignment}`,
            ].join(' ')}
        />
    )
}
