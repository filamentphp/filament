import { useContext, useEffect, useId, useRef } from 'react'

import type { FieldProps, FormValue, MethodResponse } from '../core/contract'
import { ownValue } from '../core/object'
import { callMethod, MethodsUrlContext } from './call-method'
import { FormContext, useFormContext } from './form'

/**
 * Returns the functions that run the methods of the component at the
 * absolute key `key` on the server:
 *
 * - `call()` runs a method that only reads, such as a select's `search`, and
 *   resolves to its result. Inside a form, it sends the form's values, and
 *   the form's changes stay unsent.
 * - `write()` runs a writing method, such as a repeater's `add`, in turn with
 *   the form's other requests and with its changes, and resolves to the
 *   response, whose values and render the form applies. The form shows a
 *   failure. It needs a form around the component.
 */
export function useComponentMethod(key: string) {
    const methodsUrl = useContext(MethodsUrlContext)
    const form = useContext(FormContext)

    return {
        call: async <Result,>(
            method: string,
            methodArguments: Record<string, unknown>,
            signal: AbortSignal,
        ): Promise<Result> => {
            if (form) {
                return form.call<Result>(key, method, methodArguments, signal)
            }

            const response = await callMethod<Result>(
                methodsUrl,
                {
                    component: key,
                    method,
                    arguments: methodArguments,
                    state: {},
                },
                signal,
            )

            return response.result
        },
        write: (
            method: string,
            methodArguments: Record<string, unknown>,
        ): Promise<MethodResponse<unknown>> => {
            if (!form) {
                return Promise.reject(
                    new Error(
                        `Filament runs the writing method \`${method}\` only inside a form.`,
                    ),
                )
            }

            return form.write(key, method, methodArguments)
        },
    }
}

/**
 * Binds a field to its form, as Filament's own fields are: its `value` at its
 * state path `name`, its validation `error`, and `setValue()` and `commit()`,
 * which set the value as the user types or when they choose one. The form
 * sends the change with its next request, where the server runs the hooks
 * around the field. A `live` field sends it at once, after `live.debounce`
 * (300 ms as the user types, none when they choose a value, by default), or
 * on blur with `live.onBlur`, and the form renders again. Call `blurred()`
 * when the user leaves the field.
 *
 * `id`, `descriptionId` and `errorId` are unique IDs for the field's control,
 * its helper text and its error, which the control references with
 * `aria-describedby`, beside `aria-invalid` while there's an error. With
 * `autofocus`, the element with `id` takes focus when the field first
 * renders, unless something else already has it.
 */
export function useField({
    name,
    live,
    autofocus,
}: Pick<FieldProps, 'name' | 'live'> & Partial<Pick<FieldProps, 'autofocus'>>) {
    const form = useFormContext()
    const id = useId()
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined)
    const changedSinceBlur = useRef(false)

    useEffect(() => () => clearTimeout(timer.current), [])

    // Only when the field first renders, as the HTML attribute does, so a
    // render after the user's change never moves their focus.
    useEffect(() => {
        const active = document.activeElement

        if (autofocus && (!active || active === document.body)) {
            document.getElementById(id)?.focus()
        }
    }, [])

    const send = (delay: number) => {
        clearTimeout(timer.current)
        changedSinceBlur.current = false
        timer.current = setTimeout(form.update, delay)
    }

    const set = (value: FormValue) => {
        form.setValue(name, value)
        form.changed(name)
    }

    return {
        id,
        descriptionId: `${id}-description`,
        errorId: `${id}-error`,
        value: ownValue(form.values, name) ?? null,
        error: ownValue(form.errors, name),
        setValue: (value: FormValue) => {
            set(value)

            if (live?.onBlur) {
                changedSinceBlur.current = true
            } else if (live) {
                send(live.debounce ?? 300)
            }
        },
        commit: (value: FormValue) => {
            set(value)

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
