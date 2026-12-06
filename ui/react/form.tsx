import { createContext, useContext, useEffect, useRef, useState } from 'react'

import type {
    FormProps,
    FormValue,
    MethodResponse,
    SchemaComponent,
} from '../core/contract'
import { callMethod, MethodError, MethodsUrlContext } from './call-method'
import { FormUpdates, refused } from './form-updates'
import { replaceNodes } from './replace-nodes'
import { Schema } from './schema'

interface FormContextValue {
    values: Record<string, FormValue>
    setValue: (name: string, value: FormValue) => void
    errors: Partial<Record<string, string>>
    /** Adds the field `name` to the changes the form's next update sends. */
    changed: (name: string) => void
    /**
     * Sends the form's changes to the server, whose hooks run, sets each value
     * they changed that the user hasn't changed since, and renders the form
     * again. The form shows when it fails, and sends them again next time.
     */
    update: () => void
    /**
     * Runs the method `method` of the component at the absolute key `key`, with
     * the form's values, and resolves to its result. Methods only read, so
     * they run alongside the form's updates.
     */
    call: <Result>(
        key: string,
        method: string,
        args: Record<string, unknown>,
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
        args: Record<string, unknown>,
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
    submitLabel,
    schema: initialSchema,
}: FormProps & { componentKey: string; schema: SchemaComponent[] }) {
    const methodsUrl = useContext(MethodsUrlContext)
    const element = useRef<HTMLFormElement>(null)
    const [values, setValuesState] = useState(state)
    const [errors, setErrors] = useState<Partial<Record<string, string>>>({})
    const [saving, setSaving] = useState(false)
    // Counts saves, so "Saved." shows for a while after each one.
    const [saves, setSaves] = useState(0)
    const [failure, setFailure] = useState<string | null>(null)
    const [schema, setSchema] = useState(initialSchema)
    const focusesInvalidField = useRef(false)
    // The form's values now, which every change sets through `setValues`.
    const latestValues = useRef(state)

    // Sets the form's values at once, so a request that starts before React
    // renders sends them.
    const setValues = (next: Record<string, FormValue>) => {
        latestValues.current = next
        setValuesState(next)
    }

    // Created when the form mounts and destroyed when it unmounts, so an
    // update can't apply to a form that's gone.
    const updates = useRef<FormUpdates | null>(null)

    useEffect(() => {
        const created = new FormUpdates(
            {
                values: () => latestValues.current,
                setValues: (next) => {
                    latestValues.current = next
                    setValuesState(next)
                },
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
                render: ({ schema, nodes }) => {
                    if (schema) {
                        setSchema(schema)
                    } else if (nodes) {
                        setSchema((current) => replaceNodes(current, nodes))
                    }
                },
                failed: (error) =>
                    setFailure(error ? failureMessage(error) : null),
            },
            latestValues.current,
        )
        updates.current = created

        return () => created.destroy()
    }, [methodsUrl, componentKey])

    useEffect(() => {
        if (saves === 0) {
            return
        }

        const timer = setTimeout(() => setSaves(0), 2000)

        return () => clearTimeout(timer)
    }, [saves])

    // Once a failed submit's errors render, move focus to the first invalid field,
    // whose `aria-describedby` includes its error, and scroll it into view.
    useEffect(() => {
        if (!focusesInvalidField.current) {
            return
        }

        focusesInvalidField.current = false
        element.current
            ?.querySelector<HTMLElement>('[aria-invalid="true"]')
            ?.focus()
    }, [errors])

    return (
        <FormContext.Provider
            value={{
                values,
                // A callback, so a dot in `name` isn't read as a path into nested data.
                setValue: (name, value) =>
                    setValues({ ...latestValues.current, [name]: value }),
                errors,
                changed: (name) => updates.current?.changed(name),
                update: () => {
                    // The form shows the failure, and the changes wait for the next update.
                    updates.current?.update().catch(() => {})
                },
                write: (key, method, args) => {
                    const pending = updates.current

                    if (!pending) {
                        return Promise.reject(
                            new Error('The form is no longer shown.'),
                        )
                    }

                    return pending.write(key, method, args)
                },
                call: async <Result,>(
                    key: string,
                    method: string,
                    args: Record<string, unknown>,
                    signal: AbortSignal,
                ) =>
                    (
                        await callMethod<Result>(
                            methodsUrl,
                            {
                                component: key,
                                method,
                                arguments: args,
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
                onSubmit={(event) => {
                    event.preventDefault()

                    const pending = updates.current

                    if (saving || !pending) {
                        return
                    }

                    // The server runs the pending changes' hooks, validates
                    // and saves in one request, which waits for the updates
                    // before it. When it fails, the form shows the failure.
                    setSaving(true)
                    void pending
                        .submit()
                        .then(
                            (response) => {
                                setErrors(response.errors ?? {})

                                if (response.errors) {
                                    focusesInvalidField.current = true
                                } else {
                                    setSaves((count) => count + 1)
                                }
                            },
                            () => {},
                        )
                        .finally(() => setSaving(false))
                }}
            >
                <Schema schema={schema} />
                <div className="fi-sc-actions">
                    {/* Not `disabled`, which would drop focus from the button while it saves. */}
                    <button
                        type="submit"
                        className="fi-btn"
                        aria-disabled={saving || undefined}
                    >
                        {submitLabel}
                    </button>
                    {/* Always rendered, so screen readers announce the text when it appears. */}
                    <p className="fi-fo-actions-message" role="status">
                        {saves > 0 ? 'Saved.' : ''}
                    </p>
                    <p className="fi-fo-actions-error" role="alert">
                        {failure ?? ''}
                    </p>
                </div>
            </form>
        </FormContext.Provider>
    )
}

/** What the form shows when sending its changes fails with `error`. */
function failureMessage(error: unknown): string {
    // Laravel's status for a CSRF token that expired with the session.
    if (error instanceof MethodError && error.status === 419) {
        return 'This page has expired. Reload it to continue.'
    }

    if (refused(error)) {
        return "Your changes couldn't be applied. Check them and try again."
    }

    return "Your changes couldn't be sent. Check your connection and try again."
}
