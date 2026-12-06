import { useForm } from '@inertiajs/react'
import { createContext, useContext, useEffect, useRef, useState } from 'react'

import type {
    FormProps,
    FormValue,
    Page,
    SchemaComponent,
} from '../core/contract'
import { callMethod, MethodError, MethodsUrlContext } from './call-method'
import { FormUpdates, mergeSavedState, refused } from './form-updates'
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
     * Runs the method `method` of the component `key` inside the form, with
     * the form's values, and resolves to its result. Methods only read, so
     * they run alongside the form's updates.
     */
    call: <Result>(
        key: string,
        method: string,
        args: Record<string, unknown>,
        signal: AbortSignal,
    ) => Promise<Result>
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
 * A form from a page's schema: it holds its fields' values, sends their
 * changes to the server through {@link FormUpdates}, renders the `schema` it
 * gets back, and submits the values to `action`.
 */
export function Form({
    action,
    schemaKey,
    state,
    submitLabel,
    schema: initialSchema,
}: FormProps & { schema: SchemaComponent[] }) {
    const form = useForm<Record<string, FormValue>>(state)
    const methodsUrl = useContext(MethodsUrlContext)
    const element = useRef<HTMLFormElement>(null)
    const [flushing, setFlushing] = useState(false)
    const [failure, setFailure] = useState<string | null>(null)
    const [schema, setSchema] = useState(initialSchema)
    const focusesInvalidField = useRef(false)
    // The form's values now, which every change sets through `setValues`.
    const latestValues = useRef(form.data)

    // Sets the form's values at once, so a request that starts before React
    // renders sends them.
    const setValues = (values: Record<string, FormValue>) => {
        latestValues.current = values
        form.setData(values)
    }

    // Created when the form mounts and destroyed when it unmounts, so an
    // update can't apply to a form that's gone.
    const updates = useRef<FormUpdates | null>(null)

    const setData = form.setData

    useEffect(() => {
        const created = new FormUpdates(
            {
                values: () => latestValues.current,
                // Inertia keeps `setData` the same function for the form's life.
                setValues: (values) => {
                    latestValues.current = values
                    setData(values)
                },
                send: (request, signal) =>
                    callMethod(
                        methodsUrl,
                        {
                            component: `${schemaKey}.${request.field}`,
                            method: 'afterStateUpdated',
                            arguments: {},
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
    }, [methodsUrl, schemaKey, setData])

    // Inertia keeps the form's own data when the page's props change, so after a save,
    // show the values the server stored, such as trimmed text, as the new defaults,
    // and the components it rendered for them. Only a save loads them: after a failed
    // submit, the user's unsaved edits stay, and so do fields edited while the save ran.
    const load = (
        submitted: Record<string, FormValue>,
        saved: SchemaComponent & { type: 'form' },
    ) => {
        form.setDefaults(saved.props.state)
        setValues(
            mergeSavedState(latestValues.current, submitted, saved.props.state),
        )
        if (updates.current?.saved(saved.props.state) ?? true) {
            setSchema(saved.schema ?? [])
        }
    }

    const submit = (submitted: Record<string, FormValue>) => {
        updates.current?.submitting()
        form.transform(() => submitted)
        form.post(action, {
            preserveScroll: true,
            // After a save, even when the stored values didn't change.
            onSuccess: (page) => {
                const saved = savedForm(
                    (page.props.page as Page | undefined)?.schema,
                    action,
                )

                if (saved) {
                    load(submitted, saved)
                }
            },
            onError: () => {
                focusesInvalidField.current = true
            },
        })
    }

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
    }, [form.errors])

    return (
        <FormContext.Provider
            value={{
                values: form.data,
                // A callback, so a dot in `name` isn't read as a path into nested data.
                setValue: (name, value) =>
                    setValues({ ...latestValues.current, [name]: value }),
                errors: form.errors,
                changed: (name) => updates.current?.changed(name),
                update: () => {
                    // The form shows the failure, and the changes wait for the next update.
                    updates.current?.update().catch(() => {})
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
                                component: `${schemaKey}.${key}`,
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

                    if (form.processing || flushing || !pending) {
                        return
                    }

                    if (!pending.hasPending) {
                        submit(latestValues.current)

                        return
                    }

                    // Send the changes first, so the values their hooks set are
                    // saved, then submit the form's values with them. When that
                    // fails, the form shows it and doesn't submit, since the
                    // hooks' values would be missing.
                    setFlushing(true)
                    void pending
                        .flush()
                        .then(submit, () => {})
                        .finally(() => setFlushing(false))
                }}
            >
                <Schema schema={schema} />
                <div className="fi-sc-actions">
                    {/* Not `disabled`, which would drop focus from the button while it saves. */}
                    <button
                        type="submit"
                        className="fi-btn"
                        aria-disabled={form.processing || flushing || undefined}
                    >
                        {submitLabel}
                    </button>
                    {/* Always rendered, so screen readers announce the text when it appears. */}
                    <p className="fi-fo-actions-message" role="status">
                        {form.recentlySuccessful ? 'Saved.' : ''}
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

/** The form that submits to `action` in a page's schema. */
function savedForm(
    schema: SchemaComponent[] | undefined,
    action: string,
): (SchemaComponent & { type: 'form' }) | undefined {
    for (const component of schema ?? []) {
        if (component.type === 'form' && component.props.action === action) {
            return component
        }

        const nested = savedForm(component.schema, action)

        if (nested) {
            return nested
        }
    }

    return undefined
}
