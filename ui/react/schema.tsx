import { type CSSProperties, Fragment, type ReactNode, useContext } from 'react'

import type {
    FormValue,
    ModalSurfaceDefinition,
    SchemaComponent,
    SchemaComponentProps,
} from '../core/contract'
import { evaluate } from '../core/expression'
import { Action } from './action'
import {
    type ComponentRenderer,
    components,
    registerBuiltIns,
} from './components'
import { Form, FormContext } from './form'
import { RepeaterField, RepeaterItem } from './repeater'
import { componentProps, renderKeys } from './schema-values'
import { Section } from './section'
import { convertSelectValue, SelectField } from './select'
import { Text } from './text'
import { convertTextInputValue, TextInputField } from './text-input'
import { FormTargets, FormTargetsContext } from './form-targets'
import { SurfaceOwner } from './use-surface'

registerBuiltIns({
    slot: (_props: SchemaComponentProps['slot'], children) => children,
    section: (
        props: SchemaComponentProps['section'],
        children,
        _schema,
        key,
        _columns,
        slots,
    ) => (
        <Section
            {...props}
            componentKey={key}
            header={slots.header}
            footer={slots.footer}
        >
            {children}
        </Section>
    ),
    text: (props: SchemaComponentProps['text']) => <Text {...props} />,
    button: (
        props: SchemaComponentProps['button'],
        _children,
        _schema,
        key,
    ) => <Action {...props} componentKey={key} />,
    form: Object.assign(
        ((
            props: SchemaComponentProps['form'],
            _children,
            schema,
            key,
            columns,
            _slots,
            surfaces,
        ) => (
            <Form
                {...props}
                componentKey={key}
                schema={schema}
                columns={columns}
                surfaces={surfaces}
            />
        )) satisfies ComponentRenderer<SchemaComponentProps['form']>,
        { ownsSurfaces: true },
    ),
    'text-input': Object.assign(
        (props: SchemaComponentProps['text-input']) => (
            <TextInputField {...props} />
        ),
        { convertValue: convertTextInputValue },
    ),
    select: Object.assign(
        (
            props: SchemaComponentProps['select'],
            _children: ReactNode,
            _schema: SchemaComponent[],
            key: string,
        ) => <SelectField {...props} componentKey={key} />,
        { convertValue: convertSelectValue },
    ),
    repeater: (
        props: SchemaComponentProps['repeater'],
        children,
        _schema,
        key,
        _columns,
        slots,
    ) => (
        <RepeaterField {...props} componentKey={key} slots={slots}>
            {children}
        </RepeaterField>
    ),
    'repeater-item': (
        props: SchemaComponentProps['repeater-item'],
        children,
        _schema,
        _key,
        _columns,
        slots,
    ) => (
        <RepeaterItem {...props} slots={slots}>
            {children}
        </RepeaterItem>
    ),
})

const noValues: Record<string, FormValue> = {}
const noSurfaces: Record<string, ModalSurfaceDefinition> = {}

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
    const targets = useContext(FormTargetsContext)
    if (!targets)
        return (
            <FormTargets>
                <Schema schema={schema} columns={columns} />
            </FormTargets>
        )
    return <SchemaBody schema={schema} columns={columns} />
}

function SchemaBody({
    schema,
    columns,
}: {
    schema: SchemaComponent[]
    columns: number
}) {
    const form = useContext(FormContext)
    const values = form?.shownValues ?? noValues
    const keys = renderKeys(schema)
    const isVisible = (node: SchemaComponent) =>
        !node.hidden &&
        !(node.hiddenWhen && evaluate(node.hiddenWhen, values) === true)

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
                    ? componentProps(component, values)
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
                        if (isVisible(child) && child.schema?.some(isVisible)) {
                            slots[child.props.slot] = (
                                <Schema schema={[child]} />
                            )
                        } else {
                            slots[child.props.slot] = null
                        }
                    }
                }

                const rendered = render(
                    props,
                    body.some(isVisible) && (
                        <Schema
                            schema={body}
                            columns={component.schemaColumns}
                        />
                    ),
                    body,
                    component.key ?? '',
                    component.schemaColumns ?? 1,
                    slots,
                    component.surfaces,
                )
                return !render.ownsSurfaces ? (
                    <SurfaceOwner
                        key={keys[index]}
                        componentKey={component.key ?? ''}
                        definitions={component.surfaces ?? noSurfaces}
                    >
                        {rendered}
                    </SurfaceOwner>
                ) : (
                    <Fragment key={keys[index]}>{rendered}</Fragment>
                )
            })}
        </div>
    )
}
