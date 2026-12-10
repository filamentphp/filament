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
import { fieldNames, renderKeys } from './schema-values'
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
    select: Object.assign(
        (
            props: SchemaComponentProps['select'],
            _children: unknown,
            _schema: SchemaComponent[],
            key: string,
        ) => <SelectField {...props} componentKey={key} />,
        {
            whenHidden: (
                props: SchemaComponentProps['select'],
                key: string,
            ) => <SelectField {...props} componentKey={key} hidden />,
        },
    ),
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
    const form = useContext(FormContext)
    return (
        <SchemaNodes
            schema={schema}
            columns={columns}
            visibleNames={
                form ? fieldNames(schema, form.shownValues) : undefined
            }
        />
    )
}

function SchemaNodes({
    schema,
    hidden = false,
    columns = 1,
    visibleNames,
}: {
    schema: SchemaComponent[]
    hidden?: boolean
    columns?: number
    visibleNames?: Set<string>
}) {
    const form = useContext(FormContext)
    const values = form?.shownValues ?? noValues
    const keys = renderKeys(schema)

    const nodes = schema.map((component, index) => {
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

        if (
            hidden ||
            (component.hiddenWhen &&
                evaluate(component.hiddenWhen, values) === true)
        ) {
            if (!visibleNames) return <Fragment key={keys[index]} />
            const name = 'name' in props ? props.name : undefined
            return (
                <Fragment key={keys[index]}>
                    {typeof name === 'string' &&
                        !visibleNames.has(name) &&
                        render.whenHidden?.(props, component.key ?? '')}
                    {component.schema && (
                        <SchemaNodes
                            schema={component.schema}
                            hidden
                            visibleNames={visibleNames}
                        />
                    )}
                </Fragment>
            )
        }

        const body: SchemaComponent[] = []
        const slots: Record<string, ReactNode> = Object.create(null)
        for (const child of component.schema ?? []) {
            if (child.type !== 'slot') {
                body.push(child)
            } else if (!child.hidden && typeof child.props.slot === 'string') {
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
                        <SchemaNodes
                            schema={[child]}
                            visibleNames={visibleNames}
                        />
                    )
                }
            }
        }

        return (
            <Fragment key={keys[index]}>
                {render(
                    props,
                    body.length > 0 && (
                        <SchemaNodes
                            visibleNames={visibleNames}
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
    })
    return hidden ? (
        <>{nodes}</>
    ) : (
        <div
            className="fi-sc"
            style={{ '--fi-sc-columns': columns } as CSSProperties}
        >
            {nodes}
        </div>
    )
}
