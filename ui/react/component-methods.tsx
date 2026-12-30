import { useContext, useEffect, useId, useRef } from 'react'

import type { FieldProps, FormValue, MethodResponse } from '../core/contract'
import { ownValue } from '../core/object'
import {
    callMethod,
    EmbeddedSchemaContext,
    MethodsUrlContext,
} from './call-method'
import { DisabledFieldsetContext } from './disclosure'
import { FooterContext } from './footer-action'
import { FormContext, type FormWriteOptions, useFieldState } from './form'
import { unconfirmed, unknownOutcome } from './method-error'
import { independentRead, queueRefresh } from './poll'
import {
    MethodTransportContext,
    SurfaceActivityContext,
} from './surface-context'
import { useTranslations } from './translations'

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
 *   failure. Outside a form it sends an independent request with empty state.
 */
export function useComponentMethod(key: string) {
    return useComponentTransport(key, false)
}

export function useComponentTransport(
    key: string,
    lazyLoaded: boolean,
    readState?: Record<string, FormValue>,
) {
    const t = useTranslations()
    const methodsUrl = useContext(MethodsUrlContext)
    const embed = useContext(EmbeddedSchemaContext)
    const form = useContext(FormContext)
    const transport = useContext(MethodTransportContext)
    const activity = useContext(SurfaceActivityContext)

    const read = (
        method: string,
        methodArguments: Record<string, unknown>,
        signal: AbortSignal,
        mode: 'read' | 'isolated' = 'read',
    ): Promise<MethodResponse> => {
        const send = (
            methodArguments: Record<string, unknown>,
            signal: AbortSignal,
        ) => {
            if (form) {
                return form.call(
                    key,
                    method,
                    methodArguments,
                    signal,
                    mode,
                    readState,
                    transport ?? undefined,
                )
            }

            return (
                transport ??
                ((request, signal) => callMethod(methodsUrl, request, signal))
            )(
                {
                    component: key,
                    ...((method === 'filament:refresh' ||
                        method === 'filament:load') && { form: '' }),
                    method,
                    arguments: methodArguments,
                    state: {},
                },
                signal,
                mode,
            )
        }

        if (lazyLoaded && method === 'filament:refresh') {
            return independentRead(
                (signal) => send(methodArguments, signal),
                signal,
            )
        }

        return method === 'filament:refresh' &&
            mode === 'read' &&
            Object.keys(methodArguments).length === 0
            ? queueRefresh(
                  form ?? transport ?? embed ?? methodsUrl,
                  key,
                  (components, signal) =>
                      send(
                          components.length === 1 ? {} : { components },
                          signal,
                      ),
                  AbortSignal.any([signal, AbortSignal.timeout(15000)]),
              )
            : send(methodArguments, signal)
    }

    return {
        read,
        call: async <Result,>(
            ...parameters: Parameters<typeof read>
        ): Promise<Result> => (await read(...parameters)).result as Result,
        write: (
            method: string,
            methodArguments: Record<string, unknown>,
            options?: FormWriteOptions,
        ): Promise<MethodResponse<unknown>> => {
            if (!form) {
                if (options?.signal?.aborted)
                    return Promise.reject(options.signal.reason)
                const release = activity?.beginWrite()
                return (
                    transport ??
                    ((request, signal) =>
                        callMethod(methodsUrl, request, signal))
                )(
                    {
                        component: key,
                        method,
                        arguments: methodArguments,
                        state: {},
                    },
                    options?.signal,
                    'write',
                )
                    .catch((error) => {
                        if (method === 'action' && unconfirmed(error)) {
                            const outcome = unknownOutcome(t)
                            if (options?.signal?.aborted)
                                options.onDetached?.(outcome)
                            return outcome
                        }
                        throw error
                    })
                    .finally(() => release?.())
            }

            return form.write(key, method, methodArguments, {
                ...options,
                transport: transport ?? undefined,
            })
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
 * `aria-describedby`, beside `aria-invalid` while there's an error.
 */
export function useField({
    name,
    live,
    disabled = false,
    extraInputAttributes,
}: Pick<FieldProps, 'name' | 'live' | 'extraInputAttributes'> & {
    disabled?: boolean
}) {
    const form = useFieldState()
    const embed = useContext(EmbeddedSchemaContext)
    const parentDisabled = useContext(DisabledFieldsetContext)
    const modalPending = useContext(FooterContext)?.busy ?? false
    const methodsUrl = useContext(MethodsUrlContext)
    const transport = useContext(MethodTransportContext)
    const generatedId = useId()
    const id = extraInputAttributes?.id
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined)
    const onBlur = useRef<(() => void) | undefined>(undefined)

    useEffect(() => () => clearTimeout(timer.current), [])

    if (!form) {
        throw new Error('Filament fields must be inside a form.')
    }

    const set = (value: FormValue, committed: boolean) => {
        const debounce = live?.debounce ?? (committed ? 0 : 300)
        const update = form.setValue(name, value, debounce)
        clearTimeout(timer.current)
        onBlur.current = undefined

        if (embed || !live || !update) return

        if (live.onBlur && !committed) {
            onBlur.current = update
        } else {
            timer.current = setTimeout(update, debounce)
        }
    }

    return {
        id: typeof id === 'string' && id ? id : generatedId,
        descriptionId: `${generatedId}-description`,
        errorId: `${generatedId}-error`,
        disabled: disabled || parentDisabled,
        modalPending,
        hasMethods: !!(methodsUrl || transport),
        value: ownValue(form.values, name) ?? null,
        error: ownValue(form.errors, name),
        setValue: (value: FormValue) => set(value, false),
        commit: (value: FormValue) => set(value, true),
        blurred: () => {
            if (live?.onBlur && onBlur.current) {
                timer.current = setTimeout(onBlur.current, 0)
                onBlur.current = undefined
            }
        },
    }
}
