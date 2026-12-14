import { Toolbar, ToolbarButton } from '@ui-sdk/react/toolbar'
import { Tooltip, TooltipContent, TooltipTrigger } from '@ui-sdk/react/tooltip'
import {
    createContext,
    type ReactNode,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type {
    RepeaterFieldProps,
    RepeaterItemProps,
    SchemaComponent,
} from '../core/contract'
import { Button } from './button'
import { useComponentMethod, useField } from './component-methods'
import { DisabledFieldsetContext } from './disclosure'
import { useFormContext } from './form'
import { RepeatableTable, RepeatableTableCells } from './repeatable-table'
import { Schema } from './schema'

/** Where focus goes once a change to the items renders. */
type FocusAfter =
    /** The next item's first action, or the Add button without one. */
    | { deleted: string }
    /** The first field of the new item. */
    | 'added'

interface RepeaterContextValue {
    label: string
    items: string[]
    disabled: boolean
    busy: boolean
    addable: boolean
    reorderable: boolean
    addBetween: boolean
    addBetweenActionLabel: string
    simple: boolean
    table: RepeaterFieldProps['table']
    /** Runs one of the repeater's writing methods through the form. */
    run: (
        ...operation:
            | ['add', { after?: string }, 'added']
            | ['duplicate', { item: string }, 'added']
            | ['delete', { item: string }, { deleted: string }]
            | ['reorder', { items: string[] }]
    ) => void
    /** Each item's element by key, to move focus into after a change. */
    elements: Map<string, HTMLElement>
}

const RepeaterContext = createContext<RepeaterContextValue | null>(null)

/** What can take focus inside an item, other than its actions. */
const focusable =
    ':is(input:not([type="hidden"]), select, textarea, button, [tabindex]:not([tabindex="-1"])):not(.fi-fo-repeater-item-actions *)'

/**
 * The value holds item keys in order. The form queues structural edits with
 * writes, using its template when the change needs no server render.
 */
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
    schema,
    children,
}: RepeaterFieldProps & {
    componentKey: string
    schema: SchemaComponent[]
    children?: ReactNode
}) {
    const field = useField({ name, live })
    const { write } = useComponentMethod(componentKey)
    const { applyingChange } = useFormContext()
    const outer = useContext(RepeaterContext)
    const inDisabledFieldset = useContext(DisabledFieldsetContext)
    const [running, setRunning] = useState(false)
    // While a repeater around this one changes its items, such as deleting
    // the item this one is in, this one's key may be about to go.
    const busy = running || (outer?.busy ?? false)
    const addButton = useRef<HTMLButtonElement>(null)
    const fieldset = useRef<HTMLFieldSetElement>(null)
    const elements = useRef(new Map<string, HTMLElement>()).current
    const focusAfter = useRef<{ target: FocusAfter; from: Element } | null>(
        null,
    )
    const items = Array.isArray(field.value)
        ? field.value.filter((item) => typeof item === 'string')
        : []
    const itemKeys = JSON.stringify(items)

    useLayoutEffect(() => {
        // An earlier request, such as a save that replaces the item keys,
        // may render before this repeater's own write gets its turn.
        const change = applyingChange(name)
        if (!focusAfter.current || change?.component !== componentKey) {
            return
        }

        const { target, from } = focusAfter.current
        focusAfter.current = null

        // Leave focus alone if the user moved on while the write was in flight.
        // Removing the focused action itself returns focus to the body.
        const { activeElement, body } = from.ownerDocument
        if (
            activeElement !== from &&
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

            const focused = action ?? addButton.current ?? fieldset.current

            focused?.focus()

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
            field.focus()
            if (field.ownerDocument.activeElement === field) break
        }
    }, [itemKeys])

    const run: RepeaterContextValue['run'] = (
        ...[method, methodArguments, focus]
    ) => {
        if (busy) {
            return
        }

        setRunning(true)
        const from = fieldset.current?.ownerDocument.activeElement
        focusAfter.current = focus && from ? { target: focus, from } : null
        const edit =
            method === 'reorder'
                ? { order: methodArguments.items }
                : method === 'delete'
                  ? { remove: methodArguments.item }
                  : method === 'duplicate'
                    ? { copy: methodArguments.item }
                    : methodArguments
        // The form shows a failure, and focus stays where it is.
        void write(
            method,
            methodArguments,
            live ? undefined : { name, ...edit },
        )
            .catch(() => {})
            .finally(() => {
                focusAfter.current = null
                setRunning(false)
            })
    }

    const describedBy = [
        helperText && field.descriptionId,
        field.error && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')

    return (
        <fieldset
            ref={fieldset}
            className="fi-fo-repeater"
            disabled={disabled}
            aria-busy={running || undefined}
            // Without the Add button, the group carries the field's id and
            // messages, so focusing an error still reaches the repeater.
            {...(!addable && {
                id: field.id,
                tabIndex: -1,
                'aria-invalid': field.error ? true : undefined,
                'aria-describedby': describedBy || undefined,
            })}
        >
            {/* The same mark as other required fields' labels. */}
            <legend
                className="fi-fo-field-label"
                data-required={required || undefined}
            >
                {label}
            </legend>
            {helperText && (
                <p
                    id={field.descriptionId}
                    className="fi-fo-field-wrp-helper-text"
                >
                    {helperText}
                </p>
            )}
            <RepeaterContext.Provider
                value={{
                    label,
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
                                actions={!disabled}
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
            {addable && (
                <div
                    className="fi-fo-repeater-add"
                    data-align={addActionAlignment}
                >
                    {/* The repeater's focusable control, which carries its error. */}
                    <Button
                        ref={addButton}
                        id={field.id}
                        color="gray"
                        disabled={busy}
                        focusableWhenDisabled
                        aria-invalid={field.error ? true : undefined}
                        aria-describedby={describedBy || undefined}
                        onClick={() => run('add', {}, 'added')}
                    >
                        {addActionLabel ||
                            `Add to ${label.replace(/^.(?!\p{Uppercase})/u, (first) => first.toLowerCase())}`}
                    </Button>
                </div>
            )}
            {field.error && (
                <p id={field.errorId} className="fi-fo-field-wrp-error-message">
                    {field.error}
                </p>
            )}
        </fieldset>
    )
}

/** One item of a repeater, with its fields and the buttons that change it. */
export function RepeaterItem({
    item,
    deletable = true,
    duplicable = true,
    schema,
    children,
}: RepeaterItemProps & { schema: SchemaComponent[]; children?: ReactNode }) {
    const repeater = useContext(RepeaterContext)

    if (!repeater) {
        throw new Error('A repeater item must be inside a repeater.')
    }

    const {
        label,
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
    const position = `item ${index + 1} of ${label.toLowerCase()}`
    const move = (offset: number) => {
        const order = [...items]
        order.splice(index, 1)
        order.splice(index + offset, 0, item)
        run('reorder', { items: order })
    }

    const actions = [
        ...(reorderable
            ? [
                  {
                      text: 'Move up',
                      iconPath: 'M10 17V3m-6 6 6-6 6 6',
                      color: 'gray',
                      unavailable: index <= 0,
                      onClick: () => move(-1),
                  },
                  {
                      text: 'Move down',
                      iconPath: 'M10 3v14m-6-6 6 6 6-6',
                      color: 'gray',
                      unavailable: index === items.length - 1,
                      onClick: () => move(1),
                  },
              ]
            : []),
        ...(duplicable
            ? [
                  {
                      text: 'Duplicate',
                      iconPath:
                          'M6.5 4A1.5 1.5 0 0 1 8 2.5h8A1.5 1.5 0 0 1 17.5 4v8a1.5 1.5 0 0 1-1.5 1.5M4 6.5h8A1.5 1.5 0 0 1 13.5 8v8a1.5 1.5 0 0 1-1.5 1.5H4A1.5 1.5 0 0 1 2.5 16V8A1.5 1.5 0 0 1 4 6.5Z',
                      color: 'gray',
                      unavailable: false,
                      onClick: () => run('duplicate', { item }, 'added'),
                  },
              ]
            : []),
        ...(deletable
            ? [
                  {
                      text: 'Delete',
                      iconPath:
                          'M3 5h14M7 5V3.5A1.5 1.5 0 0 1 8.5 2h3A1.5 1.5 0 0 1 13 3.5V5M4.5 5l.8 11A1.6 1.6 0 0 0 7 17.5h6a1.6 1.6 0 0 0 1.7-1.5l.8-11M8 8.5l.25 5.5M12 8.5l-.25 5.5',
                      color: 'danger',
                      unavailable: false,
                      onClick: () => run('delete', { item }, { deleted: item }),
                  },
              ]
            : []),
    ]
    const next = items[index + 1]
    const toolbar = !disabled && actions.length > 0 && (
        <Toolbar
            className="fi-fo-repeater-item-actions"
            aria-label={`Actions for ${position}`}
        >
            <Tooltip type="description">
                {/* The move buttons stay at the ends, so focus stays on one when
                its item reaches the end. */}
                {actions.map((action) => (
                    <ToolbarButton
                        key={action.text}
                        type="button"
                        render={<TooltipTrigger payload={action.text} />}
                        className="fi-fo-repeater-item-action"
                        data-color={action.color}
                        aria-label={`${action.text} ${position}`}
                        disabled={busy || action.unavailable}
                        onClick={action.onClick}
                    >
                        <svg
                            viewBox="0 0 20 20"
                            fill="none"
                            stroke="currentColor"
                            strokeWidth="1.5"
                            strokeLinecap="round"
                            strokeLinejoin="round"
                            aria-hidden="true"
                        >
                            <path d={action.iconPath} />
                        </svg>
                    </ToolbarButton>
                ))}
                <TooltipContent<string> className="fi-tooltip">
                    {(state) => state.payload}
                </TooltipContent>
            </Tooltip>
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
    const insert = !disabled && addable && addBetween && next !== undefined && (
        <div className="fi-fo-repeater-add-between">
            <Button
                color="gray"
                aria-label={`${addBetweenActionLabel} items ${index + 1} and ${index + 2} of ${label.toLowerCase()}`}
                disabled={busy}
                focusableWhenDisabled
                onClick={() => run('add', { after: item }, 'added')}
            >
                {addBetweenActionLabel}
            </Button>
        </div>
    )

    if (table?.length) {
        return (
            <>
                <tr ref={register}>
                    <RepeatableTableCells schema={schema} />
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
                {children}
                {simple && toolbar}
            </div>
            {insert}
        </>
    )
}
