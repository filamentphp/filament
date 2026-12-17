import { router } from '@inertiajs/react'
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
import { sameValue } from '../core/expression'
import { validationMessages } from '../core/object'
import { ButtonScopeContext } from './action'
import { callMethod, MethodsUrlContext } from './call-method'
import {
    fieldErrors,
    revealInvalidControl,
    submittedValues,
} from './direct-submit'
import { FormFooter } from './footer-action'
import {
    blocksResubmission,
    failureMessage,
    FormUpdates,
    hasValidationErrors,
    mergeReloadedState,
    outcomeMessage,
    resetFormValues,
    type WriteOptions,
} from './form-updates'
import { withAttributes } from './input-attributes'
import { replaceNodes } from './replace-nodes'
import { Schema } from './schema'
import {
    fieldNames,
    htmlMessageNames,
    reconcileValues,
    shownValues,
} from './schema-values'
import {
    firstSubmitAction,
    FormTargetsContext,
    submitters,
    useFormTarget,
} from './form-targets'
import { unknownOutcome } from './method-error'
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
    trigger?: HTMLElement | null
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

/** Reveal inline errors and invalid controls, then focus the first invalid control. */
export function revealInvalidFields(
    form: HTMLFormElement,
    shouldFocus: () => boolean,
) {
    const targets = formElements<HTMLElement>(
        form,
        '[aria-invalid="true"], [data-fi-error-for]',
    )
    const reveals: Promise<void>[] = []

    for (const target of targets) {
        target.dispatchEvent(
            new CustomEvent('filament:reveal', {
                bubbles: true,
                detail: reveals,
            }),
        )
    }

    let cancelled = false

    void Promise.all(reveals).then(() => {
        if (cancelled || !shouldFocus()) return

        for (const invalid of targets) {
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
    beginSlotRead: () => (slot?: SchemaComponent) => void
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

interface FormContentProps
    extends
        Pick<SchemaFormProps, 'extraAttributes' | 'schema' | 'layout'>,
        Pick<
            FormHTMLAttributes<HTMLFormElement>,
            'onInvalidCapture' | 'onInputCapture' | 'onSubmit'
        > {
    element: RefObject<HTMLFormElement | null>
    submitAction?: SchemaComponent[]
    direct?: string
    status?: string
    formErrors?: string[]
    failure?: string | null
}

function FormContent({
    element,
    extraAttributes,
    schema,
    layout,
    submitAction,
    direct,
    status,
    formErrors = [],
    failure,
    onSubmit,
    onInvalidCapture,
    onInputCapture,
}: FormContentProps) {
    const { componentKey, errors, submitting, values } = useFieldState()!
    const targets = useContext(FormTargetsContext)!
    const formSubmitter = useRef<HTMLElement | null>(null)
    useFormTarget(componentKey, element)

    const htmlMessageFields = useMemo(() => htmlMessageNames(schema), [schema])
    const [inlineErrors, setInlineErrors] = useState<Set<string>>()
    // Match rendered fields by name: an HTML message's text can differ from the server's error.
    useLayoutEffect(() => {
        if (!direct || !Object.keys(errors).length) return
        const displayed = formElements<HTMLElement>(
            element.current!,
            '[data-fi-error-for]',
        )
        setInlineErrors(
            new Set(
                Array.from(displayed, (field) => field.dataset.fiErrorFor!),
            ),
        )
    }, [direct, element, errors, schema, values])

    const messages = new Map<string, readonly [string, boolean]>()
    for (const message of formErrors)
        messages.set(`false:${message}`, [message, false])
    for (const [name, error] of Object.entries(errors)) {
        if (direct && inlineErrors?.has(name)) continue
        const html = htmlMessageFields.has(name)
        for (const message of validationMessages(error)) {
            messages.set(`${html}:${message}`, [message, html])
        }
    }
    const feedback = (
        <>
            {!direct && (
                <p className="fi-fo-actions-message" role="status">
                    {status}
                </p>
            )}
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
    const submit = submitAction && (
        <ButtonScopeContext.Provider
            value={{ formSubmitter, className: 'fi-fo-submit' }}
        >
            <Schema unwrapped schema={submitAction} />
        </ButtonScopeContext.Provider>
    )

    return (
        <form
            {...withAttributes(extraAttributes, {
                className: 'fi-fo',
                ...(direct
                    ? { action: direct, method: 'post' }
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
            <button
                type="submit"
                hidden
                disabled={submitting}
                onClick={(event) => {
                    event.preventDefault()
                    if (submitAction) return formSubmitter.current?.click()
                    const primary = targets.submitActions.get(componentKey)
                    if (primary) return primary.click()
                    const key = targets.schema
                        ? firstSubmitAction(
                              targets.schema,
                              componentKey,
                              schema,
                          )
                        : firstSubmitAction(schema, componentKey)
                    if (key) targets.submitActions.get(key)?.click()
                }}
            />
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
export function Form({
    componentKey,
    submitDirectly,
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
    const { getBlock, block, directPending, setDirectPending } =
        useContext(FormTargetsContext)!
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
    const [updatedSchema, setSchema] = useState(initialSchema)
    const schema = submitDirectly ? initialSchema : updatedSchema
    const { body, footer, submitAction } = useMemo(() => {
        let footer: SchemaComponent | undefined
        let submitAction: SchemaComponent[] | undefined
        if (submitActionLabel != null) {
            submitAction = [
                {
                    type: 'button',
                    key: `${componentKey}.submit`,
                    props: { label: submitActionLabel, submit: true },
                },
            ]
        }
        let end = schema.length
        while (end) {
            const node = schema[end - 1]
            if (node.hidden || node.type !== 'slot') break
            if (node.props.slot === 'modalFooter') footer = node
            else if (node.props.slot === 'submitAction')
                submitAction = node.schema
            else break
            end--
        }
        return {
            body: end === schema.length ? schema : schema.slice(0, end),
            footer,
            submitAction,
        }
    }, [schema, componentKey, submitActionLabel])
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
    const slotReads = useRef(new Set<Record<string, SchemaComponent>[]>())
    const names = useMemo(() => fieldNames(schema), [schema])
    const shown = useMemo(() => shownValues(values, names), [values, names])
    const blocked =
        status === 'saving' ||
        !!submissionBlock ||
        !!(submitDirectly && directPending)

    useLayoutEffect(() => {
        if (!submitDirectly) return
        latestSchema.current = initialSchema
        if (sameValue(baseline.current, state)) return
        baseline.current = latestValues.current = state
        setValuesState(state)
        if (!submitting.current) setErrors({})
    }, [submitDirectly, state, initialSchema])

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
        if (submitDirectly || submissionBlock) return
        const created = new FormUpdates(
            {
                values: () => latestValues.current,
                schema: () => latestSchema.current,
                localItems,
                // Apply field corrections, such as clearing removed options,
                // before a queued submit reads the values.
                setValues: (next, schema, response, removedItem) =>
                    flushSync(() => {
                        // Reconcile first. If it fails, the editor must stay mounted to show the outcome.
                        setValues(next, schema)
                        if (response?.nodes) {
                            for (const patches of slotReads.current)
                                patches.push(response.nodes)
                        }
                        if (response) {
                            latestSurfaces.current = response.surfaces
                            setSurfaces(response.surfaces)
                        }
                        if (response?.submitted)
                            setResetVersion((version) => version + 1)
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
                clearFailure: () => setFailure(null),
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
    }, [send, componentKey, submissionBlock, submitDirectly])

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
                    form.ownerDocument.activeElement === request.trigger),
        )
    }, [errors])

    const passwordNames = useRef(new Set<string>())
    // An expression may hide a password field after the user edits it.
    useLayoutEffect(() => {
        if (!submitDirectly) return
        for (const input of formElements<HTMLInputElement>(
            element.current!,
            'input[type="password"][name], input[data-slot="password-input-control"][name]',
        )) {
            passwordNames.current.add(input.name)
        }
    }, [submitDirectly, schema, values])

    const fields: FieldState = {
        componentKey,
        submitting: blocked,
        values,
        shownValues: shown,
        errors,
        setValue: (name, value) => {
            setValues(
                { ...latestValues.current, [name]: value },
                submitDirectly ? schema : latestSchema.current,
            )
            const pending = updates.current
            if (!pending) return

            const batch = pending.changed(name)
            return () => {
                // The form shows the failure.
                pending.update(batch).catch(() => {})
            }
        },
    }

    if (submitDirectly) {
        if (!methodsUrl)
            throw new Error('Direct submission requires a page URL.')

        const submit = (form: HTMLFormElement) => {
            if (submitting.current || blocked) return
            const submitter = submitters.get(form)
            if (Object.keys(submitter?.arguments ?? {}).length) {
                setFailure(
                    'Direct form submissions do not support action arguments.',
                )
                return
            }
            const retain = submitter?.resetFormAfterSubmit
            const data = submittedValues(form, latestValues.current)
            const payload = { ...data }
            for (const name of passwordNames.current) data[name] = null
            const sent = { ...latestValues.current, ...data }
            const focus = {
                focused: form.ownerDocument.activeElement,
                trigger: submitter?.trigger,
            }

            let awaitingResult = false
            let httpException = false
            router.post(methodsUrl, payload, {
                headers: {
                    'X-Filament-Form': encodeURIComponent(componentKey),
                },
                onStart: () => {
                    awaitingResult = true
                    pendingFocus.current = focus
                    submitting.current = true
                    setDirectPending(true)
                    setStatus('saving')
                    setFailure(null)
                    setValues(sent, schema)
                    passwordNames.current.clear()
                },
                onNetworkError: () => false,
                // Inertia can still call `onSuccess` for an error page after the redirect.
                onHttpException: () => {
                    httpException = true
                },
                onError: (messages) => {
                    if (httpException) return
                    awaitingResult = false
                    revealsInvalidFields.current = focus
                    setErrors(fieldErrors(messages))
                },
                onSuccess: () => {
                    if (httpException) return
                    awaitingResult = false
                    setErrors({})
                    if (!retain || !sameValue(baseline.current, state)) return
                    const reset = resetFormValues(
                        baseline.current,
                        sent,
                        retain,
                    )
                    setValues(
                        mergeReloadedState(latestValues.current, sent, reset),
                    )
                },
                onFinish: () => {
                    if (awaitingResult) {
                        setErrors({})
                        block(componentKey, unknownOutcome.message)
                    }
                    submitting.current = awaitingResult
                    setDirectPending(false)
                    setStatus('idle')
                },
            })
        }

        return (
            <MethodsUrlContext.Provider value={null}>
                <LocalFieldContext.Provider value={fields}>
                    <FormContent
                        extraAttributes={extraAttributes}
                        schema={body}
                        layout={layout}
                        submitAction={submitAction}
                        element={element}
                        direct={methodsUrl}
                        failure={submissionBlock?.message ?? failure}
                        onInvalidCapture={revealInvalidControl}
                        onInputCapture={() => {
                            pendingFocus.current = null
                        }}
                        onSubmit={(event) => submit(event.currentTarget)}
                    />
                </LocalFieldContext.Provider>
            </MethodsUrlContext.Provider>
        )
    }

    return (
        <FormContext.Provider
            value={{
                ...fields,
                resetVersion,
                beginSlotRead: () => {
                    // A partial render may target a child that only appears in the incoming slot.
                    const patches: Record<string, SchemaComponent>[] = []
                    slotReads.current.add(patches)
                    return (slot) => {
                        slotReads.current.delete(patches)
                        if (!slot?.key) return
                        let content = [slot]
                        for (const nodes of patches)
                            content = replaceNodes(content, nodes)
                        latestSchema.current = replaceNodes(
                            latestSchema.current,
                            { [slot.key]: content[0] },
                        )
                        setSchema(latestSchema.current)
                    }
                },
                currentValues,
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
                applyingChange: (name) => updates.current?.applyingChange(name),
                reportFailure: setFailure,
                flushChanges: () => {
                    // The form shows the failure.
                    updates.current?.update().catch(() => {})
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
                    submitAction={submitAction}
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
