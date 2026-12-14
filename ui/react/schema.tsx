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
import { RepeatableEntry } from './infolists/repeatable-entry'
import { TextEntry } from './infolists/text-entry'
import { RepeatableItem } from './repeatable-table'
import { RepeaterField, RepeaterItem } from './repeater'
import { componentProps, renderKeys } from './schema-values'
import { Section } from './section'
import { convertSelectValue, SelectField } from './select'
import { Text } from './text'
import { convertTextInputValue, TextInputField } from './text-input'
import { UnorderedList } from './unordered-list'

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
    'repeatable-entry': (
        props: SchemaComponentProps['repeatable-entry'],
        _children,
        schema,
        _key,
        layout,
        slots,
    ) => (
        <RepeatableEntry
            {...props}
            schema={schema}
            layout={layout}
            slots={slots}
        />
    ),
    'repeatable-item': Object.assign(
        (
            _props: SchemaComponentProps['repeatable-item'],
            children: ReactNode,
            schema: SchemaComponent[],
        ) => <RepeatableItem schema={schema}>{children}</RepeatableItem>,
        { hideWhenEmpty: true },
    ),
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
    'collection-item': (_props, children) => children,
    repeater: (
        props: SchemaComponentProps['repeater'],
        children,
        schema,
        key,
    ) => (
        <RepeaterField {...props} componentKey={key} schema={schema}>
            {children}
        </RepeaterField>
    ),
    'repeater-item': (
        props: SchemaComponentProps['repeater-item'],
        children,
        schema,
    ) => (
        <RepeaterItem {...props} schema={schema}>
            {children}
        </RepeaterItem>
    ),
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

/** Applies the same visibility rules to raw schema rows and ordinary components. */
export function useSchemaVisibility() {
    const values = useContext(FormContext)?.shownValues ?? noValues

    return function isVisible(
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
    unwrapped,
}: {
    schema: SchemaComponent[]
    layout?: SchemaLayout
    list?: 'ul' | 'ol'
    className?: string
    /** Render directly into a parent that owns the layout, such as a table body. */
    unwrapped?: boolean
}) {
    const values = useContext(FormContext)?.shownValues ?? noValues
    const isVisible = useSchemaVisibility()
    const keys = renderKeys(schema)
    const Root = list ?? 'div'
    const Item = list ? 'li' : 'div'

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
            } else if (
                isVisible(child) &&
                typeof child.props.slot === 'string' &&
                child.schema?.some(isVisible)
            ) {
                slots[child.props.slot] = <Schema schema={[child]} />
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
        )

        if (list && (content == null || typeof content === 'boolean')) {
            return null
        }

        if (unwrapped) {
            return <Fragment key={keys[index]}>{content}</Fragment>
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

    if (unwrapped) {
        return items
    }

    if (list && !items.some(Boolean)) {
        return null
    }

    return (
        <Root
            className={`fi-sc${className ? ` ${className}` : ''}`}
            data-gap={layout?.gap}
            data-columns={layout?.columns && ''}
            style={layout?.columns && gridStyle(layout.columns)}
        >
            {items}
        </Root>
    )
}
