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
import { DisabledFieldsetContext } from './disclosure'
import { FormFooter } from './footer-action'
import { FormReview } from './form-review'
import {
    blocksResubmission,
    type EditReview,
    failureMessage,
    FormUpdates,
    hasValidationErrors,
    needsReview,
    outcomeMessage,
    replacedItems,
    unsavedEdits,
    type WriteOptions,
} from './form-updates'
import { withAttributes } from './input-attributes'
import { Modal } from './modal'
import { OperationScopeContext } from './operation-scope'
import { Schema } from './schema'
import {
    fieldNames,
    htmlMessageNames,
    reconcileValues,
    shownValues,
} from './schema-values'
import {
    FormTargets,
    FormTargetsContext,
    type Submitter,
    submitters,
} from './form-targets'
import { SurfaceOwner } from './use-surface'
import {
    MethodTransportContext,
    SurfaceActivityContext,
} from './surface-context'

interface DetachedDraft {
    componentKey: string
    state: Record<string, FormValue>
    schema: SchemaComponent[]
    saved: boolean
}

export type FormTransport = (
    request: Parameters<typeof callMethod>[1],
    signal?: AbortSignal,
    mode?: 'read' | 'isolated' | 'write',
    repeat?: boolean,
    unsavedDraft?: (response: MethodResponse) => DetachedDraft | undefined,
) => Promise<MethodResponse<unknown>>

export interface FormWriteOptions extends WriteOptions {
    menuTrigger?: HTMLElement | null
}

interface FocusRequest {
    focused: Element | null
    trigger?: HTMLElement | null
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
    recoverDraft: (draft: DetachedDraft) => void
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

// A local schema can bind fields without owning a second form or its write queue.
export const FieldStateContext = createContext<Pick<
    FormContextValue,
    'values' | 'errors' | 'setValue'
> | null>(null)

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
    extraAttributes,
    state,
    editBaseline,
    localItems,
    submitActionLabel,
    schema: initialSchema,
    layout,
    surfaces: initialSurfaces,
    detached,
}: FormProps & {
    componentKey: string
    schema: SchemaComponent[]
    layout?: SchemaLayout
    surfaces?: Record<string, ModalSurfaceDefinition>
    detached?: boolean
}) {
    const methodsUrl = useContext(MethodsUrlContext)
    const inheritedTransport = useContext(MethodTransportContext)
    const activity = useContext(SurfaceActivityContext)
    const { forms, primarySubmitters, setReviewing, getBlock, block } =
        useContext(FormTargetsContext)!
    const [draft, recoverDraft] = useState<DetachedDraft>()
    const submissionBlock = detached
        ? { message: undefined }
        : getBlock(componentKey)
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
    const submitButton = useRef<HTMLButtonElement>(null)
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
    const [review, setReview] = useState<EditReview>()
    const [reviewOpen, setReviewOpen] = useState(false)
    const [retry, setRetry] = useState<Submitter['retry']>()
    const unavailable = review?.reason === 'unavailable'
    const reviewing = needsReview(review)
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

    useEffect(() => {
        if (unavailable) {
            activity?.unavailable()
            return
        }
        const target = element.current
        if (target) forms.set(componentKey, target)
        activity?.dirty(
            baseline,
            () => !sameValue(latestValues.current, baseline.current),
        )
        return () => {
            if (forms.get(componentKey) === target) forms.delete(componentKey)
            activity?.dirty(baseline, null)
        }
    }, [forms, activity, componentKey, unavailable])

    useEffect(() => {
        if (!reviewing) return
        setReviewing(componentKey, true)
        return () => setReviewing(componentKey, false)
    }, [componentKey, setReviewing, reviewing])

    useEffect(() => {
        if (unavailable || submissionBlock) return
        const created = new FormUpdates(
            {
                values: () => latestValues.current,
                schema: () => latestSchema.current,
                localItems,
                editBaseline,
                onReview: (next) => {
                    setReview(next)
                    if (!next || next.reason) {
                        setRetry(undefined)
                        setReviewOpen(false)
                    }
                },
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
                        else if (
                            response?.editBaseline !== undefined &&
                            response.state
                        )
                            // Only newly revealed paths get an original value.
                            baseline.current = {
                                ...response.state,
                                ...baseline.current,
                            }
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
                            ...request,
                            component: request.component ?? componentKey,
                            arguments: request.arguments ?? {},
                        },
                        signal,
                        'write',
                        repeat,
                        ({ submitted, conflict }) => {
                            const state = latestValues.current
                            if (submitted) {
                                if (
                                    request.editBaseline === undefined &&
                                    submitted.editBaseline === undefined
                                )
                                    return
                                const sent = request.state
                                const replaced = replacedItems(
                                    sent,
                                    submitted.state,
                                    submitted.schema,
                                )
                                if (
                                    !unsavedEdits(
                                        state,
                                        sent,
                                        submitted.state,
                                        replaced,
                                    ).length
                                )
                                    return
                            } else if (
                                !conflict ||
                                conflict.reason === 'unavailable'
                            )
                                return

                            return {
                                componentKey,
                                state,
                                schema: latestSchema.current,
                                saved: !!submitted,
                            }
                        },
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
    }, [send, componentKey, unavailable, submissionBlock])

    useEffect(() => {
        if (status !== 'saved') {
            return
        }

        const timer = setTimeout(() => setStatus('idle'), 2000)

        return () => clearTimeout(timer)
    }, [status])

    // Reveal invalid fields' disclosure ancestors before trying to focus them.
    useEffect(() => {
        const request = revealsInvalidFields.current
        revealsInvalidFields.current = null
        if (!request || request !== pendingFocus.current) return

        const form = element.current
        if (!form) return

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
                pendingFocus.current !== request ||
                (form.ownerDocument.activeElement !== request.focused &&
                    form.ownerDocument.activeElement !== request.trigger)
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

    if (unavailable) {
        return (
            <div className="fi-fo" role="alert">
                <div className="fi-fo-review">
                    <h2>Record unavailable</h2>
                    <p>
                        <bdi>
                            You can no longer view or save this record. Nothing
                            was saved.
                        </bdi>
                    </p>
                </div>
            </div>
        )
    }

    return (
        <FormContext.Provider
            value={{
                resetVersion,
                componentKey,
                currentValues,
                recoverDraft,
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
                        trigger: options?.menuTrigger,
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
                ) => {
                    if (detached)
                        return Promise.reject(
                            new DOMException(
                                'The editor has closed.',
                                'AbortError',
                            ),
                        )
                    return send(
                        {
                            component: key,
                            method,
                            arguments: methodArguments,
                            state: latestValues.current,
                        },
                        signal,
                        mode,
                    )
                },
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
                            reviewing ||
                            submissionBlock ||
                            uploads.current ||
                            !pending
                        ) {
                            return
                        }

                        // The server runs the pending changes' hooks, validates
                        // and saves in one request, which waits for the updates
                        // before it. When it fails, the form shows the failure.
                        const submitter = submitters.get(event.currentTarget)
                        const focus = {
                            focused:
                                event.currentTarget.ownerDocument.activeElement,
                            trigger: submitter?.trigger,
                        }
                        pendingFocus.current = focus
                        submitting.current = true
                        setStatus('saving')
                        const releaseSubmit =
                            activity?.beginSubmit(componentKey)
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

                                    if (response.conflict) {
                                        setFailure(null)
                                        setStatus('idle')
                                        if (response.conflict.reason) return
                                        setRetry(
                                            submitter
                                                ? submitter.retry
                                                : {
                                                      label: 'Save changes',
                                                      target: () =>
                                                          submitButton.current,
                                                  },
                                        )
                                        setReviewOpen(
                                            pendingFocus.current === focus,
                                        )
                                    } else if (response.outcome) {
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
                                            if (pending.hasReview) {
                                                setStatus('idle')
                                                return
                                            }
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
                            disabled={blocked || reviewing}
                            onClick={(event) => {
                                event.preventDefault()
                                primarySubmitters.get(componentKey)?.click()
                            }}
                        />
                    )}
                    <Schema schema={body} layout={layout} />
                    {review && (
                        <FormReview
                            review={review}
                            schema={body}
                            values={shown}
                            original={baseline.current}
                            disabled={blocked || uploading}
                            open={reviewOpen}
                            onOpenChange={setReviewOpen}
                            retryLabel={retry?.label}
                            onRetry={() => {
                                const target = retry?.target()
                                if (target) {
                                    target.focus()
                                    if (!retry?.reopen) return target.click()
                                    if (retry.reopen(target)) return
                                }
                                setRetry(undefined)
                                setFailure(
                                    'The original action is no longer available. Choose an action on the form.',
                                )
                            }}
                            choose={(path, choice) =>
                                updates.current?.choose(path, choice)
                            }
                        />
                    )}
                    <div className="fi-sc-actions">
                        {submitActionLabel !== null && (
                            <Button
                                ref={submitButton}
                                type="submit"
                                disabled={blocked || reviewing || uploading}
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
                {!detached && footer && !footer.hidden && footer.schema && (
                    <FormFooter form={componentKey} actions={footer.schema} />
                )}
            </SurfaceOwner>
            {draft && (
                <Modal
                    open
                    heading={
                        draft.saved
                            ? 'You made more changes while saving'
                            : 'This record changed'
                    }
                    description={`${draft.saved ? 'Your earlier changes were saved.' : 'Nothing was saved.'} This editor is no longer available. Copy your latest edits before discarding the draft.`}
                    closeByEscaping={false}
                    closeByClickingAway={false}
                    closeButton={false}
                    width="4xl"
                >
                    <FormTargets active={false}>
                        <OperationScopeContext.Provider
                            value={{ disabled: true }}
                        >
                            <fieldset className="fi-surface-content" disabled>
                                <DisabledFieldsetContext.Provider value={true}>
                                    <Form
                                        {...draft}
                                        detached
                                        submitActionLabel={null}
                                    />
                                </DisabledFieldsetContext.Provider>
                            </fieldset>
                        </OperationScopeContext.Provider>
                    </FormTargets>
                    <div className="fi-modal-footer">
                        <Button
                            color="danger"
                            onClick={() => recoverDraft(undefined)}
                        >
                            Discard draft
                        </Button>
                    </div>
                </Modal>
            )}
        </FormContext.Provider>
    )
}
