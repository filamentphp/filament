import { type CSSProperties, type ReactNode, useContext } from 'react'

import type {
    ColumnSpan,
    FormValue,
    ModalSurfaceDefinition,
    SchemaComponent,
    SchemaComponentProps,
    SchemaLayout,
} from '../core/contract'
import { evaluate } from '../core/expression'
import { Action } from './action'
import { ActionGroup } from './action-group'
import {
    type ComponentRenderer,
    components,
    registerBuiltIns,
} from './components'
import { Form, FormContext } from './form'
import { FormTargets, FormTargetsContext } from './form-targets'
import { RepeaterField, RepeaterItem } from './repeater'
import { componentProps, renderKeys } from './schema-values'
import { Section } from './section'
import { convertSelectValue, SelectField } from './select'
import { Text } from './text'
import { convertTextInputValue, TextInputField } from './text-input'
import { UnorderedList } from './unordered-list'
import { SurfaceOwner } from './use-surface'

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
    'unordered-list': Object.assign(
        (
            props: SchemaComponentProps['unordered-list'],
            _children: ReactNode,
            schema: SchemaComponent[],
            _key: string,
            layout?: SchemaLayout,
        ) => <UnorderedList {...props} schema={schema} layout={layout} />,
        { hideWhenEmpty: true },
    ),
    button: (
        props: SchemaComponentProps['button'],
        _children,
        _schema,
        key,
    ) => <Action {...props} componentKey={key} />,
    'action-group': Object.assign(
        (props: SchemaComponentProps['action-group'], children: ReactNode) => (
            <ActionGroup {...props}>{children}</ActionGroup>
        ),
        { hideWhenEmpty: true },
    ),
    form: Object.assign(
        ((props, _children, schema, key, layout, _slots, surfaces) => (
            <Form
                {...props}
                componentKey={key}
                schema={schema}
                layout={layout}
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
    repeater: Object.assign(
        ((props, children, _schema, key, _layout, slots) => (
            <RepeaterField {...props} componentKey={key} slots={slots}>
                {children}
            </RepeaterField>
        )) satisfies ComponentRenderer<SchemaComponentProps['repeater']>,
        { preserveEmptySlots: true },
    ),
    'repeater-item': Object.assign(
        ((props, children, _schema, _key, _layout, slots) => (
            <RepeaterItem {...props} slots={slots}>
                {children}
            </RepeaterItem>
        )) satisfies ComponentRenderer<SchemaComponentProps['repeater-item']>,
        { preserveEmptySlots: true },
    ),
})

const noValues: Record<string, FormValue> = {}
const noSurfaces: Record<string, ModalSurfaceDefinition> = {}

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
    list,
    className,
}: {
    schema: SchemaComponent[]
    layout?: SchemaLayout
    list?: 'ul' | 'ol'
    className?: string
}) {
    const values = useContext(FormContext)?.shownValues ?? noValues
    const targets = useContext(FormTargetsContext)
    const keys = renderKeys(schema)
    const Root = list ?? 'div'
    const Item = list ? 'li' : 'div'

    function isVisible(
        node: SchemaComponent,
    ): node is Exclude<SchemaComponent, { hidden: true }> {
        if (
            node.hidden ||
            (node.hiddenWhen && evaluate(node.hiddenWhen, values) === true)
        ) {
            return false
        }

        if (!components.get(node.type)?.hideWhenEmpty) {
            return true
        }

        return (
            node.schema?.some(
                (child) => child.type !== 'slot' && isVisible(child),
            ) ?? false
        )
    }

    const items = schema.map((component, index) => {
        const render = components.get(component.type) as
            ComponentRenderer<unknown> | undefined

        // The server may send a `type` that nothing registered.
        if (!render) {
            throw new Error(
                `Filament has no component for the schema type \`${component.type}\`. Register it with \`registerComponents()\`.`,
            )
        }

        if (!isVisible(component) || (list && component.type === 'slot')) {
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
            } else if (!child.hidden && typeof child.props.slot === 'string') {
                if (isVisible(child) && child.schema?.some(isVisible)) {
                    slots[child.props.slot] = <Schema schema={[child]} />
                } else if (render.preserveEmptySlots) {
                    slots[child.props.slot] = null
                }
            }
        }

        const content = render(
            props,
            (render.hideWhenEmpty || body.some(isVisible)) && (
                <Schema schema={body} layout={component.schemaLayout} />
            ),
            body,
            component.key ?? '',
            component.schemaLayout,
            slots,
            component.surfaces,
        )

        if (list && (content == null || typeof content === 'boolean')) {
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
                {render.ownsSurfaces ? (
                    content
                ) : (
                    <SurfaceOwner
                        componentKey={component.key ?? ''}
                        definitions={component.surfaces ?? noSurfaces}
                    >
                        {content}
                    </SurfaceOwner>
                )}
            </Item>
        )
    })

    if (list && !items.some(Boolean)) {
        return null
    }

    const body = (
        <Root
            className={`fi-sc${className ? ` ${className}` : ''}`}
            data-gap={layout?.gap}
            data-columns={layout?.columns && ''}
            style={layout?.columns && gridStyle(layout.columns)}
        >
            {items}
        </Root>
    )
    return targets ? body : <FormTargets>{body}</FormTargets>
}
