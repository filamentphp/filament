import { useContext, useEffect, useRef } from 'react'

import type { FieldProps, FormValue } from '../core/contract'
import { callMethod, MethodsUrlContext } from './call-method'
import { FormContext, useFormContext } from './form'

/**
 * Returns a function that runs a method of the component at the absolute key
 * `key` on the server and resolves to its result. Inside a form, it sends the
 * form's values.
 * Methods only read, so the form's pending changes stay pending.
 */
export function useComponentMethod(key: string) {
    const methodsUrl = useContext(MethodsUrlContext)
    const form = useContext(FormContext)

    return async <Result,>(
        method: string,
        args: Record<string, unknown>,
        signal: AbortSignal,
    ): Promise<Result> => {
        if (form) {
            return form.call<Result>(key, method, args, signal)
        }

        const response = await callMethod<Result>(
            methodsUrl,
            { component: key, method, arguments: args, state: {} },
            signal,
        )

        return response.result
    }
}

/**
 * Returns what the field `name` calls as the user changes it: `changed()` as
 * the user types, `committed()` when they choose a value, and `blurred()` when
 * they leave the field. A field with an `afterStateUpdated` hook joins the
 * form's pending changes, which a live field or the submit sends. A `live`
 * field sends the form's changes at once, after `live.debounce` (300 ms as
 * the user types by default) or on blur with `live.onBlur`, and the form
 * renders again. When another request sent the change first, it sends none.
 */
export function useFieldUpdates(
    name: string,
    { afterStateUpdated, live }: Pick<FieldProps, 'afterStateUpdated' | 'live'>,
) {
    const form = useFormContext()
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined)
    const changedSinceBlur = useRef(false)

    useEffect(() => () => clearTimeout(timer.current), [])

    const send = (delay: number) => {
        clearTimeout(timer.current)
        changedSinceBlur.current = false
        timer.current = setTimeout(form.update, delay)
    }

    const mark = () => {
        if (afterStateUpdated || live) {
            form.changed(name)
        }
    }

    return {
        changed: () => {
            mark()

            if (live?.onBlur) {
                changedSinceBlur.current = true
            } else if (live) {
                send(live.debounce ?? 300)
            }
        },
        committed: () => {
            mark()

            if (live) {
                send(live.debounce ?? 0)
            }
        },
        blurred: () => {
            if (live?.onBlur && changedSinceBlur.current) {
                send(0)
            }
        },
    }
}

/**
 * Binds a field to its form, as Filament's own fields are: its `value` at its
 * state path `name`, its validation `error`, and `setValue()` and `commit()`,
 * which set the value as the user types or when they choose one, and send it
 * with the form's updates when the field has a hook or is `live`. Call
 * `blurred()` when the user leaves the field, for `live.onBlur`.
 */
export function useField({
    name,
    afterStateUpdated,
    live,
}: Pick<FieldProps, 'name' | 'afterStateUpdated' | 'live'>) {
    const form = useFormContext()
    const updated = useFieldUpdates(name, { afterStateUpdated, live })

    return {
        value: form.values[name] ?? null,
        error: form.errors[name],
        setValue: (value: FormValue) => {
            form.setValue(name, value)
            updated.changed()
        },
        commit: (value: FormValue) => {
            form.setValue(name, value)
            updated.committed()
        },
        blurred: updated.blurred,
    }
}
