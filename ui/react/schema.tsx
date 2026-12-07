import { Fragment } from 'react'

import type { SchemaComponent, SchemaComponentProps } from '../core/contract'
import {
    type ComponentRenderer,
    components,
    registerBuiltIns,
} from './components'
import { Form } from './form'
import { RepeaterField, RepeaterItem } from './repeater'
import { Section } from './section'
import { SelectField } from './select'
import { Text } from './text'
import { TextInputField } from './text-input'

registerBuiltIns({
    section: (props: SchemaComponentProps['section'], children) => (
        <Section {...props}>{children}</Section>
    ),
    text: (props: SchemaComponentProps['text']) => <Text {...props} />,
    form: (props: SchemaComponentProps['form'], _children, schema, key) => (
        <Form {...props} componentKey={key} schema={schema} />
    ),
    'text-input': (props: SchemaComponentProps['text-input']) => (
        <TextInputField {...props} />
    ),
    select: (
        props: SchemaComponentProps['select'],
        _children,
        _schema,
        key,
    ) => <SelectField {...props} componentKey={key} />,
    repeater: (
        props: SchemaComponentProps['repeater'],
        children,
        _schema,
        key,
    ) => (
        <RepeaterField {...props} componentKey={key}>
            {children}
        </RepeaterField>
    ),
    'repeater-item': (
        props: SchemaComponentProps['repeater-item'],
        children,
    ) => <RepeaterItem {...props}>{children}</RepeaterItem>,
})

/** Renders the components of a schema that a Rust or Go page sends. */
export function Schema({ schema }: { schema: SchemaComponent[] }) {
    return (
        <div className="fi-sc">
            {schema.map((component, index) => {
                const render = components.get(component.type) as
                    ComponentRenderer<unknown> | undefined

                // The server may send a `type` that nothing registered.
                if (!render) {
                    throw new Error(
                        `Filament has no component for the schema type \`${component.type}\`. Register it with \`registerComponents()\`.`,
                    )
                }

                // A hidden component keeps its place, so it shows again in it.
                if (component.hidden) {
                    return <Fragment key={index} />
                }

                return (
                    <Fragment key={index}>
                        {render(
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
