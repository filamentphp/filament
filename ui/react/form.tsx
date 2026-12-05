import { useForm } from '@inertiajs/react'
import { createContext, useContext, useEffect, useRef, useState } from 'react'

import type {
    FormProps,
    FormValue,
    MethodResponse,
    Page,
    SchemaComponent,
} from '../core/contract'
import { callMethod, MethodsUrlContext } from './call-method'
import { mergeSavedState } from './merge-saved-state'
import { replaceNodes } from './replace-nodes'
import { Schema } from './schema'

interface FormContextValue {
    values: Record<string, FormValue>
    setValue: (name: string, value: FormValue) => void
    errors: Partial<Record<string, string>>
    /** Adds the field `name` to the changes whose hooks run with the next request. */
    markUpdated: (name: string) => void
    /**
     * Runs the method `method` of the component `key` inside the form, with
     * the form's values and pending changes, and resolves to its result. The
     * form sets each value the server changed that the user hasn't changed
     * since, and renders again when the server sends a schema or nodes.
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
 * A form from a page's schema: it holds its fields' values, renders its
 * `schema` again when a live field changes, and submits the values to `action`.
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
    // The fields changed since the last request, in the order of their last
    // change, with a count that tells a later change from the one a request sent.
    const pending = useRef(new Map<string, number>())
    const changes = useRef(0)
    const [flushing, setFlushing] = useState(false)
    const queue = useRef<Promise<unknown>>(Promise.resolve())
    // Aborted when the form unmounts, so a pending submit doesn't post.
    const mounted = useRef(new AbortController())
    const [schema, setSchema] = useState(initialSchema)
    // The last request started, and the last whose render applied.
    const started = useRef(0)
    const rendered = useRef(0)
    const focusesInvalidField = useRef(false)
    // The form's values now, which every change sets through `setValues`.
    const latestValues = useRef(form.data)

    // Sets the form's values at once, so a request that starts before React
    // renders sends them.
    const setValues = (values: Record<string, FormValue>) => {
        latestValues.current = values
        form.setData(values)
    }

    useEffect(() => {
        const controller = new AbortController()
        mounted.current = controller

        return () => controller.abort()
    }, [])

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
        rendered.current = started.current
        setSchema(saved.schema ?? [])
    }

    // Runs a method with the form's values and the pending changes, sets the
    // values the server changed that the user hasn't changed since, and
    // resolves to the response and the form's values with those changes.
    // Requests run one at a time, as Livewire's do, so each sends the pending
    // changes only once and renders apply in order. One aborted while it
    // waits doesn't run. One aborted after it was sent still finishes and
    // applies its changes, since the server ran its hooks, and then rejects.
    const run = <Result,>(
        key: string,
        method: string,
        args: Record<string, unknown>,
        signal: AbortSignal,
    ) => {
        const task = queue.current.then(() => {
            signal.throwIfAborted()

            return send<Result>(key, method, args, signal)
        })
        queue.current = task.catch(() => {})

        return task
    }

    const send = async <Result,>(
        key: string,
        method: string,
        args: Record<string, unknown>,
        signal: AbortSignal,
    ) => {
        const sent = latestValues.current
        const updated = [...pending.current]
        const request = ++started.current
        // Only unmounting or a request that hangs ends it, since the server
        // runs its hooks once it's sent. `AbortSignal.any()` is newer than the
        // browsers the build targets, so the signals are combined by hand.
        const controller = new AbortController()
        const abort = () => controller.abort()
        const timeout = setTimeout(abort, 30_000)
        mounted.current.signal.addEventListener('abort', abort, { once: true })

        let response: MethodResponse<Result>

        try {
            response = await callMethod<Result>(
                methodsUrl,
                {
                    component: `${schemaKey}.${key}`,
                    method,
                    arguments: args,
                    state: sent,
                    updated: updated.map(([name]) => name),
                },
                controller.signal,
            )
        } finally {
            clearTimeout(timeout)
            mounted.current.signal.removeEventListener('abort', abort)
        }

        // The hooks of the changes it sent ran, unless the field changed again.
        for (const [name, change] of updated) {
            if (pending.current.get(name) === change) {
                pending.current.delete(name)
            }
        }

        const values = mergeSavedState(
            latestValues.current,
            sent,
            response.state ?? {},
        )

        if (response.state) {
            setValues(values)
        }

        // A render older than the last one applied, or than a saved state the
        // form loaded since, is dropped.
        if (
            request >= rendered.current &&
            (response.schema || response.nodes)
        ) {
            rendered.current = request

            if (response.schema) {
                setSchema(response.schema)
            } else if (response.nodes) {
                const nodes = response.nodes
                setSchema((current) => replaceNodes(current, nodes))
            }
        }

        signal.throwIfAborted()

        return { response, values }
    }

    const submit = (submitted: Record<string, FormValue>) => {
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
                markUpdated: (name) => {
                    pending.current.delete(name)
                    pending.current.set(name, ++changes.current)
                },
                call: async <Result,>(
                    key: string,
                    method: string,
                    args: Record<string, unknown>,
                    signal: AbortSignal,
                ) =>
                    (await run<Result>(key, method, args, signal)).response
                        .result,
            }}
        >
            {/* Filament validates on the server, so the browser's own checks stay off. */}
            <form
                ref={element}
                className="fi-fo"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault()

                    if (form.processing || flushing) {
                        return
                    }

                    if (pending.current.size === 0) {
                        submit(latestValues.current)

                        return
                    }

                    // Run the pending hooks first, so the values they set are
                    // saved, then submit the form's values with their changes.
                    // A field the user changes meanwhile is sent again. When a
                    // request fails, the form submits without the changes.
                    setFlushing(true)
                    const signal = mounted.current.signal
                    void (async () => {
                        let values = latestValues.current

                        try {
                            for (
                                let attempt = 0;
                                attempt < 3 && pending.current.size > 0;
                                attempt++
                            ) {
                                const last = [...pending.current.keys()].at(-1)!
                                ;({ values } = await run(
                                    last,
                                    'afterStateUpdated',
                                    {},
                                    signal,
                                ))
                            }
                        } catch {
                            values = latestValues.current
                        }

                        if (signal.aborted) {
                            return
                        }

                        setFlushing(false)
                        submit(values)
                    })()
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
                </div>
            </form>
        </FormContext.Provider>
    )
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
