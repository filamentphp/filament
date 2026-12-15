import {
    createRef,
    type CSSProperties,
    Fragment,
    type ReactNode,
    useContext,
    useMemo,
} from 'react'

import type {
    ColumnSpan,
    ExtraAttributes,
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
import { FileUpload } from './file-upload'
import { Form, FormContext } from './form'
import { FooterAction } from './footer-action'
import { FormTargets, FormTargetsContext } from './form-targets'
import { withInputAttributes } from './input-attributes'
import { RepeatableEntry } from './infolists/repeatable-entry'
import { TextEntry } from './infolists/text-entry'
import { OperationScopeContext } from './operation-scope'
import { RepeatableItem } from './repeatable-table'
import { RepeaterField, RepeaterItem } from './repeater'
import { componentProps, renderKeys } from './schema-values'
import { Section } from './section'
import { convertSelectValue, SelectField } from './select'
import { Text } from './text'
import { convertTextInputValue, TextInputField } from './text-input'
import { UnorderedList } from './unordered-list'
import { canDuplicateFiles } from './upload-queue'
import { type SurfaceAnchor, SurfaceOwner, SurfaceTrigger } from './use-surface'

registerBuiltIns({
    slot: Object.assign(
        (_props: SchemaComponentProps['slot'], children: ReactNode) => children,
        { layoutOnly: true },
    ),
    section: Object.assign(
        ((props, children, _schema, key, _layout, slots) => (
            <Section
                {...props}
                componentKey={key}
                header={slots.header}
                footer={slots.footer}
            >
                {children}
            </Section>
        )) satisfies ComponentRenderer<SchemaComponentProps['section']>,
        { layoutOnly: true },
    ),
    text: (props: SchemaComponentProps['text']) => <Text {...props} />,
    'footer-action': (props: SchemaComponentProps['footer-action']) => (
        <FooterAction {...props} />
    ),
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
        { hideWhenEmpty: true, layoutOnly: true },
    ),
    button: Object.assign(
        ((props, _children, _schema, key, _layout, _slots, surfaces) => (
            <Action
                {...props}
                componentKey={key}
                surfaceKey={
                    props.surface ? surfaces?.[props.surface]?.key : undefined
                }
            />
        )) satisfies ComponentRenderer<SchemaComponentProps['button']>,
        {
            isRegistration: (props: SchemaComponentProps['button']) =>
                props.hiddenTrigger === true,
        },
    ),
    'action-group': Object.assign(
        (props: SchemaComponentProps['action-group'], children: ReactNode) => (
            <ActionGroup {...props}>{children}</ActionGroup>
        ),
        { hideWhenEmpty: true, layoutOnly: true },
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
        { ownsSurfaces: true, ownsSlots: true },
    ),
    'text-input': Object.assign(
        ((props, _children, _schema, _key, _layout, slots) => (
            <TextInputField {...props} slots={slots} />
        )) satisfies ComponentRenderer<SchemaComponentProps['text-input']>,
        { convertValue: convertTextInputValue },
    ),
    'file-upload': Object.assign(
        ((props, _children, _schema, key, _layout, slots) => (
            <FileUpload {...props} componentKey={key} slots={slots} />
        )) satisfies ComponentRenderer<SchemaComponentProps['file-upload']>,
        { canDuplicateValue: canDuplicateFiles },
    ),
    select: Object.assign(
        ((props, _children, _schema, key, _layout, slots) => (
            <SelectField {...props} componentKey={key} slots={slots} />
        )) satisfies ComponentRenderer<SchemaComponentProps['select']>,
        { convertValue: convertSelectValue },
    ),
    'collection-item': (_props, children) => children,
    repeater: Object.assign(
        ((props, children, schema, key, _layout, slots) => (
            <RepeaterField
                {...props}
                componentKey={key}
                schema={schema}
                slots={slots}
            >
                {children}
            </RepeaterField>
        )) satisfies ComponentRenderer<SchemaComponentProps['repeater']>,
        { preserveEmptySlots: true },
    ),
    'repeater-item': Object.assign(
        ((props, children, schema, _key, _layout, slots) => (
            <RepeaterItem {...props} schema={schema} slots={slots}>
                {children}
            </RepeaterItem>
        )) satisfies ComponentRenderer<SchemaComponentProps['repeater-item']>,
        { preserveEmptySlots: true },
    ),
})

const noValues: Record<string, FormValue> = {}
const noSurfaces: Record<string, ModalSurfaceDefinition> = {}

type Node = Exclude<SchemaComponent, { hidden: true }>

// Only mark the new body and slot arrays we pass to layout renderers. A nested
// `Schema` can then skip the scan without caching any application-owned schema.
const separatedLayouts = new WeakMap<
    SchemaComponent[],
    Map<Node, SurfaceAnchor>
>()

// A registration must survive its last visible sibling leaving a menu, list or
// disclosure. Keep it in the nearest state scope, outside the layout it opens from.
function prepareSchema(schema: SchemaComponent[]) {
    const inherited = separatedLayouts.get(schema)
    const anchors = inherited ?? new Map<Node, SurfaceAnchor>()
    const registrations: {
        node: Node
        parents: Node[]
        render?: ComponentRenderer<unknown>
        anchor?: SurfaceAnchor
    }[] = []
    const parents: Node[] = []
    function separate(nodes: SchemaComponent[]): SchemaComponent[] {
        let remaining: SchemaComponent[] | undefined
        for (const [index, node] of nodes.entries()) {
            if (node.hidden) continue
            const render = components.get(node.type) as
                ComponentRenderer<unknown> | undefined
            if (render?.isRegistration?.(node.props)) {
                registrations.push({ node, parents: [...parents], render })
                remaining ??= nodes.slice()
                remaining[index] = {
                    type: node.type,
                    key: node.key,
                    hidden: true,
                    props: {},
                }
            } else if (render?.isRegistration && node.key && node.surfaces) {
                const anchor: SurfaceAnchor = createRef()
                anchors.set(node, anchor)
                registrations.push({ node, parents: [...parents], anchor })
            } else if (render?.layoutOnly && node.schema) {
                parents.push(node)
                const children = separate(node.schema)
                parents.pop()
                if (children === node.schema) continue
                remaining ??= nodes.slice()
                remaining[index] = { ...node, schema: children }
            }
        }
        return remaining ?? nodes
    }
    const visible = inherited ? schema : separate(schema)
    const keys = renderKeys(visible)
    const items = visible.map((component, index) => {
        const body: SchemaComponent[] = []
        const slots: { name: string; schema: [Node] }[] = []
        if (!component.hidden) {
            for (const child of component.schema ?? []) {
                if (
                    child.type !== 'slot' ||
                    components.get(component.type)?.ownsSlots
                )
                    body.push(child)
                else if (!child.hidden && typeof child.props.slot === 'string')
                    slots.push({ name: child.props.slot, schema: [child] })
            }
            if (components.get(component.type)?.layoutOnly) {
                separatedLayouts.set(body, anchors)
                for (const slot of slots)
                    separatedLayouts.set(slot.schema, anchors)
            }
        }
        return {
            component,
            key: keys[index],
            body,
            slots,
            anchor: component.hidden ? undefined : anchors.get(component),
        }
    })
    return { items, registrations }
}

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

    return function isVisible(node: SchemaComponent): node is Node {
        if (
            node.hidden ||
            (node.hiddenWhen && evaluate(node.hiddenWhen, values) === true)
        )
            return false
        if (!components.get(node.type)?.hideWhenEmpty) return true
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
    attributes,
    unwrapped,
}: {
    schema: SchemaComponent[]
    layout?: SchemaLayout
    list?: 'ul' | 'ol'
    className?: string
    /** A component's `extraAttributes`, for the schema's root element. */
    attributes?: ExtraAttributes
    /** Render directly into a parent that owns the layout, such as a table body. */
    unwrapped?: boolean
}) {
    const values = useContext(FormContext)?.shownValues ?? noValues
    const isVisible = useSchemaVisibility()
    const targets = useContext(FormTargetsContext)
    const scope = useContext(OperationScopeContext)
    const Root = list ?? 'div'
    const Item = list ? 'li' : 'div'

    const { items, registrations } = useMemo(
        () => prepareSchema(schema),
        [schema],
    )
    const rendered = items.map(
        ({ component, key, body, slots: namedSlots, anchor }) => {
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

            const slots: Record<string, ReactNode> = Object.create(null)
            for (const { name, schema } of namedSlots) {
                const [child] = schema
                if (isVisible(child) && child.schema?.some(isVisible)) {
                    slots[name] = <Schema schema={schema} />
                } else if (render.preserveEmptySlots) {
                    slots[name] = null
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

            const owned = anchor ? (
                <SurfaceTrigger componentKey={component.key!} anchor={anchor}>
                    {content}
                </SurfaceTrigger>
            ) : render.ownsSurfaces ? (
                content
            ) : (
                <SurfaceOwner
                    key={key}
                    componentKey={component.key ?? ''}
                    definitions={component.surfaces ?? noSurfaces}
                >
                    {content}
                </SurfaceOwner>
            )
            if (unwrapped) {
                return <Fragment key={key}>{owned}</Fragment>
            }

            return (
                <Item
                    key={key}
                    className="fi-sc-item"
                    data-span={component.columnSpan && ''}
                    style={
                        component.columnSpan &&
                        gridStyle(layout?.columns, component.columnSpan)
                    }
                >
                    {owned}
                </Item>
            )
        },
    )

    const body = (
        <>
            {registrations.map(({ node, parents, render, anchor }) => {
                if (
                    !isVisible(node) ||
                    parents.some(
                        (parent) =>
                            parent.hiddenWhen &&
                            evaluate(parent.hiddenWhen, values) === true,
                    )
                )
                    return null
                const disabled =
                    scope.disabled ||
                    parents.some((parent) =>
                        parent.expressions?.disabled
                            ? evaluate(parent.expressions.disabled, values) ===
                              true
                            : 'disabled' in parent.props &&
                              parent.props.disabled === true,
                    )
                return (
                    <OperationScopeContext.Provider
                        key={node.key}
                        value={disabled ? { ...scope, disabled } : scope}
                    >
                        <SurfaceOwner
                            componentKey={node.key ?? ''}
                            definitions={node.surfaces ?? noSurfaces}
                            anchor={anchor}
                        >
                            {render?.(
                                componentProps(node, values),
                                null,
                                [],
                                node.key ?? '',
                                undefined,
                                {},
                                node.surfaces,
                            )}
                        </SurfaceOwner>
                    </OperationScopeContext.Provider>
                )
            })}
            {unwrapped
                ? rendered
                : rendered.some(Boolean) && (
                      <Root
                          {...withInputAttributes(attributes, {
                              className: `fi-sc${className ? ` ${className}` : ''}`,
                              'data-gap': layout?.gap,
                              'data-columns': layout?.columns && '',
                              style:
                                  layout?.columns && gridStyle(layout.columns),
                          })}
                      >
                          {rendered}
                      </Root>
                  )}
        </>
    )
    return targets ? body : <FormTargets>{body}</FormTargets>
}
