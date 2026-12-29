import type { Reorder, ReorderDraft } from '@ui-sdk/core'
import { createParts, usePart, usePrimitive } from '@ui-sdk/react/primitive'
import { Toolbar } from '@ui-sdk/react/toolbar'
import {
    createContext,
    type HTMLAttributes,
    type ReactNode,
    type RefObject,
    useCallback,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type {
    ActionProps,
    BuilderFieldProps,
    BuilderItemProps,
    FormValue,
    MethodResponse,
    RepeaterFieldProps,
    RepeaterItemProps,
    SchemaComponent,
} from '../core/contract'
import { sameValue } from '../core/expression'
import { ownValue } from '../core/object'
import { lcfirstPreservingAcronyms } from '../core/string'
import { reorderList } from '../core/reorder-list'
import { ButtonScope } from './action'
import { blockData, blockPicker, BlockPreview } from './builder'
import { useComponentMethod, useField } from './component-methods'
import { getComponent } from './components'
import { DisabledFieldsetContext, useDisclosureReveal } from './disclosure'
import { FieldWrapper } from './field-wrapper'
import { withInputAttributes } from './input-attributes'
import { useFormContext } from './form'
import {
    failureMessage,
    hasValidationErrors,
    type MethodGuard,
} from './form-updates'
import { Icon } from './icon'
import { type OperationOptions, OperationScopeContext } from './operation-scope'
import { PanelIdContext } from './panel-id'
import { ReorderAnimation, reorderHandle } from './reorder-list'
import { RepeatableTable, RepeatableTableCells } from './repeatable-table'
import { gridStyle } from './grid'
import { Schema, useSchemaVisibility } from './schema'
import { componentProps } from './schema-values'
import { useTranslations } from './translations'

type FocusAfter = { deleted: string } | 'added'

interface RepeaterContextValue {
    componentKey: string
    builder?: BuilderFieldProps
    data?: ReturnType<typeof blockData>
    hiddenItems: string[]
    label: string
    name: string
    itemIdentity?: string
    live: RepeaterFieldProps['live']
    items: string[]
    disabled: boolean
    busy: boolean
    addable: boolean
    cloneable: boolean
    reorderable: boolean
    reorderableWithButtons: boolean
    draggable: boolean
    addBetween: boolean
    addBetweenActionLabel: string
    deleteActionLabel: string
    keepsItem: boolean
    reorderActionLabel: string
    collapsible: boolean
    isCollapsed: (item: string) => boolean
    setCollapsed: (item: string, collapsed: boolean) => void
    itemNumbers: boolean
    itemHeaders: boolean
    truncateItemLabel: boolean
    labelBetweenItems: string | null
    simple: boolean
    table: RepeaterFieldProps['table']
    reorder: Reorder
    reorderLifetime: string
    customDrop: RefObject<((items: string[]) => void) | null>
    run: (
        execute: () => Promise<MethodResponse>,
        component: string,
        focus?: FocusAfter,
        options?: OperationOptions,
    ) => Promise<MethodResponse>
    elements: Map<string, HTMLElement>
}

const RepeaterContext = createContext<RepeaterContextValue | null>(null)
const MovingContext = createContext<ReorderDraft | null>(null)
const { Item: SortableItem } = createParts(reorderList, {
    root: 'div',
    item: 'div',
})
const focusable =
    ':is(input:not([type="hidden"]), select, textarea, button, [tabindex]:not([tabindex="-1"])):not(.fi-fo-repeater-item-header *, .fi-fo-repeater-item-actions *, .fi-fo-builder-item-preview[inert] *)'

function hooks(builder: BuilderFieldProps | undefined, part: string) {
    return builder
        ? `fi-fo-repeater-${part} fi-fo-builder-${part}`
        : `fi-fo-repeater-${part}`
}

function control(
    slots: Record<string, ReactNode>,
    name: string,
    props: ActionProps,
) {
    return Object.hasOwn(slots, name) ? (
        slots[name]
    ) : (
        <Schema schema={[{ type: 'button', key: name, props }]} />
    )
}

// Collapsing stays in the browser: its buttons never call their server handler.
const local = async (change: () => void): Promise<MethodResponse> => {
    change()
    return { result: null }
}

/** Ordered collection fields, with their controls rendered by child schemas. */
export function RepeaterField({
    componentKey,
    builder,
    addActionLabel,
    addable,
    cloneable,
    reorderable,
    reorderableWithDragAndDrop,
    reorderableWithButtons,
    addBetween,
    addBetweenActionLabel,
    deleteActionLabel,
    reorderActionLabel,
    keepsItem = false,
    addActionAlignment,
    maxItems,
    collapsible,
    collapsed,
    itemNumbers,
    itemHeaders,
    truncateItemLabel,
    labelBetweenItems,
    compact,
    grid,
    simple,
    table,
    itemIdentity,
    className,
    schema,
    slots = {},
    ...props
}: RepeaterFieldProps & {
    componentKey: string
    builder?: BuilderFieldProps
    deleteActionLabel?: string
    reorderActionLabel?: string
    /** Whether deleting the last item leaves an empty one, as the field's server method does. */
    keepsItem?: boolean
    className?: string
    schema: SchemaComponent[]
    children?: ReactNode
    slots?: Record<string, ReactNode>
}) {
    const t = useTranslations()
    const group = builder ? 'builder' : 'repeater'
    const isVisible = useSchemaVisibility()
    const { name, label, helperText, disabled, live } = props
    const field = useField(props)
    const { write } = useComponentMethod(componentKey)
    const form = useFormContext()
    const { applyingChange } = form
    const outer = useContext(RepeaterContext)
    const inDisabledFieldset = useContext(DisabledFieldsetContext)
    const owner = useContext(OperationScopeContext)
    const [running, setRunning] = useState(false)
    const runningNow = useRef(false)
    const busy = running || (outer?.busy ?? false)
    const addButton = useRef<HTMLElement>(null)
    const [addTarget, setAddTarget] = useState<
        'missing' | 'disabled' | 'available'
    >('missing')
    useLayoutEffect(() => {
        const button = addButton.current
        setAddTarget(
            !button
                ? 'missing'
                : button.matches(':disabled')
                  ? 'disabled'
                  : 'available',
        )
    })
    const fieldset = useRef<HTMLFieldSetElement>(null)
    const elements = useRef(new Map<string, HTMLElement>()).current
    const focusAfter = useRef<{
        component: string
        target: FocusAfter
        from: Element
        options?: OperationOptions
    } | null>(null)
    const keys = Array.isArray(field.value)
        ? field.value.filter((item) => typeof item === 'string')
        : []
    const rowsToRender = builder
        ? schema.filter(
              (node) =>
                  isVisible(node) &&
                  componentProps(node, form.shownValues).visible !== false,
          )
        : schema
    const visible =
        builder &&
        new Set(
            rowsToRender.map((node) => (node.props as BuilderItemProps).item),
        )
    const items = visible ? keys.filter((item) => visible.has(item)) : keys
    const hiddenItems = visible ? keys.filter((item) => !visible.has(item)) : []
    const itemKeys = JSON.stringify(items)
    const reorderLifetime = JSON.stringify([
        owner.lifetime,
        items,
        hiddenItems,
        itemIdentity &&
            keys.map(
                (item) =>
                    form.values[`${name}.${item}.${itemIdentity}`] ?? null,
            ),
    ])
    const full = maxItems !== null && keys.length >= maxItems
    const canAdd = addable && !full && (!builder || builder.blocks.length > 0)
    const isDisabled = disabled || inDisabledFieldset
    const [collapsedItems, setCollapsedItems] = useState(
        () => new Set(collapsed ? keys : []),
    )
    const setCollapsed = useCallback(
        (item: string, value: boolean) =>
            setCollapsedItems((current) => {
                const next = new Set(current)
                if (value) next.add(item)
                else next.delete(item)
                return next
            }),
        [],
    )

    useLayoutEffect(() => {
        // An earlier request, such as a save that replaces the item keys,
        // may render before this repeater's own write gets its turn.
        const change = applyingChange(name)
        if (
            !focusAfter.current ||
            change?.component !== focusAfter.current.component
        ) {
            return
        }

        const { target, from, options } = focusAfter.current
        focusAfter.current = null
        if (options?.expectsItemChange && change.result === false) return
        const confirmation = options?.confirmation

        // Leave focus alone if the user moved on while the write was in flight.
        // Removing the focused action itself returns focus to the body.
        const { activeElement, body } = from.ownerDocument
        if (
            activeElement !== from &&
            activeElement !== confirmation?.trigger &&
            (from.isConnected || activeElement !== body)
        ) {
            return
        }

        const previous = Array.isArray(change.previous) ? change.previous : []
        if (target !== 'added') {
            const index = previous.indexOf(target.deleted)
            if (index === -1 || items.includes(target.deleted)) {
                return
            }

            const key = previous
                .slice(index + 1)
                .find((item) => typeof item === 'string' && elements.has(item))
            const next = typeof key === 'string' ? elements.get(key) : undefined
            // The item's own actions, not those of a repeater inside it.
            const action = next?.querySelector<HTMLElement>(
                ':is(:scope > td > .fi-fo-repeater-item-actions, :scope > .fi-fo-repeater-item-actions) :is(.fi-fo-repeater-item-handle, .fi-fo-repeater-item-action:not(.fi-fo-repeater-item-hidden-action))',
            )
            ;(action ?? addButton.current ?? fieldset.current)?.focus()
            return
        }

        const added = items.find((item) => !previous.includes(item))

        if (added === undefined) {
            return
        }

        const fields = elements
            .get(added)
            ?.querySelectorAll<HTMLElement>(focusable)
        for (const field of fields ?? []) {
            // A still-open confirmation owns focus until its exit finishes.
            if (confirmation && from.isConnected && activeElement === from) {
                if (
                    field.matches(':disabled') ||
                    !field.getClientRects().length
                )
                    continue
                confirmation.trigger = field
                break
            }
            field.focus()
            if (field.ownerDocument.activeElement === field) break
        }
    }, [itemKeys])

    const run = async (
        execute: () => Promise<MethodResponse>,
        component: string,
        focus?: FocusAfter,
        options?: OperationOptions,
    ) => {
        if (busy || runningNow.current)
            throw new Error(
                t(`filament-forms::components.${group}.messages.busy`),
            )
        runningNow.current = true
        setRunning(true)
        const from = fieldset.current?.ownerDocument.activeElement
        focusAfter.current =
            focus && from
                ? {
                      component,
                      target: focus,
                      from,
                      options,
                  }
                : null
        try {
            const response = await execute()
            const returned = response.state?.[name]
            const itemsChanged =
                returned !== undefined && !sameValue(returned, keys)

            if (
                options?.expectsItemChange &&
                !response.outcome &&
                !hasValidationErrors(response) &&
                (response.result === false || !itemsChanged)
            ) {
                throw new Error(
                    t(
                        `filament-forms::components.${group}.messages.unavailable`,
                    ),
                )
            }
            return response
        } finally {
            focusAfter.current = null
            runningNow.current = false
            setRunning(false)
        }
    }

    // A drop runs the reorder button's operation, or the repeater's own.
    const customDrop = useRef<((items: string[]) => void) | null>(null)
    const drop = (visibleOrder: string[]) => {
        const order = visibleOrder.concat(hiddenItems)
        if (customDrop.current) return customDrop.current(order)
        run(
            () =>
                write(
                    'reorder',
                    { items: order },
                    { edit: live ? undefined : { name, order } },
                ),
            componentKey,
            undefined,
            { expectsItemChange: true },
        ).catch((failure: unknown) =>
            form.reportFailure(failureMessage(failure, t)),
        )
    }
    const draggable =
        reorderable &&
        reorderableWithDragAndDrop &&
        !isDisabled &&
        items.length > 1
    const list = usePrimitive(reorderList, {
        value: items,
        grid: !table?.length && grid !== undefined,
        translate: t,
        labelFor: (item) =>
            t(`filament-forms::components.${group}.reordering.item`, {
                position: items.indexOf(item) + 1,
            }),
        onValueChange: drop,
    })
    const reorder = list.api
    useLayoutEffect(
        () => () => reorder.cancel(),
        [reorder, reorderLifetime, draggable],
    )

    const describedBy = [
        helperText && field.descriptionId,
        field.error && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')
    const rows = usePart(
        list,
        'root',
        {},
        {
            className: table?.length
                ? 'fi-fo-table-repeater'
                : `fi-sc ${hooks(builder, 'items')}`,
            ...(grid && !table?.length
                ? { 'data-columns': '', style: gridStyle({ columns: grid }) }
                : {}),
            children: ({
                order,
                moving,
            }: {
                order: string[]
                moving: ReorderDraft | null
            }) => {
                const position = new Map(order.map((item, at) => [item, at]))
                const at = (node: SchemaComponent) =>
                    position.get(
                        String((node.props as { item?: unknown }).item),
                    ) ?? 0
                const ordered = rowsToRender.toSorted(
                    (first, second) => at(first) - at(second),
                )
                const content = <Schema schema={ordered} unwrapped />
                return (
                    <MovingContext.Provider value={moving}>
                        {table?.length ? (
                            <RepeatableTable
                                label={label}
                                columns={table}
                                actions={!isDisabled}
                            >
                                {content}
                            </RepeatableTable>
                        ) : (
                            content
                        )}
                        <ReorderAnimation elements={elements} order={order} />
                    </MovingContext.Provider>
                )
            },
        },
        'div',
    )
    const collapseAll = (value: boolean) =>
        local(() => setCollapsedItems(new Set(value ? items : [])))

    return (
        <FieldWrapper
            {...props}
            slots={slots}
            field={field}
            group
            className={['fi-fo-repeater', builder && 'fi-fo-builder', className]
                .filter(Boolean)
                .join(' ')}
            rootProps={withInputAttributes(props.extraAttributes, {
                ref: fieldset,
                'aria-busy': running || undefined,
                tabIndex: -1,
                'data-collapsible': collapsible ? '' : undefined,
                'data-compact': compact ? '' : undefined,
                ...(addTarget !== 'available' &&
                    withInputAttributes(
                        addTarget === 'missing'
                            ? props.extraInputAttributes
                            : undefined,
                        {
                            ...(addTarget === 'missing' && { id: field.id }),
                            'aria-invalid': field.error ? true : undefined,
                            'aria-describedby': describedBy || undefined,
                        },
                    )),
            })}
        >
            {collapsible && items.length > 1 && (
                <div className={hooks(builder, 'actions')}>
                    {(['collapseAll', 'expandAll'] as const).map(
                        (operation) => (
                            <ButtonScope
                                key={operation}
                                value={{
                                    run: () =>
                                        collapseAll(
                                            operation === 'collapseAll',
                                        ),
                                }}
                            >
                                {control(slots, `${operation}Button`, {
                                    label:
                                        operation === 'collapseAll'
                                            ? t(
                                                  `filament-forms::components.${group}.actions.collapse_all.label`,
                                              )
                                            : t(
                                                  `filament-forms::components.${group}.actions.expand_all.label`,
                                              ),
                                    trigger: 'link',
                                    color: 'gray',
                                    action: {
                                        component: componentKey,
                                        method: 'action',
                                        repeaterOperation: operation,
                                        writing: false,
                                    },
                                })}
                            </ButtonScope>
                        ),
                    )}
                </div>
            )}
            <RepeaterContext.Provider
                value={{
                    componentKey,
                    builder,
                    data: builder?.blockPreviews
                        ? blockData(name, form.values)
                        : undefined,
                    hiddenItems,
                    label,
                    name,
                    itemIdentity,
                    live,
                    items,
                    disabled: isDisabled,
                    busy,
                    addable: canAdd,
                    cloneable: cloneable && !full,
                    reorderable,
                    reorderableWithButtons:
                        reorderable && reorderableWithButtons,
                    draggable,
                    addBetween,
                    addBetweenActionLabel,
                    deleteActionLabel:
                        deleteActionLabel ??
                        t(
                            `filament-forms::components.${group}.actions.delete.label`,
                        ),
                    keepsItem,
                    reorderActionLabel:
                        reorderActionLabel ??
                        t(
                            `filament-forms::components.${group}.actions.reorder.label`,
                        ),
                    collapsible,
                    isCollapsed: (item) =>
                        collapsible &&
                        (!builder || itemHeaders || items.length > 1) &&
                        collapsedItems.has(item),
                    setCollapsed,
                    itemNumbers,
                    itemHeaders,
                    truncateItemLabel,
                    labelBetweenItems,
                    simple,
                    table,
                    reorder,
                    reorderLifetime,
                    customDrop,
                    run,
                    elements,
                }}
            >
                {items.length > 0 ? (
                    <DisabledFieldsetContext.Provider
                        value={inDisabledFieldset || disabled}
                    >
                        {rows}
                    </DisabledFieldsetContext.Provider>
                ) : table?.length ? (
                    <div
                        className="fi-fo-table-repeater-empty-state"
                        role="status"
                    >
                        {t('filament-forms::components.repeater.empty')}
                    </div>
                ) : null}
            </RepeaterContext.Provider>
            {canAdd && slots.addButton !== null && (
                <div
                    className={hooks(builder, 'add')}
                    data-align={addActionAlignment}
                >
                    <ButtonScope
                        value={{
                            appendTo: componentKey,
                            picker: blockPicker(builder),
                            edit:
                                live || Object.hasOwn(slots, 'addButton')
                                    ? undefined
                                    : () => ({ name }),
                            componentKey: Object.hasOwn(slots, 'addButton')
                                ? `${componentKey}.@addButton.button`
                                : 'addButton',
                            disabled: isDisabled,
                            busy,
                            lifetime: owner.lifetime,
                            isCurrent: owner.isCurrent,
                            attributes: withInputAttributes(
                                props.extraInputAttributes,
                                {
                                    ref: (element) => {
                                        addButton.current = element
                                    },
                                    id: field.id,
                                    'aria-invalid': field.error
                                        ? true
                                        : undefined,
                                    'aria-describedby':
                                        describedBy || undefined,
                                },
                            ),
                            run: (execute, component, options) =>
                                run(execute, component, 'added', options),
                        }}
                    >
                        {control(slots, 'addButton', {
                            label:
                                addActionLabel ||
                                t(
                                    `filament-forms::components.${group}.actions.add.label`,
                                    { label: lcfirstPreservingAcronyms(label) },
                                ),
                            action: {
                                component: componentKey,
                                method: 'add',
                                repeaterOperation: 'add',
                                writing: true,
                            },
                        })}
                    </ButtonScope>
                </div>
            )}
        </FieldWrapper>
    )
}

function canClone(
    schema: SchemaComponent[],
    values: Record<string, FormValue>,
    panel?: string,
): boolean {
    return schema.every((component) => {
        if (component.hidden) return true
        const check = getComponent(component.type, panel)?.canCloneValue
        const { props } = component
        if (
            check &&
            'name' in props &&
            typeof props.name === 'string' &&
            !check(ownValue(values, props.name) ?? null)
        ) {
            return false
        }
        return !component.schema || canClone(component.schema, values, panel)
    })
}

interface ItemControl {
    name: string
    label: string
    icon: string
    edit?: () => ReturnType<
        NonNullable<Parameters<typeof ButtonScope>[0]['value']['edit']>
    >
    unavailable: boolean
    hidden?: boolean
    color?: string
    focus?: FocusAfter
    local?: () => void
    action: ActionProps['action']
}

/** An item's control schemas share its identity, ordered writes and focus lifecycle. */
export function RepeaterItem({
    item,
    itemKey,
    block,
    deletable = true,
    cloneable,
    label: itemLabel,
    schema,
    rootHeadingLevel,
    children,
    slots = {},
}: RepeaterItemProps & {
    itemKey?: string
    block?: BuilderItemProps
    schema: SchemaComponent[]
    rootHeadingLevel?: number
    children?: ReactNode
    slots?: Record<string, ReactNode>
}) {
    const t = useTranslations()
    const repeater = useContext(RepeaterContext)
    const panelId = useContext(PanelIdContext)
    const owner = useContext(OperationScopeContext)
    const form = useFormContext()
    const drop = useRef<((items: string[]) => void) | null>(null)
    const edit = useRef<((trigger: HTMLElement) => void) | null>(null)
    if (!repeater) throw new Error('A repeater item must be inside a repeater.')
    const {
        componentKey,
        builder,
        hiddenItems,
        label,
        name,
        itemIdentity,
        live,
        items,
        disabled,
        busy,
        addable,
        reorderableWithButtons,
        draggable,
        addBetween,
        addBetweenActionLabel,
        deleteActionLabel,
        keepsItem,
        reorderActionLabel,
        collapsible,
        isCollapsed,
        setCollapsed,
        itemNumbers,
        itemHeaders,
        truncateItemLabel,
        labelBetweenItems,
        simple,
        table,
        reorder,
        run,
        elements,
    } = repeater
    const moving = useContext(MovingContext)
    const index = items.indexOf(item)
    const group = builder ? 'builder' : 'repeater'
    const position = t(`filament-forms::components.${group}.item_position`, {
        position: index + 1,
        label: lcfirstPreservingAcronyms(label),
    })
    const identity = itemIdentity
        ? { identity: form.values[`${name}.${item}.${itemIdentity}`] ?? null }
        : {}
    const lifetime = JSON.stringify([owner.lifetime, item, identity])
    const isCurrent: MethodGuard = (values) =>
        (owner.isCurrent?.(values) ?? true) &&
        Array.isArray(values[name]) &&
        values[name].includes(item) &&
        (!itemIdentity ||
            sameValue(
                values[`${name}.${item}.${itemIdentity}`] ?? null,
                identity.identity ?? null,
            ))
    const collapsed = isCollapsed(item)
    const { panel, completeReveal } = useDisclosureReveal(
        useCallback(
            (content) => {
                if (!content.hidden) return false
                setCollapsed(item, false)
                return true
            },
            [item, setCollapsed],
        ),
    )
    useLayoutEffect(() => {
        if (!collapsed) completeReveal()
    }, [collapsed, completeReveal])

    const action = (
        method: 'clone' | 'delete' | 'add',
        methodArguments: Record<string, unknown>,
    ): ActionProps['action'] => ({
        component: componentKey,
        method,
        repeaterOperation: method === 'add' ? 'addBetween' : method,
        arguments: methodArguments,
        writing: true,
    })
    const order = (offset: number) => {
        const ordered = [...items]
        ordered.splice(index, 1)
        ordered.splice(index + offset, 0, item)
        return ordered.concat(hiddenItems)
    }
    const move = (offset: number): ActionProps['action'] => ({
        component: componentKey,
        method: 'reorder',
        repeaterOperation: offset < 0 ? 'moveUp' : 'moveDown',
        writing: true,
        get arguments() {
            return { items: order(offset) }
        },
    })
    const toggle = (value: boolean): ActionProps['action'] => ({
        component: componentKey,
        method: 'action',
        repeaterOperation: value ? 'collapse' : 'expand',
        writing: false,
    })
    // Keyboard users keep the move buttons when drag and drop replaces them.
    const moveButtons =
        reorderableWithButtons || (draggable && slots.reorderButton !== null)
    const startControls: ItemControl[] = moveButtons
        ? [
              {
                  name: 'moveUpButton',
                  label: t(
                      `filament-forms::components.${group}.actions.move_up.label`,
                  ),
                  icon: `forms::components.${group}.actions.move-up`,
                  edit: () => ({ name, order: order(-1) }),
                  unavailable: index <= 0,
                  hidden: !reorderableWithButtons,
                  action: move(-1),
              },
              {
                  name: 'moveDownButton',
                  label: t(
                      `filament-forms::components.${group}.actions.move_down.label`,
                  ),
                  icon: `forms::components.${group}.actions.move-down`,
                  edit: () => ({ name, order: order(1) }),
                  unavailable: index === items.length - 1,
                  hidden: !reorderableWithButtons,
                  action: move(1),
              },
          ]
        : []
    const endControls: ItemControl[] = [
        ...(repeater.cloneable && (cloneable ?? true)
            ? [
                  {
                      name: 'cloneButton',
                      label: t(
                          `filament-forms::components.${group}.actions.clone.label`,
                      ),
                      icon: `forms::components.${group}.actions.clone`,
                      edit: () => ({ name, copy: item }),
                      unavailable: !canClone(schema, form.values, panelId),
                      focus: 'added' as const,
                      action: action('clone', { item }),
                  },
              ]
            : []),
        ...(deletable
            ? [
                  {
                      name: 'deleteButton',
                      label: deleteActionLabel,
                      icon: `forms::components.${group}.actions.delete`,
                      color: 'danger',
                      edit: () => ({ name, remove: item, keepsItem }),
                      unavailable: false,
                      focus: { deleted: item },
                      action: action('delete', { item }),
                  },
              ]
            : []),
        ...(collapsible
            ? [
                  collapsed
                      ? {
                            name: 'expandButton',
                            label: t(
                                `filament-forms::components.${group}.actions.expand.label`,
                            ),
                            icon: `forms::components.${group}.actions.expand`,
                            unavailable: false,
                            local: () => setCollapsed(item, false),
                            action: toggle(false),
                        }
                      : {
                            name: 'collapseButton',
                            label: t(
                                `filament-forms::components.${group}.actions.collapse.label`,
                            ),
                            icon: `forms::components.${group}.actions.collapse`,
                            unavailable: false,
                            local: () => setCollapsed(item, true),
                            action: toggle(true),
                        },
              ]
            : []),
    ]
    const shown = (entry: ItemControl) =>
        !Object.hasOwn(slots, entry.name) || slots[entry.name]
    const renderControl = (entry: ItemControl) => (
        <ButtonScope
            key={entry.name}
            value={{
                toolbar: true,
                edit:
                    live || Object.hasOwn(slots, entry.name)
                        ? undefined
                        : entry.edit,
                className: [
                    'fi-fo-repeater-item-action',
                    entry.hidden && 'fi-fo-repeater-item-hidden-action',
                    builder &&
                        entry.local &&
                        'fi-fo-builder-item-header-collapsible-actions',
                    builder &&
                        entry.local &&
                        (collapsed
                            ? 'fi-fo-builder-item-header-expand-action'
                            : 'fi-fo-builder-item-header-collapse-action'),
                ]
                    .filter(Boolean)
                    .join(' '),
                defaultIcon: entry.icon,
                labelSuffix: position,
                disabled: entry.unavailable,
                busy: entry.local ? false : busy,
                // A custom move must skip the same hidden siblings as a drag.
                arguments:
                    hiddenItems.length &&
                    slots[entry.name] &&
                    entry.action?.method === 'reorder'
                        ? { ...identity, ...entry.action.arguments }
                        : identity,
                lifetime:
                    builder && entry.action?.method === 'reorder'
                        ? repeater.reorderLifetime
                        : lifetime,
                isCurrent,
                run: (execute, component, options) =>
                    entry.local
                        ? local(entry.local)
                        : run(execute, component, entry.focus, options),
            }}
        >
            {control(slots, entry.name, {
                label: entry.label,
                trigger: 'iconButton',
                outlined: true,
                color: entry.color ?? 'gray',
                tooltip: entry.label,
                action: entry.action,
            })}
        </ButtonScope>
    )
    const pickUp = () => {
        repeater.customDrop.current = slots.reorderButton
            ? (order) => drop.current?.(order)
            : null
    }
    const handleAttributes: HTMLAttributes<HTMLElement> = {
        title: t(`filament-forms::components.${group}.reordering.drag`),
        'aria-description': t(
            `filament-forms::components.${group}.reordering.instructions`,
        ),
        ...reorderHandle(reorder, moving, item, busy, pickUp),
    }
    const handle =
        draggable &&
        slots.reorderButton !== null &&
        (slots.reorderButton ? (
            <ButtonScope
                value={{
                    drop,
                    attributes: handleAttributes,
                    className: 'fi-fo-repeater-item-handle',
                    labelSuffix: position,
                    defaultIcon: `forms::components.${group}.actions.reorder`,
                    busy,
                    arguments: identity,
                    lifetime: repeater.reorderLifetime,
                    isCurrent,
                    run: (execute, component, options) =>
                        run(execute, component, undefined, options),
                }}
            >
                {slots.reorderButton}
            </ButtonScope>
        ) : (
            <button
                {...handleAttributes}
                type="button"
                className="fi-fo-repeater-item-handle"
                aria-label={`${reorderActionLabel} ${position}`}
                aria-disabled={busy || undefined}
                onClick={(event) => event.stopPropagation()}
            >
                <Icon alias={`forms::components.${group}.actions.reorder`} />
            </button>
        ))
    const editButton = builder?.blockPreviews &&
        !disabled &&
        slots.editButton && (
            <ButtonScope
                value={{
                    componentKey: `${itemKey}.@editButton.button`,
                    alternateTrigger: edit,
                    toolbar: itemHeaders,
                    className: 'fi-fo-repeater-item-action',
                    defaultIcon: 'forms::components.builder.actions.edit',
                    labelSuffix: position,
                    busy,
                    arguments: identity,
                    lifetime,
                    isCurrent,
                    run: (execute, component, options) =>
                        run(execute, component, undefined, options),
                }}
            >
                {slots.editButton}
            </ButtonScope>
        )
    const extra =
        !disabled &&
        Object.hasOwn(slots, 'extraItemActions') &&
        slots.extraItemActions
    const start = !disabled && (handle || startControls.some(shown)) && (
        <div className={hooks(builder, 'item-header-start-actions')}>
            {handle}
            {startControls.map(renderControl)}
        </div>
    )
    const end = (extra ||
        editButton ||
        (!disabled && endControls.some(shown)) ||
        (disabled && collapsible)) && (
        <div className={hooks(builder, 'item-header-end-actions')}>
            {extra && (
                <OperationScopeContext.Provider
                    value={{
                        disabled,
                        busy,
                        arguments: identity,
                        lifetime,
                        isCurrent,
                    }}
                >
                    {extra}
                </OperationScopeContext.Provider>
            )}
            {editButton}
            {endControls
                .filter((entry) => !disabled || entry.local)
                .map(renderControl)}
        </div>
    )
    // One toolbar per item gives its actions a single tab stop.
    const toolbar = (
        className: string,
        children: ReactNode,
        props: HTMLAttributes<HTMLDivElement> = {},
    ) =>
        start || end ? (
            <Toolbar
                {...props}
                className={`${className} fi-fo-repeater-item-actions`}
                aria-label={t(
                    `filament-forms::components.${group}.item_actions`,
                    { position },
                )}
            >
                {children}
            </Toolbar>
        ) : (
            <div {...props} className={className}>
                {children}
            </div>
        )

    const register = (element: HTMLElement | null) => {
        if (element) {
            elements.set(item, element)

            return () => {
                elements.delete(item)
            }
        }
    }
    const last = items[index + 1] === undefined
    const insert = !disabled &&
        addable &&
        addBetween &&
        !last &&
        slots.addBetweenButton !== null && (
            <div className={hooks(builder, 'add-between-items-ctn')}>
                <div
                    className={[
                        hooks(builder, 'add-between-items'),
                        builder && 'fi-fo-builder-block-picker-ctn',
                    ]
                        .filter(Boolean)
                        .join(' ')}
                >
                    <ButtonScope
                        value={{
                            busy,
                            picker: blockPicker(builder),
                            arguments: identity,
                            edit:
                                live || Object.hasOwn(slots, 'addBetweenButton')
                                    ? undefined
                                    : () => ({ name, after: item }),
                            lifetime,
                            isCurrent,
                            labelSuffix: t(
                                `filament-forms::components.${group}.between_items`,
                                {
                                    first: index + 1,
                                    second: index + 2,
                                    label: lcfirstPreservingAcronyms(label),
                                },
                            ),
                            run: (execute, component, options) =>
                                run(execute, component, 'added', options),
                        }}
                    >
                        {control(slots, 'addBetweenButton', {
                            label: addBetweenActionLabel,
                            action: action('add', { after: item }),
                        })}
                    </ButtonScope>
                </div>
            </div>
        )
    const between =
        insert ||
        (!last && labelBetweenItems && (
            <div className={hooks(builder, 'label-between-items-ctn')}>
                <div
                    className={hooks(
                        builder,
                        'label-between-items-divider-before',
                    )}
                />
                <span className={hooks(builder, 'label-between-items')}>
                    {labelBetweenItems}
                </span>
                <div
                    className={hooks(
                        builder,
                        'label-between-items-divider-after',
                    )}
                />
            </div>
        ))
    const preview =
        builder?.blockPreviews &&
        block?.preview &&
        !schema.some((node) => node.type === 'lazy-loading') &&
        !Object.keys(form.errors).some((path) =>
            path.startsWith(`${name}.${item}.data.`),
        )
    const content = (
        <OperationScopeContext.Provider
            value={{ disabled, busy, arguments: identity, lifetime, isCurrent }}
        >
            {table?.length ? (
                <RepeatableTableCells
                    schema={schema}
                    rootHeadingLevel={rootHeadingLevel}
                />
            ) : preview && block?.preview && builder ? (
                <BlockPreview
                    preview={block.preview}
                    rootHeadingLevel={rootHeadingLevel}
                    data={repeater.data?.get(item)}
                    interactive={builder.interactiveBlockPreviews}
                    label={`${t('filament-forms::components.builder.actions.edit.label')} ${position}`}
                    edit={
                        editButton && !busy
                            ? (trigger) => edit.current?.(trigger)
                            : undefined
                    }
                />
            ) : (
                children
            )}
        </OperationScopeContext.Provider>
    )

    if (table?.length) {
        return (
            <>
                <SortableItem
                    render={<tr />}
                    value={item}
                    ref={register}
                    className="fi-fo-table-repeater-row"
                >
                    {content}
                    {!disabled && (
                        <td className="fi-repeatable-table-actions">
                            {(start || end) &&
                                toolbar('fi-fo-repeater-item-row-actions', [
                                    start,
                                    end,
                                ])}
                        </td>
                    )}
                </SortableItem>
                {between && (
                    <tr>
                        <td colSpan={table.length + 1}>{between}</td>
                    </tr>
                )}
            </>
        )
    }

    const heading =
        itemLabel && (!builder || builder.blockLabels)
            ? itemNumbers
                ? `${itemLabel} ${index + 1}`
                : itemLabel
            : null
    const header =
        !simple &&
        itemHeaders &&
        (start || end || heading || block?.icon || collapsible) &&
        toolbar(
            hooks(builder, 'item-header'),
            <>
                {start}
                {block?.icon && (
                    <Icon
                        name={block.icon}
                        className="fi-fo-builder-item-header-icon"
                    />
                )}
                {heading && (
                    <h4
                        className={hooks(builder, 'item-header-label')}
                        data-truncated={truncateItemLabel || undefined}
                    >
                        {heading}
                    </h4>
                )}
                {end}
            </>,
            {
                onClick: collapsible
                    ? (event) => {
                          if (
                              !(event.target as Element).closest(
                                  'button, a, input, select, textarea',
                              )
                          )
                              setCollapsed(item, !collapsed)
                      }
                    : undefined,
            },
        )

    return (
        <>
            <SortableItem
                ref={register}
                value={item}
                className={[
                    hooks(builder, 'item'),
                    builder && header && 'fi-fo-builder-item-has-header',
                ]
                    .filter(Boolean)
                    .join(' ')}
                data-simple={simple || undefined}
                data-has-header={header ? '' : undefined}
                data-collapsed={collapsed || undefined}
            >
                {header}
                {!itemHeaders && editButton && <div hidden>{editButton}</div>}
                <div
                    ref={panel}
                    className={[
                        hooks(builder, 'item-content'),
                        preview && 'fi-fo-builder-item-content-has-preview',
                    ]
                        .filter(Boolean)
                        .join(' ')}
                    hidden={collapsed}
                >
                    {content}
                </div>
                {simple &&
                    (start || end) &&
                    toolbar('fi-fo-repeater-item-row-actions', [start, end])}
            </SortableItem>
            {between}
        </>
    )
}
