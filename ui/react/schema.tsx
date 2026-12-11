import { type CSSProperties, Fragment, type ReactNode, useContext } from 'react'

import type {
    FormValue,
    SchemaComponent,
    SchemaComponentProps,
} from '../core/contract'
import { evaluate } from '../core/expression'
import {
    type ComponentRenderer,
    components,
    registerBuiltIns,
} from './components'
import { Form, FormContext } from './form'
import { RepeaterField, RepeaterItem } from './repeater'
import { renderKeys } from './schema-values'
import { Section } from './section'
import { SelectField } from './select'
import { Text } from './text'
import { TextInputField } from './text-input'

registerBuiltIns({
    slot: (_props: SchemaComponentProps['slot'], children) => children,
    section: (
        props: SchemaComponentProps['section'],
        children,
        _schema,
        _key,
        _columns,
        slots,
    ) => (
        <Section {...props} header={slots.header} footer={slots.footer}>
            {children}
        </Section>
    ),
    text: (props: SchemaComponentProps['text']) => <Text {...props} />,
    form: (
        props: SchemaComponentProps['form'],
        _children,
        schema,
        key,
        columns,
    ) => (
        <Form {...props} componentKey={key} schema={schema} columns={columns} />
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

const noValues: Record<string, FormValue> = {}

/**
 * Renders the components of a schema that a Filament page sends, applying
 * their expressions to the values of the form around them that the server
 * shows.
 */
export function Schema({
    schema,
    columns = 1,
}: {
    schema: SchemaComponent[]
    columns?: number
}) {
    const values = useContext(FormContext)?.shownValues ?? noValues
    const keys = renderKeys(schema)

    return (
        <div
            className="fi-sc"
            style={{ '--fi-sc-columns': columns } as CSSProperties}
        >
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
                if (
                    component.hidden ||
                    (component.hiddenWhen &&
                        evaluate(component.hiddenWhen, values) === true)
                ) {
                    return <Fragment key={keys[index]} />
                }

                const props = component.expressions
                    ? {
                          ...component.props,
                          ...Object.fromEntries(
                              Object.entries(component.expressions).map(
                                  ([name, expression]) => [
                                      name,
                                      evaluate(expression, values),
                                  ],
                              ),
                          ),
                      }
                    : component.props

                const body: SchemaComponent[] = []
                const slots: Record<string, ReactNode> = Object.create(null)
                for (const child of component.schema ?? []) {
                    if (child.type !== 'slot') {
                        body.push(child)
                    } else if (
                        !child.hidden &&
                        typeof child.props.slot === 'string'
                    ) {
                        const visible = (child.schema ?? []).some(
                            (node) =>
                                !node.hidden &&
                                !(
                                    node.hiddenWhen &&
                                    evaluate(node.hiddenWhen, values) === true
                                ),
                        )
                        if (visible) {
                            slots[child.props.slot] = (
                                <Schema schema={[child]} />
                            )
                        }
                    }
                }

                return (
                    <Fragment key={keys[index]}>
                        {render(
                            props,
                            body.length > 0 && (
                                <Schema
                                    schema={body}
                                    columns={component.schemaColumns}
                                />
                            ),
                            body,
                            component.key ?? '',
                            component.schemaColumns ?? 1,
                            slots,
                        )}
                    </Fragment>
                )
            })}
        </div>
    )
}
