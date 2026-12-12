import { Toolbar, ToolbarButton } from '@ui-sdk/react/toolbar'
import {
    createContext,
    type ReactNode,
    useContext,
    useEffect,
    useRef,
    useState,
} from 'react'

import type { RepeaterFieldProps, RepeaterItemProps } from '../core/contract'
import { sameValue } from '../core/expression'
import { useComponentMethod, useField } from './component-methods'
import { DisabledFieldsetContext } from './disclosure'

/** Where focus goes once a change to the items renders. */
type FocusAfter =
    /** The first action of the item `item`, or the Add button without one. */
    | { deleted: string; next: string | null }
    /** The first field of the item that wasn't among `items`. */
    | { added: string[] }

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
    /** Runs one of the repeater's writing methods through the form. */
    run: (
        method: string,
        methodArguments: Record<string, unknown>,
        focusAfter?: FocusAfter,
    ) => void
    /** Each item's element by key, to move focus into after a change. */
    elements: Map<string, HTMLElement>
}

const RepeaterContext = createContext<RepeaterContextValue | null>(null)

/** What can take focus inside an item, other than its actions. */
const focusable =
    ':is(input:not([type="hidden"]), select, textarea, button, [tabindex]:not([tabindex="-1"])):not(.fi-fo-repeater-item-actions *)'

/**
 * A list of items that each hold the same fields. Its value is its item keys
 * in order, and each change to them is a writing method that the form sends
 * in turn with its other changes, so the server makes new items' keys and
 * defaults and runs the hooks around the repeater.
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
    children,
}: RepeaterFieldProps & { componentKey: string; children?: ReactNode }) {
    const field = useField({ name, live })
    const { write } = useComponentMethod(componentKey)
    const outer = useContext(RepeaterContext)
    const inDisabledFieldset = useContext(DisabledFieldsetContext)
    const [running, setRunning] = useState(false)
    // While a repeater around this one changes its items, such as deleting
    // the item this one is in, this one's key may be about to go.
    const busy = running || (outer?.busy ?? false)
    const addButton = useRef<HTMLButtonElement>(null)
    const fieldset = useRef<HTMLFieldSetElement>(null)
    const elements = useRef(new Map<string, HTMLElement>()).current
    const focusAfter = useRef<(FocusAfter & { from: Element }) | null>(null)
    const items = Array.isArray(field.value)
        ? field.value.filter((item) => typeof item === 'string')
        : []
    const itemKeys = JSON.stringify(items)

    useEffect(() => {
        const target = focusAfter.current

        if (!target) {
            return
        }

        // Leave focus alone if the user moved on while the write was in flight.
        // Removing the focused action itself returns focus to the body.
        const { activeElement, body } = target.from.ownerDocument
        if (
            activeElement !== target.from &&
            (target.from.isConnected || activeElement !== body)
        ) {
            focusAfter.current = null
            return
        }

        if ('deleted' in target) {
            if (items.includes(target.deleted)) {
                return
            }

            focusAfter.current = null
            const next =
                target.next === null ? undefined : elements.get(target.next)
            // The item's own actions, not those of a repeater inside it.
            const action = next?.querySelector<HTMLElement>(
                ':scope > .fi-fo-repeater-item-actions .fi-fo-repeater-item-action',
            )

            const focused = action ?? addButton.current ?? fieldset.current

            focused?.focus()

            return
        }

        const added = items.find((item) => !target.added.includes(item))

        if (added === undefined) {
            return
        }

        focusAfter.current = null
        const fields = elements
            .get(added)
            ?.querySelectorAll<HTMLElement>(focusable)
        for (const field of fields ?? []) {
            field.focus()
            if (field.ownerDocument.activeElement === field) break
        }
    }, [itemKeys])

    const run = (
        method: string,
        methodArguments: Record<string, unknown>,
        focus?: FocusAfter,
    ) => {
        if (busy) {
            return
        }

        setRunning(true)
        const from = fieldset.current?.ownerDocument.activeElement
        const target = focus && from ? { ...focus, from } : null
        focusAfter.current = target
        // The form shows a failure, and focus stays where it is.
        void write(method, methodArguments)
            .then((response) => {
                // A write that changed no items, such as adding at the limit,
                // moves no focus later either.
                const returned = response.state?.[name]

                if (returned === undefined || sameValue(returned, items)) {
                    if (focusAfter.current === target) {
                        focusAfter.current = null
                    }
                }
            })
            .catch(() => {
                focusAfter.current = null
            })
            .finally(() => setRunning(false))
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
                    run,
                    elements,
                }}
            >
                {items.length > 0 && (
                    <DisabledFieldsetContext.Provider
                        value={inDisabledFieldset || disabled}
                    >
                        <div className="fi-fo-repeater-items">{children}</div>
                    </DisabledFieldsetContext.Provider>
                )}
            </RepeaterContext.Provider>
            {addable && (
                <div
                    className="fi-fo-repeater-add"
                    data-align={addActionAlignment}
                >
                    {/* The repeater's focusable control, which carries its error. */}
                    <button
                        ref={addButton}
                        id={field.id}
                        type="button"
                        className="fi-btn fi-btn-secondary"
                        aria-disabled={busy || undefined}
                        aria-invalid={field.error ? true : undefined}
                        aria-describedby={describedBy || undefined}
                        onClick={() => run('add', {}, { added: items })}
                    >
                        {addActionLabel}
                    </button>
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
    children,
}: RepeaterItemProps & { children?: ReactNode }) {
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
                      unavailable: index <= 0,
                      onClick: () => move(-1),
                  },
                  {
                      text: 'Move down',
                      unavailable: index === items.length - 1,
                      onClick: () => move(1),
                  },
              ]
            : []),
        ...(duplicable
            ? [
                  {
                      text: 'Duplicate',
                      unavailable: false,
                      onClick: () =>
                          run('duplicate', { item }, { added: items }),
                  },
              ]
            : []),
        ...(deletable
            ? [
                  {
                      text: 'Delete',
                      unavailable: false,
                      onClick: () =>
                          run(
                              'delete',
                              { item },
                              {
                                  deleted: item,
                                  next: items[index + 1] ?? null,
                              },
                          ),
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
            {/* The move buttons stay at the ends, so focus stays on one when
            its item reaches the end. */}
            {actions.map((action) => (
                <ToolbarButton
                    key={action.text}
                    type="button"
                    className="fi-fo-repeater-item-action"
                    aria-label={`${action.text} ${position}`}
                    disabled={busy || action.unavailable}
                    onClick={action.onClick}
                >
                    {action.text}
                </ToolbarButton>
            ))}
        </Toolbar>
    )

    return (
        <>
            <div
                ref={(element) => {
                    if (element) {
                        elements.set(item, element)

                        return () => {
                            elements.delete(item)
                        }
                    }
                }}
                className="fi-fo-repeater-item"
                data-simple={simple || undefined}
            >
                {!simple && toolbar}
                {children}
                {simple && toolbar}
            </div>
            {!disabled && addable && addBetween && next !== undefined && (
                <div className="fi-fo-repeater-add-between">
                    <button
                        type="button"
                        className="fi-btn fi-btn-secondary"
                        aria-label={`${addBetweenActionLabel} items ${index + 1} and ${index + 2} of ${label.toLowerCase()}`}
                        aria-disabled={busy || undefined}
                        onClick={() =>
                            run('add', { after: item }, { added: items })
                        }
                    >
                        {addBetweenActionLabel}
                    </button>
                </div>
            )}
        </>
    )
}
