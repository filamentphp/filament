import { type CSSProperties, type ReactNode, useContext } from 'react'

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
import { convertTextInputValue, TextInputField } from './text-input'
import { renderUnorderedList } from './unordered-list'

type ItemTag = 'div' | 'li'

type SchemaRenderer = ComponentRenderer<unknown> & {
    // Resolve items up front only when the renderer needs to know if any remain.
    itemTag?: ItemTag
}

registerBuiltIns({
    slot: Object.assign(
        (_props: SchemaComponentProps['slot'], children: ReactNode) => children,
        { itemTag: 'div' },
    ),
    section: Object.assign(
        (
            props: SchemaComponentProps['section'],
            children: ReactNode,
            _schema: SchemaComponent[],
            key: string,
            _layout: SchemaLayout | undefined,
            slots: Record<string, ReactNode>,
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
        { itemTag: 'div' },
    ),
    text: (props: SchemaComponentProps['text']) => <Text {...props} />,
    'unordered-list': Object.assign(renderUnorderedList, { itemTag: 'li' }),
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

export function gridAttributes(layout?: SchemaLayout) {
    return {
        'data-gap': layout?.gap,
        'data-columns': layout?.columns && '',
        style: layout?.columns && gridStyle(layout.columns),
    }
}

function grid(items: ReactNode, layout?: SchemaLayout) {
    return (
        <div className="fi-sc" {...gridAttributes(layout)}>
            {items}
        </div>
    )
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
    return grid(useSchemaItems(schema, layout), layout)
}

export function useSchemaItems(
    schema: SchemaComponent[],
    layout?: SchemaLayout,
    item: ItemTag = 'div',
) {
    const values = useContext(FormContext)?.shownValues ?? noValues
    const isVisible = (
        node: SchemaComponent,
    ): node is Exclude<SchemaComponent, { hidden: true }> =>
        !node.hidden &&
        !(node.hiddenWhen && evaluate(node.hiddenWhen, values) === true)

    function renderChildren(
        schema: SchemaComponent[],
        item?: ItemTag,
        layout?: SchemaLayout,
    ): ReactNode {
        if (!item) {
            if (!schema.some(isVisible)) return null

            return <Schema schema={schema} layout={layout} />
        }

        const items = renderItems(schema, item, layout)
        if (!items.length) return null

        return item === 'li' ? items : grid(items, layout)
    }

    function renderItems(
        schema: SchemaComponent[],
        Item: ItemTag,
        layout?: SchemaLayout,
    ) {
        const keys = renderKeys(schema)
        return schema
            .map((component, index) => {
                const render = components.get(component.type) as
                    SchemaRenderer | undefined

                // The server may send a `type` that nothing registered.
                if (!render) {
                    throw new Error(
                        `Filament has no component for the schema type \`${component.type}\`. Register it with \`registerComponents()\`.`,
                    )
                }

                if (!isVisible(component)) {
                    return null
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
                        isVisible(child) &&
                        typeof child.props.slot === 'string'
                    ) {
                        const slot =
                            render.itemTag === 'div'
                                ? renderChildren([child], 'div')
                                : child.schema?.some(isVisible) && (
                                      <Schema schema={[child]} />
                                  )
                        if (slot) {
                            slots[child.props.slot] = slot
                        }
                    }
                }

                const content = render(
                    props,
                    renderChildren(
                        body,
                        render.itemTag,
                        component.schemaLayout,
                    ),
                    body,
                    component.key ?? '',
                    component.schemaLayout,
                    slots,
                )

                if (content == null || typeof content === 'boolean') {
                    return null
                }

                return (
                    <Item
                        key={keys[index]}
                        className="fi-sc-item"
                        data-span={component.columnSpan && ''}
                        style={
                            component.columnSpan &&
                            gridStyle(layout?.columns, component.columnSpan)
                        }
                    >
                        {content}
                    </Item>
                )
            })
            .filter((item) => item !== null)
    }

    return renderItems(schema, item, layout)
}
