import type { FlexProps, SchemaComponent, SchemaLayout } from '../core/contract'
import { Schema } from './schema'

export function Flex({
    from,
    alignment,
    verticalAlignment,
    extraAttributes,
    schema,
    layout,
    toolbar,
}: FlexProps & {
    schema: SchemaComponent[]
    layout?: SchemaLayout
    toolbar?: boolean
}) {
    return (
        <Schema
            schema={schema}
            layout={{
                gap: layout?.gap,
                rootHeadingLevel: layout?.rootHeadingLevel,
            }}
            attributes={extraAttributes}
            growable
            className={[
                toolbar ? 'fi-sc-flex fi-ta-header-toolbar' : 'fi-sc-flex',
                `fi-from-${from}`,
                `fi-align-${alignment}`,
                `fi-vertical-align-${verticalAlignment}`,
            ].join(' ')}
        />
    )
}
