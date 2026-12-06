import { Fragment, type ReactNode } from 'react'

import type { SchemaComponent, SchemaComponentProps } from '../core/contract'
import { Form } from './form'
import { Section } from './section'
import { SelectField } from './select'
import { Text } from './text'
import { TextInputField } from './text-input'

type SchemaComponentType = keyof SchemaComponentProps

// Each schema component `type` that the Rust and Go packages send, and how
// to render it from its props. Child components arrive as `children`, and as
// `schema` for a form, which renders them again after a live field changes.
const components: {
    [Type in SchemaComponentType]: (
        props: SchemaComponentProps[Type],
        children: ReactNode,
        schema: SchemaComponent[],
    ) => ReactNode
} = {
    section: (props, children) => <Section {...props}>{children}</Section>,
    text: (props) => <Text {...props} />,
    form: (props, _children, schema) => <Form {...props} schema={schema} />,
    'text-input': (props) => <TextInputField {...props} />,
    select: (props) => <SelectField {...props} />,
}

function render<Type extends SchemaComponentType>(
    type: Type,
    props: SchemaComponentProps[Type],
    children: ReactNode,
    schema: SchemaComponent[],
): ReactNode {
    return components[type](props, children, schema)
}

/** Renders the components of a schema that a Rust or Go page sends. */
export function Schema({ schema }: { schema: SchemaComponent[] }) {
    return (
        <div className="fi-sc">
            {schema.map((component, index) => {
                // The server may send a `type` that this version doesn't know.
                if (!Object.hasOwn(components, component.type)) {
                    throw new Error(
                        `Filament has no component for the schema type \`${component.type}\`.`,
                    )
                }

                // A hidden component keeps its place, so it shows again in it.
                if (component.hidden) {
                    return <Fragment key={index} />
                }

                return (
                    <Fragment key={index}>
                        {render(
                            component.type,
                            component.props,
                            component.schema && (
                                <Schema schema={component.schema} />
                            ),
                            component.schema ?? [],
                        )}
                    </Fragment>
                )
            })}
        </div>
    )
}
