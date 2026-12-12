import {
    createContext,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

import type {
    FormProps,
    FormValue,
    MethodResponse,
    SchemaComponent,
} from '../core/contract'
import { callMethod, MethodsUrlContext } from './call-method'
import { failureMessage, FormUpdates } from './form-updates'
import { replaceNodes } from './replace-nodes'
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
    setValue: (name: string, value: FormValue) => void
    errors: Partial<Record<string, string>>
    /** Adds the field `name` to the changes the form's next update sends. */
    changed: (name: string) => void
    /**
     * Sends the form's changes to the server, whose hooks run, sets each value
     * they changed that the user hasn't changed since, and renders the form
     * again. The form shows when it fails, and sends them again next time
     * unless the server refused them.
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
    submitActionLabel,
    schema: initialSchema,
    columns = 1,
}: FormProps & {
    componentKey: string
    schema: SchemaComponent[]
    columns?: number
}) {
    const methodsUrl = useContext(MethodsUrlContext)
    const element = useRef<HTMLFormElement>(null)
    const [values, setValuesState] = useState(state)
    const [errors, setErrors] = useState<Partial<Record<string, string>>>({})
    const [saving, setSaving] = useState(false)
    // Counts saves, so "Saved." shows for a while after each one.
    const [saves, setSaves] = useState(0)
    const [failure, setFailure] = useState<string | null>(null)
    const [schema, setSchema] = useState(initialSchema)
    const revealsInvalidFields = useRef(false)
    const pendingFocus = useRef<{ focused: Element | null } | null>(null)
    // The form's values now, which every change sets through `setValues`.
    const latestValues = useRef(state)
    const latestSchema = useRef(initialSchema)
    const names = useMemo(() => fieldNames(schema), [schema])
    const shown = useMemo(() => shownValues(values, names), [values, names])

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
                setValues,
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
                render: (rendered) => {
                    // Queued requests can finish before React renders again.
                    setValues(
                        latestValues.current,
                        'schema' in rendered
                            ? rendered.schema
                            : replaceNodes(
                                  latestSchema.current,
                                  rendered.nodes,
                              ),
                    )
                },
                failed: (error) => setFailure(failureMessage(error)),
                succeeded: () => setFailure(null),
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
                // A callback, so a dot in `name` isn't read as a path into nested data.
                setValue: (name, value) =>
                    setValues({ ...latestValues.current, [name]: value }),
                errors,
                changed: (name) => updates.current?.changed(name),
                update: () => {
                    // The form shows the failure, and the changes wait for the next update.
                    updates.current?.update().catch(() => {})
                },
                write: (key, method, methodArguments) => {
                    const pending = updates.current

                    if (!pending) {
                        return Promise.reject(
                            new Error('The form is no longer shown.'),
                        )
                    }

                    return pending.write(key, method, methodArguments)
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

                    if (saving || !pending) {
                        return
                    }

                    // The server runs the pending changes' hooks, validates
                    // and saves in one request, which waits for the updates
                    // before it. When it fails, the form shows the failure.
                    pendingFocus.current = {
                        focused:
                            event.currentTarget.ownerDocument.activeElement,
                    }
                    setSaving(true)
                    void pending
                        .submit()
                        .then(
                            (response) => {
                                setErrors(response.errors ?? {})

                                if (response.errors) {
                                    revealsInvalidFields.current = true
                                } else {
                                    setSaves((count) => count + 1)
                                }
                            },
                            () => {},
                        )
                        .finally(() => setSaving(false))
                }}
            >
                <Schema schema={schema} columns={columns} />
                <div className="fi-sc-actions">
                    {/* Not `disabled`, which would drop focus from the button while it saves. */}
                    <button
                        type="submit"
                        className="fi-btn"
                        aria-disabled={saving || undefined}
                    >
                        {submitActionLabel}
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
