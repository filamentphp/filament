import { createContext, type ReactNode, useContext, useState } from 'react'

import type { RepeaterFieldProps, RepeaterItemProps } from '../core/contract'
import { useFormContext } from './form'

interface RepeaterContextValue {
    label: string
    items: string[]
    disabled: boolean
    busy: boolean
    /** Runs one of the repeater's writing methods through the form. */
    run: (method: string, methodArguments: Record<string, unknown>) => void
}

const RepeaterContext = createContext<RepeaterContextValue | null>(null)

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
    addLabel,
    children,
}: RepeaterFieldProps & { componentKey: string; children?: ReactNode }) {
    const form = useFormContext()
    const [busy, setBusy] = useState(false)
    const value = form.values[name]
    const items = Array.isArray(value)
        ? value.filter((item) => typeof item === 'string')
        : []
    const error = form.errors[name]

    const run = (method: string, methodArguments: Record<string, unknown>) => {
        if (busy) {
            return
        }

        setBusy(true)
        // The form shows a failure.
        void form
            .write(componentKey, method, methodArguments)
            .catch(() => {})
            .finally(() => setBusy(false))
    }

    return (
        <fieldset
            className="fi-fo-repeater"
            disabled={disabled}
            aria-busy={busy || undefined}
            aria-describedby={error ? `${name}-error` : undefined}
        >
            {/* The same mark as other required fields' labels. */}
            <legend
                className="fi-fo-field-label"
                data-required={required || undefined}
            >
                {label}
            </legend>
            {helperText && (
                <p className="fi-fo-field-wrp-helper-text">{helperText}</p>
            )}
            <RepeaterContext.Provider
                value={{ label, items, disabled, busy, run }}
            >
                {items.length > 0 && (
                    <div className="fi-fo-repeater-items">{children}</div>
                )}
            </RepeaterContext.Provider>
            <div>
                <button
                    type="button"
                    className="fi-btn fi-btn-secondary"
                    aria-disabled={busy || undefined}
                    onClick={() => run('add', {})}
                >
                    {addLabel}
                </button>
            </div>
            {error && (
                <p
                    id={`${name}-error`}
                    className="fi-fo-field-wrp-error-message"
                >
                    {error}
                </p>
            )}
        </fieldset>
    )
}

/** One item of a repeater, with its fields and the buttons that change it. */
export function RepeaterItem({
    item,
    children,
}: RepeaterItemProps & { children?: ReactNode }) {
    const repeater = useContext(RepeaterContext)

    if (!repeater) {
        throw new Error('A repeater item must be inside a repeater.')
    }

    const { label, items, disabled, busy, run } = repeater
    const index = items.indexOf(item)
    const position = `item ${index + 1} of ${label.toLowerCase()}`
    const move = (offset: number) => {
        const order = [...items]
        order.splice(index, 1)
        order.splice(index + offset, 0, item)
        run('reorder', { items: order })
    }

    return (
        <div className="fi-fo-repeater-item">
            {!disabled && (
                <div
                    className="fi-fo-repeater-item-actions"
                    role="toolbar"
                    aria-label={`Actions for ${position}`}
                >
                    {[
                        {
                            text: 'Move up',
                            hidden: index <= 0,
                            onClick: () => move(-1),
                        },
                        {
                            text: 'Move down',
                            hidden: index === items.length - 1,
                            onClick: () => move(1),
                        },
                        {
                            text: 'Duplicate',
                            onClick: () => run('duplicate', { item }),
                        },
                        {
                            text: 'Delete',
                            onClick: () => run('delete', { item }),
                        },
                    ]
                        .filter((action) => !action.hidden)
                        .map((action) => (
                            <button
                                key={action.text}
                                type="button"
                                className="fi-fo-repeater-item-action"
                                aria-label={`${action.text} ${position}`}
                                aria-disabled={busy || undefined}
                                onClick={action.onClick}
                            >
                                {action.text}
                            </button>
                        ))}
                </div>
            )}
            {children}
        </div>
    )
}
