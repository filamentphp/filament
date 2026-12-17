import {
    createContext,
    type FormHTMLAttributes,
    type RefObject,
    useCallback,
    useContext,
    useEffect,
    useLayoutEffect,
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
import { DirectForm, DirectSubmissionContext } from './direct-form'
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

// A named control can shadow the form's own DOM methods.
export function formElements<T extends Element = Element>(
    form: HTMLFormElement,
    selector: string,
) {
    return Element.prototype.querySelectorAll.call(
        form,
        selector,
    ) as NodeListOf<T>
}

/** Reveal invalid fields' disclosure ancestors before trying to focus the first one. */
export function revealInvalidFields(
    form: HTMLFormElement,
    shouldFocus: () => boolean,
) {
    const invalidFields = formElements<HTMLElement>(
        form,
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
                !Node.prototype.contains.call(form, invalid) ||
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

export function Form(props: SchemaFormProps) {
    const submission = useContext(DirectSubmissionContext)

    return submission ? (
        <DirectForm {...props} submission={submission} />
    ) : (
        <SyncedForm {...props} />
    )
}

// Enter must not fall through to another action when an expression hides the first.
function submitActionKey(
    schema: SchemaComponent[],
    target: string,
    enclosing?: string,
): string | undefined {
    for (const component of schema) {
        if (component.hidden) continue
        if (component.type === 'button') {
            const { submit } = component.props
            if (submit === target || (submit === true && enclosing === target))
                return component.key
        }
        if (component.schema) {
            const key = submitActionKey(
                component.schema,
                target,
                component.type === 'form' ? component.key : enclosing,
            )
            if (key) return key
        }
    }
}

interface FormContentProps
    extends
        Pick<
            SchemaFormProps,
            'extraAttributes' | 'schema' | 'layout' | 'submitActionLabel'
        >,
        Pick<
            FormHTMLAttributes<HTMLFormElement>,
            'onInvalidCapture' | 'onInputCapture' | 'onSubmit'
        > {
    element: RefObject<HTMLFormElement | null>
    busy: boolean
    status?: string
    formErrors?: string[]
    failure?: string | null
}

export function FormContent({
    element,
    extraAttributes,
    schema,
    layout,
    submitActionLabel,
    busy,
    status,
    formErrors = [],
    failure,
    onSubmit,
    onInvalidCapture,
    onInputCapture,
}: FormContentProps) {
    const direct = useContext(DirectSubmissionContext)
    const { componentKey, errors, submitting, values } = useFieldState()!
    const uploading = useContext(FormContext)?.uploading
    const { primarySubmitters } = useContext(FormTargetsContext)!
    useFormTarget(componentKey, element)

    const htmlMessageFields = useMemo(() => htmlMessageNames(schema), [schema])
    const [inline, setInline] = useState<Set<string>>()
    // Direct submissions only summarize errors not already shown beside a field.
    useLayoutEffect(() => {
        if (!direct || !Object.keys(errors).length) return
        const displayed = formElements(
            element.current!,
            '.fi-fo-field-wrp-error-message',
        )
        setInline(
            new Set(Array.from(displayed, (message) => message.textContent)),
        )
    }, [direct, element, errors, schema, values])

    const messages = new Map<string, readonly [string, boolean]>()
    for (const message of formErrors)
        messages.set(`false:${message}`, [message, false])
    for (const [name, error] of Object.entries(errors)) {
        const html = htmlMessageFields.has(name)
        for (const message of validationMessages(error)) {
            if (!inline?.has(message))
                messages.set(`${html}:${message}`, [message, html])
        }
    }
    const feedback = (
        <>
            <p className="fi-fo-actions-message" role="status">
                {status}
            </p>
            <div className="fi-fo-actions-error" role="alert">
                {failure ??
                    Array.from(messages, ([key, [message, html]]) =>
                        html ? (
                            <div
                                key={key}
                                dangerouslySetInnerHTML={{
                                    __html: DOMPurify.sanitize(message),
                                }}
                            />
                        ) : (
                            <div key={key}>{message}</div>
                        ),
                    )}
            </div>
        </>
    )
    const submit = submitActionLabel !== null && (
        <Button
            type="submit"
            disabled={submitting || uploading}
            aria-busy={busy || undefined}
            focusableWhenDisabled={!direct}
        >
            {submitActionLabel}
        </Button>
    )

    return (
        <form
            {...withAttributes(extraAttributes, {
                className: 'fi-fo',
                ...(direct
                    ? { action: direct.page.submitUrl, method: 'post' }
                    : { noValidate: true }),
            })}
            ref={element}
            onInputCapture={onInputCapture}
            onInvalidCapture={onInvalidCapture}
            onSubmit={(event) => {
                event.preventDefault()
                event.stopPropagation()
                onSubmit?.(event)
            }}
        >
            {/* Never let an implicit submit bypass the configured action's confirmation. */}
            {submitActionLabel === null && (
                <button
                    type="submit"
                    hidden
                    disabled={submitting}
                    onClick={(event) => {
                        event.preventDefault()
                        const primary = primarySubmitters.get(componentKey)
                        if (primary) return primary.click()
                        if (!direct) return
                        const key = submitActionKey(
                            direct.page.schema,
                            componentKey,
                        )
                        if (key)
                            event.currentTarget
                                .closest(
                                    '.fi-simple-page-content, .fi-page-content',
                                )
                                ?.querySelector<HTMLElement>(
                                    `[data-fi-action="${CSS.escape(key)}"]`,
                                )
                                ?.click()
                    }}
                />
            )}
            {direct && feedback}
            <Schema schema={schema} layout={layout} />
            {direct ? (
                submit
            ) : (
                <div className="fi-sc-actions">
                    {submit}
                    {feedback}
                </div>
            )}
        </form>
    )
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
    const { getBlock, block } = useContext(FormTargetsContext)!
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
                <FormContent
                    extraAttributes={extraAttributes}
                    element={element}
                    schema={body}
                    layout={layout}
                    submitActionLabel={submitActionLabel}
                    busy={status === 'saving'}
                    status={
                        status === 'saving'
                            ? 'Submitting…'
                            : status === 'saved'
                              ? 'Saved.'
                              : ''
                    }
                    failure={submissionBlock?.message ?? failure}
                    formErrors={formErrors}
                    onInputCapture={() => {
                        pendingFocus.current = null
                    }}
                    onSubmit={(event) => {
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
                />
                {footer && !footer.hidden && footer.schema && (
                    <FormFooter form={componentKey} actions={footer.schema} />
                )}
            </SurfaceOwner>
        </FormContext.Provider>
    )
}
