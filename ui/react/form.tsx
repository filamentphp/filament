import {
    createContext,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react'
import { flushSync } from 'react-dom'

import type {
    FormProps,
    FormValue,
    MethodResponse,
    SchemaComponent,
    SchemaLayout,
} from '../core/contract'
import { Button } from './button'
import { callMethod, MethodsUrlContext } from './call-method'
import { failureMessage, FormUpdates } from './form-updates'
import type { ItemEdit } from './local-items'
import { Schema } from './schema'
import { fieldNames, reconcileValues, shownValues } from './schema-values'

interface FormContextValue {
    values: Record<string, FormValue>
    /**
     * The values that expressions read: those of the fields the form
     * renders, since the server withholds the others' and reads them as
     * `null`.
     */
    shownValues: Record<string, FormValue>
    applyingChange: FormUpdates['applyingChange']
    /** Sets a field and returns the live update for this batch of changes. */
    setValue: (name: string, value: FormValue) => (() => void) | undefined
    errors: Partial<Record<string, string>>
    /**
     * Runs the method `method` of the component at the absolute key `key`, with
     * the form's values, and resolves to its result. Methods only read, so
     * they run alongside the form's updates.
     */
    call: <Result>(
        key: string,
        method: string,
        methodArguments: Record<string, unknown>,
        signal: AbortSignal,
    ) => Promise<Result>
    /**
     * Runs the writing method `method` of the component at the absolute key
     * `key`, such as a repeater's `add`, in turn with the form's updates, and
     * resolves to the response, whose values and render the form applies.
     * The form shows when it fails.
     */
    write: (
        key: string,
        method: string,
        methodArguments: Record<string, unknown>,
        edit?: ItemEdit,
    ) => Promise<MethodResponse<unknown>>
}

export const FormContext = createContext<FormContextValue | null>(null)

export function useFormContext(): FormContextValue {
    const form = useContext(FormContext)

    if (!form) {
        throw new Error('Filament fields must be inside a form.')
    }

    return form
}

/**
 * A form from a page's schema, addressed by its absolute key `componentKey`: it
 * holds its fields' values by state path, sends their changes to the server
 * through {@link FormUpdates}, renders the `schema` it gets back, and submits
 * through its `submit` method.
 */
export function Form({
    componentKey,
    state,
    localItems,
    submitActionLabel,
    schema: initialSchema,
    layout,
}: FormProps & {
    componentKey: string
    schema: SchemaComponent[]
    layout?: SchemaLayout
}) {
    const methodsUrl = useContext(MethodsUrlContext)
    const element = useRef<HTMLFormElement>(null)
    const [values, setValuesState] = useState(state)
    const [errors, setErrors] = useState<Partial<Record<string, string>>>({})
    const [formErrors, setFormErrors] = useState<string[]>([])
    const [status, setStatus] = useState<
        'idle' | 'saving' | 'saved' | 'savedWithoutReload'
    >('idle')
    const [failure, setFailure] = useState<string | null>(null)
    const [schema, setSchema] = useState(initialSchema)
    const revealsInvalidFields = useRef(false)
    const pendingFocus = useRef<{ focused: Element | null } | null>(null)
    // The form's values now, which every change sets through `setValues`.
    const latestValues = useRef(state)
    const latestSchema = useRef(initialSchema)
    const names = useMemo(() => fieldNames(schema), [schema])
    const shown = useMemo(() => shownValues(values, names), [values, names])
    // A custom layout can omit a field even when it's present in the schema.
    const messages = [...new Set([...formErrors, ...Object.values(errors)])]
    const blocked = status === 'saving' || status === 'savedWithoutReload'

    // Sets the form's values at once, so a request that starts before React
    // renders sends them.
    const setValues = (
        next: Record<string, FormValue>,
        nextSchema = latestSchema.current,
    ) => {
        const reconciled = reconcileValues(
            latestSchema.current,
            latestValues.current,
            nextSchema,
            next,
        )
        latestValues.current = reconciled.values
        latestSchema.current = nextSchema
        setValuesState(reconciled.values)
        setSchema(nextSchema)
        for (const name of reconciled.changed) {
            updates.current?.changed(name)
        }
    }

    // Created when the form mounts and destroyed when it unmounts, so an
    // update can't apply to a form that's gone.
    const updates = useRef<FormUpdates | null>(null)

    useEffect(() => {
        const created = new FormUpdates(
            {
                values: () => latestValues.current,
                schema: () => latestSchema.current,
                localItems,
                // Apply field corrections, such as clearing removed options,
                // before a queued submit reads the values.
                setValues: (next, schema, removedItem) =>
                    flushSync(() => {
                        setValues(next, schema)
                        if (removedItem) {
                            setErrors((errors) =>
                                Object.fromEntries(
                                    Object.entries(errors).filter(
                                        ([name]) =>
                                            name !== removedItem &&
                                            !name.startsWith(`${removedItem}.`),
                                    ),
                                ),
                            )
                        }
                    }),
                send: (request, signal) =>
                    callMethod(
                        methodsUrl,
                        {
                            component: request.component ?? componentKey,
                            method: request.method,
                            arguments: request.arguments ?? {},
                            state: request.state,
                            updated: request.updated,
                            old: request.old,
                        },
                        signal,
                    ),
                failed: (error) => setFailure(failureMessage(error)),
                succeeded: () => setFailure(null),
            },
            latestValues.current,
        )
        updates.current = created

        return () => created.destroy()
    }, [methodsUrl, componentKey])

    useEffect(() => {
        if (status !== 'saved') {
            return
        }

        const timer = setTimeout(() => setStatus('idle'), 2000)

        return () => clearTimeout(timer)
    }, [status])

    // Reveal invalid fields' disclosure ancestors before trying to focus them.
    useEffect(() => {
        if (!revealsInvalidFields.current) {
            return
        }

        revealsInvalidFields.current = false

        const form = element.current
        if (!form) return

        const request = pendingFocus.current
        const invalidFields = form.querySelectorAll<HTMLElement>(
            '[aria-invalid="true"]',
        )

        const reveals: Promise<void>[] = []

        for (const invalid of invalidFields) {
            invalid.dispatchEvent(
                new CustomEvent('filament:reveal', {
                    bubbles: true,
                    detail: reveals,
                }),
            )
        }

        let cancelled = false

        void Promise.all(reveals).then(() => {
            if (
                cancelled ||
                !request ||
                pendingFocus.current !== request ||
                form.ownerDocument.activeElement !== request.focused
            ) {
                return
            }

            for (const invalid of invalidFields) {
                if (
                    !form.contains(invalid) ||
                    invalid.getAttribute('aria-invalid') !== 'true'
                ) {
                    continue
                }

                invalid.focus()

                if (invalid.ownerDocument.activeElement === invalid) {
                    break
                }
            }
        })

        return () => {
            cancelled = true
        }
    }, [errors])

    return (
        <FormContext.Provider
            value={{
                values,
                shownValues: shown,
                errors,
                applyingChange: (name) => updates.current?.applyingChange(name),
                setValue: (name, value) => {
                    setValues({ ...latestValues.current, [name]: value })
                    const pending = updates.current
                    if (!pending) return

                    const batch = pending.changed(name)

                    return () => {
                        // The form shows the failure.
                        pending.update(batch).catch(() => {})
                    }
                },
                write: (key, method, methodArguments, edit) => {
                    const pending = updates.current

                    if (!pending) {
                        return Promise.reject(
                            new Error('The form is no longer shown.'),
                        )
                    }

                    return pending.write(key, method, methodArguments, edit)
                },
                call: async <Result,>(
                    key: string,
                    method: string,
                    methodArguments: Record<string, unknown>,
                    signal: AbortSignal,
                ) =>
                    (
                        await callMethod<Result>(
                            methodsUrl,
                            {
                                component: key,
                                method,
                                arguments: methodArguments,
                                state: latestValues.current,
                            },
                            signal,
                        )
                    ).result,
            }}
        >
            {/* Filament validates on the server, so the browser's own checks stay off. */}
            <form
                ref={element}
                className="fi-fo"
                noValidate
                onInputCapture={() => {
                    pendingFocus.current = null
                }}
                onSubmit={(event) => {
                    event.preventDefault()

                    const pending = updates.current

                    if (blocked || !pending) {
                        return
                    }

                    // The server runs the pending changes' hooks, validates
                    // and saves in one request, which waits for the updates
                    // before it. When it fails, the form shows the failure.
                    pendingFocus.current = {
                        focused:
                            event.currentTarget.ownerDocument.activeElement,
                    }
                    setStatus('saving')
                    void pending.submit().then(
                        (response) => {
                            setErrors(response.errors ?? {})
                            setFormErrors(response.formErrors ?? [])

                            if (response.savedWithoutReload) {
                                setStatus('savedWithoutReload')
                            } else if (
                                response.errors ||
                                response.formErrors?.length
                            ) {
                                revealsInvalidFields.current = true
                                setStatus('idle')
                            } else {
                                setStatus('saved')
                            }
                        },
                        () => setStatus('idle'),
                    )
                }}
            >
                <Schema schema={schema} layout={layout} />
                <div className="fi-sc-actions">
                    <Button
                        type="submit"
                        disabled={blocked}
                        focusableWhenDisabled
                    >
                        {submitActionLabel}
                    </Button>
                    {/* Always rendered, so screen readers announce the text when it appears. */}
                    <p className="fi-fo-actions-message" role="status">
                        {status === 'saved' ? 'Saved.' : ''}
                    </p>
                    <div className="fi-fo-actions-error" role="alert">
                        {status === 'savedWithoutReload'
                            ? "Changes saved, but the form couldn't refresh. Reload the page before making more changes."
                            : (failure ??
                              messages.map((message) => (
                                  <div key={message}>{message}</div>
                              )))}
                    </div>
                </div>
            </form>
        </FormContext.Provider>
    )
}
