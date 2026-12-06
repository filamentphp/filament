import { Fragment, type ReactNode } from 'react'

import type { SchemaComponent, SchemaComponentProps } from '../core/contract'
import { Form } from './form'
import { RepeaterField, RepeaterItem } from './repeater'
import { Section } from './section'
import { SelectField } from './select'
import { Text } from './text'
import { TextInputField } from './text-input'

type SchemaComponentType = keyof SchemaComponentProps

// Each schema component `type` that the Rust and Go packages send, and how
// to render it from its props. Child components arrive as `children`, and as
// `schema` for a form, which renders them again after a live field changes.
// Components with methods also get their absolute `key`, which addresses them.
const components: {
    [Type in SchemaComponentType]: (
        props: SchemaComponentProps[Type],
        children: ReactNode,
        schema: SchemaComponent[],
        key: string,
    ) => ReactNode
} = {
    section: (props, children) => <Section {...props}>{children}</Section>,
    text: (props) => <Text {...props} />,
    form: (props, _children, schema, key) => (
        <Form {...props} formKey={key} schema={schema} />
    ),
    'text-input': (props) => <TextInputField {...props} />,
    select: (props, _children, _schema, key) => (
        <SelectField {...props} componentKey={key} />
    ),
    repeater: (props, children, _schema, key) => (
        <RepeaterField {...props} componentKey={key}>
            {children}
        </RepeaterField>
    ),
    'repeater-item': (props, children) => (
        <RepeaterItem {...props}>{children}</RepeaterItem>
    ),
}

function render<Type extends SchemaComponentType>(
    type: Type,
    props: SchemaComponentProps[Type],
    children: ReactNode,
    schema: SchemaComponent[],
    key: string,
): ReactNode {
    return components[type](props, children, schema, key)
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
                            component.key ?? '',
                        )}
                    </Fragment>
                )
            })}
        </div>
    )
}
