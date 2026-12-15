import { Toolbar } from '@ui-sdk/react/toolbar'
import {
    createContext,
    type ReactNode,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type {
    ActionProps,
    FormValue,
    MethodResponse,
    RepeaterFieldProps,
    RepeaterItemProps,
    SchemaComponent,
} from '../core/contract'
import { sameValue } from '../core/expression'
import { ownValue } from '../core/object'
import { lcfirstPreservingAcronyms } from '../core/string'
import { ButtonScope } from './action'
import { useField } from './component-methods'
import { components } from './components'
import { DisabledFieldsetContext } from './disclosure'
import { FieldWrapper, fieldWrapperSettings } from './field-wrapper'
import { withInputAttributes } from './input-attributes'
import { useFormContext } from './form'
import type { MethodGuard } from './form-updates'
import { type OperationOptions, OperationScopeContext } from './operation-scope'
import { RepeatableTable, RepeatableTableCells } from './repeatable-table'
import { Schema } from './schema'

type FocusAfter = { deleted: string } | 'added'

interface RepeaterContextValue {
    componentKey: string
    label: string
    name: string
    itemIdentity?: string
    live: RepeaterFieldProps['live']
    items: string[]
    disabled: boolean
    busy: boolean
    addable: boolean
    reorderable: boolean
    addBetween: boolean
    addBetweenActionLabel: string
    simple: boolean
    table: RepeaterFieldProps['table']
    run: (
        execute: () => Promise<MethodResponse>,
        component: string,
        focus?: FocusAfter,
        options?: OperationOptions,
    ) => Promise<MethodResponse>
    elements: Map<string, HTMLElement>
}

const RepeaterContext = createContext<RepeaterContextValue | null>(null)
const focusable =
    ':is(input:not([type="hidden"]), select, textarea, button, [tabindex]:not([tabindex="-1"])):not(.fi-fo-repeater-item-actions *)'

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

/** Ordered collection fields, with their controls rendered by child schemas. */
export function RepeaterField({
    componentKey,
    name,
    label,
    helperText,
    required,
    disabled,
    live,
    addActionLabel,
    addable,
    reorderable,
    addBetween,
    addBetweenActionLabel,
    addActionAlignment,
    simple,
    table,
    itemIdentity,
    schema,
    children,
    slots = {},
    ...props
}: RepeaterFieldProps & {
    componentKey: string
    schema: SchemaComponent[]
    children?: ReactNode
    slots?: Record<string, ReactNode>
}) {
    const field = useField({ name, live })
    const { applyingChange } = useFormContext()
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
    const items = Array.isArray(field.value)
        ? field.value.filter((item) => typeof item === 'string')
        : []
    const itemKeys = JSON.stringify(items)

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

            const key = previous[index + 1]
            const next = typeof key === 'string' ? elements.get(key) : undefined
            // The item's own actions, not those of a repeater inside it.
            const action = next?.querySelector<HTMLElement>(
                ':scope > .fi-fo-repeater-item-actions .fi-fo-repeater-item-action, :scope > td > .fi-fo-repeater-item-actions .fi-fo-repeater-item-action',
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
            throw new Error('Wait for the current change to finish.')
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
                returned !== undefined && !sameValue(returned, items)

            if (
                options?.expectsItemChange &&
                (response.result === false || !itemsChanged)
            ) {
                throw new Error(
                    'This change could not be applied. It may no longer be available.',
                )
            }
            return response
        } finally {
            focusAfter.current = null
            runningNow.current = false
            setRunning(false)
        }
    }
    const describedBy = [
        helperText && field.descriptionId,
        field.error && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')

    return (
        <FieldWrapper
            {...fieldWrapperSettings(props, slots)}
            name={name}
            label={label}
            helperText={helperText}
            required={required}
            disabled={disabled}
            field={field}
            group
            className="fi-fo-repeater"
            rootProps={{
                ...withInputAttributes(props.extraAttributes, {}),
                ref: fieldset,
                'aria-busy': running || undefined,
                tabIndex: -1,
                ...(addTarget !== 'available' && {
                    id: addTarget === 'missing' ? field.id : undefined,
                    'aria-invalid': field.error ? true : undefined,
                    'aria-describedby': describedBy || undefined,
                }),
            }}
        >
            <RepeaterContext.Provider
                value={{
                    componentKey,
                    label,
                    name,
                    itemIdentity,
                    live,
                    items,
                    disabled: disabled || inDisabledFieldset,
                    busy,
                    addable,
                    reorderable,
                    addBetween,
                    addBetweenActionLabel,
                    simple,
                    table,
                    run,
                    elements,
                }}
            >
                {items.length > 0 && (
                    <DisabledFieldsetContext.Provider
                        value={inDisabledFieldset || disabled}
                    >
                        {table?.length ? (
                            <RepeatableTable
                                label={label}
                                columns={table}
                                actions={!disabled && !inDisabledFieldset}
                            >
                                <Schema schema={schema} unwrapped />
                            </RepeatableTable>
                        ) : (
                            <div className="fi-fo-repeater-items">
                                {children}
                            </div>
                        )}
                    </DisabledFieldsetContext.Provider>
                )}
            </RepeaterContext.Provider>
            {addable && slots.addButton !== null && (
                <div
                    className="fi-fo-repeater-add"
                    data-align={addActionAlignment}
                >
                    <ButtonScope
                        value={{
                            appendTo: componentKey,
                            edit:
                                live || Object.hasOwn(slots, 'addButton')
                                    ? undefined
                                    : () => ({ name }),
                            componentKey: Object.hasOwn(slots, 'addButton')
                                ? `${componentKey}.@addButton.button`
                                : 'addButton',
                            disabled: disabled || inDisabledFieldset,
                            busy,
                            lifetime: owner.lifetime,
                            isCurrent: owner.isCurrent,
                            attributes: {
                                ref: (element) => {
                                    addButton.current = element
                                },
                                id: field.id,
                                'aria-invalid': field.error ? true : undefined,
                                'aria-describedby': describedBy || undefined,
                            },
                            run: (execute, component, options) =>
                                run(execute, component, 'added', options),
                        }}
                    >
                        {control(slots, 'addButton', {
                            label:
                                addActionLabel ||
                                `Add to ${lcfirstPreservingAcronyms(label)}`,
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

function canDuplicate(
    schema: SchemaComponent[],
    values: Record<string, FormValue>,
): boolean {
    return schema.every((component) => {
        if (component.hidden) return true
        const check = components.get(component.type)?.canDuplicateValue
        const { props } = component
        if (
            check &&
            'name' in props &&
            typeof props.name === 'string' &&
            !check(ownValue(values, props.name) ?? null)
        ) {
            return false
        }
        return !component.schema || canDuplicate(component.schema, values)
    })
}

/** An item's control schemas share its identity, ordered writes and focus lifecycle. */
export function RepeaterItem({
    item,
    deletable = true,
    duplicable = true,
    schema,
    children,
    slots = {},
}: RepeaterItemProps & {
    schema: SchemaComponent[]
    children?: ReactNode
    slots?: Record<string, ReactNode>
}) {
    const repeater = useContext(RepeaterContext)
    const owner = useContext(OperationScopeContext)
    const form = useFormContext()
    if (!repeater) throw new Error('A repeater item must be inside a repeater.')
    const {
        componentKey,
        label,
        name,
        itemIdentity,
        live,
        items,
        disabled,
        busy,
        addable,
        reorderable,
        addBetween,
        addBetweenActionLabel,
        simple,
        table,
        run,
        elements,
    } = repeater
    const index = items.indexOf(item)
    const position = `item ${index + 1} of ${lcfirstPreservingAcronyms(label)}`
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
    const action = (
        method: 'duplicate' | 'delete' | 'add',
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
        return ordered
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
    const controls = [
        ...(reorderable
            ? [
                  {
                      name: 'moveUpButton',
                      label: 'Move up',
                      icon: 'forms::components.repeater.actions.move-up',
                      edit: () => ({ name, order: order(-1) }),
                      unavailable: index <= 0,
                      action: move(-1),
                  },
                  {
                      name: 'moveDownButton',
                      label: 'Move down',
                      icon: 'forms::components.repeater.actions.move-down',
                      edit: () => ({ name, order: order(1) }),
                      unavailable: index === items.length - 1,
                      action: move(1),
                  },
              ]
            : []),
        ...(duplicable
            ? [
                  {
                      name: 'duplicateButton',
                      label: 'Duplicate',
                      icon: 'forms::components.repeater.actions.clone',
                      edit: () => ({ name, copy: item }),
                      unavailable: !canDuplicate(schema, form.values),
                      action: action('duplicate', { item }),
                  },
              ]
            : []),
        ...(deletable
            ? [
                  {
                      name: 'deleteButton',
                      label: 'Delete',
                      icon: 'forms::components.repeater.actions.delete',
                      edit: () => ({ name, remove: item }),
                      unavailable: false,
                      action: action('delete', { item }),
                  },
              ]
            : []),
    ]
    const toolbar = !disabled &&
        controls.some(
            (entry) => !Object.hasOwn(slots, entry.name) || slots[entry.name],
        ) && (
            <Toolbar
                className="fi-fo-repeater-item-actions"
                aria-label={`Actions for ${position}`}
            >
                {controls.map((entry) => (
                    <ButtonScope
                        key={entry.name}
                        value={{
                            toolbar: true,
                            edit:
                                live || Object.hasOwn(slots, entry.name)
                                    ? undefined
                                    : entry.edit,
                            className: 'fi-fo-repeater-item-action',
                            labelSuffix: position,
                            disabled: entry.unavailable,
                            busy,
                            arguments: identity,
                            lifetime,
                            isCurrent,
                            run: (execute, component, options) =>
                                run(
                                    execute,
                                    component,
                                    entry.name === 'deleteButton'
                                        ? { deleted: item }
                                        : entry.name === 'duplicateButton'
                                          ? 'added'
                                          : undefined,
                                    options,
                                ),
                        }}
                    >
                        {control(slots, entry.name, {
                            label: entry.label,
                            presentation: 'icon',
                            icon: entry.icon,
                            tooltip: entry.label,
                            outlined: true,
                            action: entry.action,
                        })}
                    </ButtonScope>
                ))}
            </Toolbar>
        )

    const register = (element: HTMLElement | null) => {
        if (element) {
            elements.set(item, element)

            return () => {
                elements.delete(item)
            }
        }
    }
    const insert = !disabled &&
        addable &&
        addBetween &&
        items[index + 1] !== undefined &&
        slots.addBetweenButton !== null && (
            <div className="fi-fo-repeater-add-between">
                <ButtonScope
                    value={{
                        busy,
                        arguments: identity,
                        edit:
                            live || Object.hasOwn(slots, 'addBetweenButton')
                                ? undefined
                                : () => ({ name, after: item }),
                        lifetime,
                        isCurrent,
                        labelSuffix: `items ${index + 1} and ${index + 2} of ${lcfirstPreservingAcronyms(label)}`,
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
        )
    const content = (
        <OperationScopeContext.Provider
            value={{ disabled, busy, arguments: identity, lifetime, isCurrent }}
        >
            {table?.length ? (
                <RepeatableTableCells schema={schema} />
            ) : (
                children
            )}
        </OperationScopeContext.Provider>
    )

    if (table?.length) {
        return (
            <>
                <tr ref={register}>
                    {content}
                    {!disabled && (
                        <td className="fi-repeatable-table-actions">
                            {toolbar}
                        </td>
                    )}
                </tr>
                {insert && (
                    <tr>
                        <td colSpan={table.length + 1}>{insert}</td>
                    </tr>
                )}
            </>
        )
    }

    return (
        <>
            <div
                ref={register}
                className="fi-fo-repeater-item"
                data-simple={simple || undefined}
            >
                {!simple && toolbar}
                {content}
                {simple && toolbar}
            </div>
            {insert}
        </>
    )
}
