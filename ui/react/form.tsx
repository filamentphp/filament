import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react'
import { flushSync } from 'react-dom'
import DOMPurify from 'dompurify'

import type {
    FormProps,
    FormValue,
    MethodResponse,
    ModalSurfaceDefinition,
    SchemaComponent,
    SchemaLayout,
    SurfaceResponse,
} from '../core/contract'
import { Button } from './button'
import { sameValue } from '../core/expression'
import { validationMessages } from '../core/object'
import { callMethod, MethodsUrlContext } from './call-method'
import { FormFooter } from './footer-action'
import {
    blocksResubmission,
    failureMessage,
    FormUpdates,
    hasValidationErrors,
    outcomeMessage,
    type WriteOptions,
} from './form-updates'
import { withAttributes } from './input-attributes'
import { Schema } from './schema'
import {
    fieldNames,
    htmlMessageNames,
    reconcileValues,
    shownValues,
} from './schema-values'
import { FormTargetsContext, submitters, useFormTarget } from './form-targets'
import { SurfaceOwner } from './use-surface'
import {
    MethodTransportContext,
    SurfaceActivityContext,
} from './surface-context'

export type FormTransport = (
    request: Parameters<typeof callMethod>[1],
    signal?: AbortSignal,
    mode?: 'read' | 'isolated' | 'write',
    repeat?: boolean,
) => Promise<MethodResponse<unknown>>

export interface FormWriteOptions extends WriteOptions {
    menuTrigger?: HTMLElement | null
}

interface FocusRequest {
    focused: Element | null
    menuTrigger?: HTMLElement | null
}

/** Reveal invalid fields' disclosure ancestors before trying to focus the first one. */
export function revealInvalidFields(
    form: HTMLElement,
    shouldFocus: () => boolean,
) {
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
        if (cancelled || !shouldFocus()) return

        for (const invalid of invalidFields) {
            if (
                !form.contains(invalid) ||
                invalid.getAttribute('aria-invalid') !== 'true'
            ) {
                continue
            }

            invalid.focus()
            if (invalid.ownerDocument.activeElement === invalid) break
        }
    })

    return () => {
        cancelled = true
    }
}

interface FormContextValue {
    /** Changes when a successful submission reloads the form's input. */
    resetVersion: number
    componentKey: string
    submitting: boolean
    uploading: boolean
    beginUpload: () => (() => void) | undefined
    /** Includes edits made before React has rendered them. */
    currentValues: () => Record<string, FormValue>
    values: Record<string, FormValue>
    /**
     * The values that expressions read: those of the fields the form
     * renders, since the server withholds the others' and reads them as
     * `null`.
     */
    shownValues: Record<string, FormValue>
    applyingChange: FormUpdates['applyingChange']
    reportFailure: (message: string) => void
    /** Sends pending changes when an expression changes a server-rendered control. */
    flushChanges: () => void
    /** Sets a field and returns the live update for this batch of changes. */
    setValue: (name: string, value: FormValue) => (() => void) | undefined
    errors: Partial<Record<string, string | string[]>>
    /**
     * Runs the method `method` of the component at the absolute key `key`, with
     * the form's values, and resolves to its response. Methods only read, so
     * they run alongside the form's updates.
     */
    call: (
        key: string,
        method: string,
        methodArguments: Record<string, unknown>,
        signal: AbortSignal,
        mode?: 'read' | 'isolated',
    ) => Promise<MethodResponse>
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
        options?: FormWriteOptions,
    ) => Promise<MethodResponse<unknown>>
}

export const FormContext = createContext<FormContextValue | null>(null)

type FieldState = Pick<
    FormContextValue,
    | 'componentKey'
    | 'submitting'
    | 'values'
    | 'shownValues'
    | 'errors'
    | 'setValue'
>

// Local fields participate in expressions without exposing their values to component methods.
export const LocalFieldContext = createContext<FieldState | null>(null)

export function useFieldState() {
    const form = useContext(FormContext)
    const local = useContext(LocalFieldContext)

    return local ?? form
}

export function useFormContext(): FormContextValue {
    const form = useContext(FormContext)

    if (!form) {
        throw new Error('Filament fields must be inside a form.')
    }

    return form
}

export interface SchemaFormProps extends FormProps {
    componentKey: string
    schema: SchemaComponent[]
    layout?: SchemaLayout
    surfaces?: Record<string, ModalSurfaceDefinition>
}

export const FormRendererContext = createContext((props: SchemaFormProps) => (
    <SyncedForm {...props} />
))

export function Form(props: SchemaFormProps) {
    const render = useContext(FormRendererContext)

    return render(props)
}

/**
 * A form from a page's schema, addressed by its absolute key `componentKey`: it
 * holds its fields' values by state path, sends their changes to the server
 * through {@link FormUpdates}, renders the `schema` it gets back, and submits
 * through its `submit` method.
 */
function SyncedForm({
    componentKey,
    extraAttributes,
    state,
    localItems,
    submitActionLabel,
    schema: initialSchema,
    layout,
    surfaces: initialSurfaces,
}: SchemaFormProps) {
    const methodsUrl = useContext(MethodsUrlContext)
    const inheritedTransport = useContext(MethodTransportContext)
    const activity = useContext(SurfaceActivityContext)
    const { primarySubmitters, getBlock, block } = useContext(FormTargetsContext)!
    const submissionBlock = getBlock(componentKey)
    const send = useMemo<FormTransport>(
        () =>
            inheritedTransport ??
            ((request, signal) =>
                callMethod(
                    methodsUrl,
                    request.component === componentKey
                        ? request
                        : { ...request, form: componentKey },
                    signal,
                )),
        [inheritedTransport, methodsUrl, componentKey],
    )
    const element = useRef<HTMLFormElement>(null)
    const [values, setValuesState] = useState(state)
    const [errors, setErrors] = useState<
        Partial<Record<string, string | string[]>>
    >({})
    const [formErrors, setFormErrors] = useState<string[]>([])
    const invalidAction = useRef<string | null>(null)
    const [status, setStatus] = useState<'idle' | 'saving' | 'saved'>('idle')
    const uploads = useRef(0)
    const submitting = useRef(false)
    const [uploading, setUploading] = useState(false)
    const [failure, setFailure] = useState<string | null>(null)
    const [schema, setSchema] = useState(initialSchema)
    const last = schema.at(-1)
    const footer =
        last?.type === 'slot' && last.props.slot === 'modalFooter'
            ? last
            : undefined
    const body = useMemo(
        () => (footer ? schema.filter((node) => node !== footer) : schema),
        [schema, footer],
    )
    const revealsInvalidFields = useRef<FocusRequest | null>(null)
    const pendingFocus = useRef<FocusRequest | null>(null)
    const [resetVersion, setResetVersion] = useState(0)
    const [surfaces, setSurfaces] = useState(initialSurfaces)
    const latestSurfaces = useRef(initialSurfaces)
    // The form's values now, which every change sets through `setValues`.
    const latestValues = useRef(state)
    const currentValues = useCallback(() => latestValues.current, [])
    const baseline = useRef(state)
    const latestSchema = useRef(initialSchema)
    const names = useMemo(() => fieldNames(schema), [schema])
    const shown = useMemo(() => shownValues(values, names), [values, names])
    const htmlMessageFields = useMemo(() => htmlMessageNames(schema), [schema])
    // A custom layout can omit a field even when it's present in the schema.
    // Each message is `[text, isHtml]`, once per distinct pair.
    const messages = [
        ...new Map(
            [
                ...formErrors.map((message) => [message, false] as const),
                ...Object.entries(errors).flatMap(([name, error]) =>
                    validationMessages(error).map(
                        (message) =>
                            [message, htmlMessageFields.has(name)] as const,
                    ),
                ),
            ].map((entry) => [`${entry[1]}:${entry[0]}`, entry]),
        ).entries(),
    ]
    const blocked = status === 'saving' || !!submissionBlock

    useEffect(() => {
        latestSurfaces.current = initialSurfaces
        setSurfaces(initialSurfaces)
    }, [initialSurfaces])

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

    useFormTarget(componentKey, element)

    useEffect(() => {
        activity?.dirty(
            baseline,
            () => !sameValue(latestValues.current, baseline.current),
        )
        return () => {
            activity?.dirty(baseline, null)
        }
    }, [activity, componentKey])

    useEffect(() => {
        if (submissionBlock) return
        const created = new FormUpdates(
            {
                values: () => latestValues.current,
                schema: () => latestSchema.current,
                localItems,
                // Apply field corrections, such as clearing removed options,
                // before a queued submit reads the values.
                setValues: (next, schema, response, removedItem) =>
                    flushSync(() => {
                        if (response) {
                            latestSurfaces.current = response.surfaces
                            setSurfaces(response.surfaces)
                        }
                        if (response?.submitted)
                            setResetVersion((version) => version + 1)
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
                send: (request, signal, repeat) =>
                    send(
                        {
                            component: request.component ?? componentKey,
                            method: request.method,
                            arguments: request.arguments ?? {},
                            state: request.state,
                            updated: request.updated,
                            old: request.old,
                        },
                        signal,
                        'write',
                        repeat,
                    ),
                failed: (error) => setFailure(failureMessage(error)),
                succeeded: () => setFailure(null),
                beginWrite: activity?.beginWrite,
                hasSurfaces: () => latestSurfaces.current !== undefined,
            },
            latestValues.current,
        )
        updates.current = created

        return () => {
            updates.current = null
            created.destroy()
        }
    }, [send, componentKey, submissionBlock])

    useEffect(() => {
        if (status !== 'saved') {
            return
        }

        const timer = setTimeout(() => setStatus('idle'), 2000)

        return () => clearTimeout(timer)
    }, [status])

    useEffect(() => {
        const request = revealsInvalidFields.current
        revealsInvalidFields.current = null
        if (!request || request !== pendingFocus.current) return

        const form = element.current
        if (!form) return

        return revealInvalidFields(
            form,
            () =>
                pendingFocus.current === request &&
                (form.ownerDocument.activeElement === request.focused ||
                    form.ownerDocument.activeElement === request.menuTrigger),
        )
    }, [errors])

    return (
        <FormContext.Provider
            value={{
                resetVersion,
                componentKey,
                currentValues,
                submitting: blocked,
                uploading,
                beginUpload: () => {
                    if (submitting.current || submissionBlock) return
                    uploads.current++
                    setUploading(true)

                    return () => {
                        uploads.current--
                        if (!uploads.current) setUploading(false)
                    }
                },
                values,
                shownValues: shown,
                errors,
                applyingChange: (name) => updates.current?.applyingChange(name),
                reportFailure: setFailure,
                flushChanges: () => {
                    // The form shows the failure.
                    updates.current?.update().catch(() => {})
                },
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
                write: (key, method, methodArguments, options) => {
                    const pending = updates.current

                    if (!pending) {
                        return Promise.reject(
                            new Error('The form is no longer shown.'),
                        )
                    }

                    const focus = {
                        focused: document.activeElement,
                        menuTrigger: options?.menuTrigger,
                    }
                    pendingFocus.current = focus

                    return pending
                        .write(key, method, methodArguments, options)
                        .then((response) => {
                            if (
                                method === 'action' &&
                                blocksResubmission(response)
                            )
                                setFailure(null)
                            if (
                                response.errors ||
                                response.formErrors?.length ||
                                (method === 'action' &&
                                    invalidAction.current === key)
                            ) {
                                invalidAction.current =
                                    method === 'action' &&
                                    hasValidationErrors(response)
                                        ? key
                                        : null
                                setErrors(response.errors ?? {})
                                setFormErrors(response.formErrors ?? [])
                                revealsInvalidFields.current =
                                    hasValidationErrors(response) ? focus : null
                            }
                            return response
                        })
                },
                call: (
                    key: string,
                    method: string,
                    methodArguments: Record<string, unknown>,
                    signal: AbortSignal,
                    mode: 'read' | 'isolated' = 'read',
                ) =>
                    send(
                        {
                            component: key,
                            method,
                            arguments: methodArguments,
                            state: latestValues.current,
                        },
                        signal,
                        mode,
                    ),
            }}
        >
            <SurfaceOwner
                componentKey={componentKey}
                definitions={surfaces ?? {}}
                lifetime={String(resetVersion)}
            >
                {/* Filament validates on the server, so the browser's own checks stay off. */}
                <form
                    {...withAttributes(extraAttributes, {
                        className: 'fi-fo',
                    })}
                    ref={element}
                    noValidate
                    onInputCapture={() => {
                        pendingFocus.current = null
                    }}
                    onSubmit={(event) => {
                        event.preventDefault()
                        event.stopPropagation()

                        const pending = updates.current

                        if (
                            submitting.current ||
                            submissionBlock ||
                            uploads.current ||
                            !pending
                        ) {
                            return
                        }

                        // The server runs the pending changes' hooks, validates
                        // and saves in one request, which waits for the updates
                        // before it. When it fails, the form shows the failure.
                        const focus = {
                            focused:
                                event.currentTarget.ownerDocument.activeElement,
                        }
                        pendingFocus.current = focus
                        submitting.current = true
                        setStatus('saving')
                        const releaseSubmit =
                            activity?.beginSubmit(componentKey)
                        const submitter = submitters.get(event.currentTarget)
                        const retained = submitter?.resetFormAfterSubmit
                        void pending
                            .submit(
                                submitter?.arguments,
                                retained && {
                                    retain: retained,
                                    state,
                                    schema: initialSchema,
                                    surfaces: initialSurfaces,
                                },
                            )
                            .then(
                                (response) => {
                                    const stop = blocksResubmission(response)
                                    submitting.current =
                                        !!response.savedWithoutReload || stop
                                    invalidAction.current = null
                                    setErrors(response.errors ?? {})
                                    setFormErrors(response.formErrors ?? [])

                                    if (response.outcome) {
                                        const message = outcomeMessage(response)
                                        if (stop) block(componentKey, message!)
                                        else setFailure(message)
                                        activity?.completed(
                                            componentKey,
                                            response,
                                        )
                                        setStatus('idle')
                                    } else if (response.savedWithoutReload) {
                                        block(
                                            componentKey,
                                            "Changes saved, but the form couldn't refresh. Reload the page before making more changes.",
                                        )
                                        baseline.current = latestValues.current
                                        setStatus('idle')
                                    } else if (hasValidationErrors(response)) {
                                        revealsInvalidFields.current = focus
                                        setStatus('idle')
                                    } else {
                                        if (response.submitted) {
                                            baseline.current =
                                                response.submitted.state
                                            activity?.completed(
                                                componentKey,
                                                response as SurfaceResponse,
                                                !!retained,
                                            )
                                        }
                                        setStatus('saved')
                                    }
                                },
                                () => {
                                    submitting.current = false
                                    setStatus('idle')
                                },
                            )
                            .finally(releaseSubmit)
                    }}
                >
                    {/* Never let an implicit submit bypass the configured action's confirmation. */}
                    {submitActionLabel === null && (
                        <button
                            type="submit"
                            hidden
                            disabled={blocked}
                            onClick={(event) => {
                                event.preventDefault()
                                primarySubmitters.get(componentKey)?.click()
                            }}
                        />
                    )}
                    <Schema schema={body} layout={layout} />
                    <div className="fi-sc-actions">
                        {submitActionLabel !== null && (
                            <Button
                                type="submit"
                                disabled={blocked || uploading}
                                aria-busy={status === 'saving' || undefined}
                                focusableWhenDisabled
                            >
                                {submitActionLabel}
                            </Button>
                        )}
                        {/* Always rendered, so screen readers announce the text when it appears. */}
                        <p className="fi-fo-actions-message" role="status">
                            {status === 'saving'
                                ? 'Submitting…'
                                : status === 'saved'
                                  ? 'Saved.'
                                  : ''}
                        </p>
                        <div className="fi-fo-actions-error" role="alert">
                            {submissionBlock?.message ??
                                failure ??
                                messages.map(([key, [message, html]]) =>
                                    html ? (
                                        <div
                                            key={key}
                                            dangerouslySetInnerHTML={{
                                                __html: DOMPurify.sanitize(
                                                    message,
                                                ),
                                            }}
                                        />
                                    ) : (
                                        <div key={key}>{message}</div>
                                    ),
                                )}
                        </div>
                    </div>
                </form>
                {footer && !footer.hidden && footer.schema && (
                    <FormFooter form={componentKey} actions={footer.schema} />
                )}
            </SurfaceOwner>
        </FormContext.Provider>
    )
}
