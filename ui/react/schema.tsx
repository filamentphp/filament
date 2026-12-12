import { type CSSProperties, Fragment, type ReactNode, useContext } from 'react'

import type {
    ColumnSpan,
    FormValue,
    SchemaComponent,
    SchemaComponentProps,
    SchemaLayout,
} from '../core/contract'
import { evaluate } from '../core/expression'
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
import { TextEntry } from './text-entry'
import { convertTextInputValue, TextInputField } from './text-input'

registerBuiltIns({
    slot: (_props: SchemaComponentProps['slot'], children) => children,
    section: (
        props: SchemaComponentProps['section'],
        children,
        _schema,
        key,
        _layout,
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
    'text-entry': (
        props: SchemaComponentProps['text-entry'],
        children,
        _schema,
        _key,
        _layout,
        slots,
    ) => (
        <TextEntry {...props} slots={slots}>
            {children}
        </TextEntry>
    ),
    form: (
        props: SchemaComponentProps['form'],
        _children,
        schema,
        key,
        layout,
    ) => <Form {...props} componentKey={key} schema={schema} layout={layout} />,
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

const breakpoints = ['default', 'sm', 'md', 'lg', 'xl', '2xl'] as const

// Carry the requested span forward, not the clamped span: the grid may grow again.
function gridStyle(
    columns: SchemaLayout['columns'],
    span?: ColumnSpan,
): CSSProperties {
    const style: Record<string, number> = {}
    let count = 1
    let requested: number | 'full' = 1

    for (const breakpoint of breakpoints) {
        count = columns?.[breakpoint] ?? count
        requested = span?.[breakpoint] ?? requested
        style[`--fi-sc-${breakpoint}`] =
            !span || requested === 'full' ? count : Math.min(count, requested)
    }

    return style
}

/**
 * Renders the components of a schema that a Filament page sends, applying
 * their expressions to the values of the form around them that the server
 * shows.
 */
export function Schema({
    schema,
    layout,
}: {
    schema: SchemaComponent[]
    layout?: SchemaLayout
}) {
    const values = useContext(FormContext)?.shownValues ?? noValues
    const keys = renderKeys(schema)
    const isVisible = (node: SchemaComponent) =>
        !node.hidden &&
        !(node.hiddenWhen && evaluate(node.hiddenWhen, values) === true)

    return (
        <div
            className="fi-sc"
            data-gap={layout?.gap}
            data-columns={layout?.columns && ''}
            style={layout?.columns && gridStyle(layout.columns)}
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
                        }
                    }
                }

                return (
                    <div
                        key={keys[index]}
                        className="fi-sc-item"
                        data-span={component.columnSpan && ''}
                        style={
                            component.columnSpan &&
                            gridStyle(layout?.columns, component.columnSpan)
                        }
                    >
                        {render(
                            props,
                            body.some(isVisible) && (
                                <Schema
                                    schema={body}
                                    layout={component.schemaLayout}
                                />
                            ),
                            body,
                            component.key ?? '',
                            component.schemaLayout,
                            slots,
                        )}
                    </div>
                )
            })}
        </div>
    )
}
