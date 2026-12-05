import { useContext, useEffect, useRef } from 'react'

import type { FieldProps } from '../core/contract'
import { callMethod, MethodsUrlContext } from './call-method'
import { FormContext, useFormContext } from './form'

/**
 * Returns a function that runs a method of the component `key` on the server
 * and resolves to its result. Inside a form, it sends the form's values and
 * the fields changed since the last request, whose hooks run first, and the
 * form sets each value they changed that the user hasn't changed since.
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
            {
                component: key,
                method,
                arguments: args,
                state: {},
                updated: [],
            },
            signal,
        )

        return response.result
    }
}

/**
 * Returns what the field `name` calls as the user changes it: `changed()` as
 * the user types, `committed()` when they choose a value, and `blurred()` when
 * they leave the field. A field with an `afterStateUpdated` hook joins the
 * form's pending changes, whose hooks run with the next request. A `live`
 * field sends its `afterStateUpdated` method at once, after `live.debounce`
 * (300 ms as the user types by default) or on blur with `live.onBlur`, and the
 * form renders again. A newer change cancels a call that hasn't been sent;
 * one already sent finishes, since the server ran its hooks.
 */
export function useFieldUpdates(
    name: string,
    { afterStateUpdated, live }: Pick<FieldProps, 'afterStateUpdated' | 'live'>,
) {
    const form = useFormContext()
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined)
    const controller = useRef<AbortController>(undefined)
    const changedSinceBlur = useRef(false)

    useEffect(
        () => () => {
            clearTimeout(timer.current)
            controller.current?.abort()
        },
        [],
    )

    const send = (delay: number) => {
        clearTimeout(timer.current)
        controller.current?.abort()
        changedSinceBlur.current = false

        timer.current = setTimeout(() => {
            const current = new AbortController()
            controller.current = current

            // The field keeps working without the server's changes, and its
            // change stays pending for the next request.
            form.call(name, 'afterStateUpdated', {}, current.signal).catch(
                () => {},
            )
        }, delay)
    }

    const mark = () => {
        if (afterStateUpdated || live) {
            form.markUpdated(name)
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
