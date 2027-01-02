import { router } from '@inertiajs/react'
import {
    createContext,
    type FormHTMLAttributes,
    type ReactNode,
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
    Notification,
    SchemaComponent,
    SchemaLayout,
    SurfaceResponse,
} from '../core/contract'
import { sameValue } from '../core/expression'
import { validationMessages } from '../core/object'
import { ButtonScopeContext } from './action'
import { navigationUrl } from './action-effects'
import { AgentWorkspaceContext, draftField } from './agent-context'
import { redirectWithNotifications } from './notification-queue'
import { Button } from './button'
import {
    callMethod,
    EmbeddedSchemaContext,
    MethodsUrlContext,
} from './call-method'
import { actionRequestId, recovered } from './action-receipt'
import {
    fieldErrors,
    revealInvalidControl,
    submittedValues,
} from './direct-submit'
import { DisabledFieldsetContext } from './disclosure'
import { FormFooter } from './footer-action'
import { GridItemContext } from './grid'
import { FormActionsContext, useFormActions } from './form-actions'
import { FormReview } from './form-review'
import {
    advanceBaseline,
    blocksResubmission,
    type EditReview,
    failureMessage as requestFailureMessage,
    FormUpdates,
    hasValidationErrors,
    isSubmitResponse,
    mergeReloadedState,
    needsReview,
    outcomeMessage,
    replacedItems,
    resetFormValues,
    unsavedEdits,
    type WriteOptions,
} from './form-updates'
import { withAttributes } from './input-attributes'
import { createLazyGroups, type LazyGroups } from './lazy-content'
import { Modal, modalFieldSelector } from './modal'
import { OperationScopeContext } from './operation-scope'
import { PanelIdContext } from './panel-id'
import { subscribeToForm } from './realtime'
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
    FormTargets,
    FormTargetsContext,
    type Submitter,
    submitters,
    useFormTarget,
} from './form-targets'
import { unknownOutcome } from './method-error'
import { closeNotification, sendNotification } from './notification-queue'
import { useTranslations } from './translations'
import {
    guardUnsavedChanges,
    trackUnsavedInput,
    UnsavedChangesAlertsContext,
} from './unsaved-changes'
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

// Keep the rendered representation, including masking and visibility.
// A disabled fieldset prevents keyboard copying but not content editing.
function readOnlyDraft(container: HTMLElement | null) {
    if (!container) return
    const lockControls = () => {
        for (const control of container.querySelectorAll<HTMLElement>(
            'input, textarea, select, button, [contenteditable]',
        )) {
            if (
                control instanceof HTMLTextAreaElement ||
                (control instanceof HTMLInputElement &&
                    ['text', 'email', 'url', 'tel', 'search'].includes(
                        control.type,
                    ))
            ) {
                if (!control.readOnly) control.readOnly = true
            } else if (control.isContentEditable) {
                control.contentEditable = 'false'
                control.tabIndex = 0
                control.setAttribute('aria-readonly', 'true')
            } else if (control.matches(':enabled')) {
                control.setAttribute('disabled', '')
            }
        }
    }

    lockControls()
    // Custom fields may mount their inputs asynchronously.
    const observer = new MutationObserver(lockControls)
    observer.observe(container, {
        childList: true,
        subtree: true,
        attributeFilter: ['contenteditable', 'disabled', 'readonly', 'type'],
    })
    return () => observer.disconnect()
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
    savesFormComponent?: boolean
    validationRoot?: RefObject<HTMLElement | null>
    retry?: Submitter['retry']
}

interface FocusRequest {
    focused: Element | null
    trigger?: HTMLElement | null
    validationRoot?: RefObject<HTMLElement | null>
    repeat?: boolean
    freshErrorKeys?: ReadonlySet<string>
}

// A named control can shadow the form's own DOM methods.
export function formElements<T extends Element = Element>(
    form: HTMLElement,
    selector: string,
) {
    return Element.prototype.querySelectorAll.call(
        form,
        selector,
    ) as NodeListOf<T>
}

/** Reveal inline errors and invalid controls, then focus the first invalid control. */
export function revealInvalidFields(
    form: HTMLElement,
    shouldFocus: () => boolean,
    freshErrorKeys?: ReadonlySet<string>,
    preferredRoot?: HTMLElement | null,
) {
    const errors = formElements<HTMLElement>(
        form,
        '[aria-invalid="true"], [data-fi-error-for], [data-fi-deferred-error]',
    )
    const matching = [...errors].filter((target) => {
        if (!freshErrorKeys) return true
        const deferred = target.dataset.fiDeferredError
        if (deferred)
            return JSON.parse(deferred).some((name: string) =>
                freshErrorKeys.has(name),
            )
        const name =
            target.closest<HTMLElement>('[data-fi-error-for]')?.dataset
                .fiErrorFor ?? target.getAttribute('name')
        return name != null && freshErrorKeys.has(name)
    })
    // Prefer the current step for repeated paths. A hook can reject a field on another step.
    const preferred =
        preferredRoot &&
        matching.filter((target) => preferredRoot.contains(target))
    const targets = preferred?.length ? preferred : matching
    const reveals: Promise<void>[] = []

    for (const target of targets) {
        // Independent disclosures can expand together, but sibling panels are mutually exclusive.
        const panel = target.closest('[data-fi-schema-panel]')
        if (panel && !panel.contains(targets[0])) continue
        target.dispatchEvent(
            new CustomEvent('filament:reveal', {
                bubbles: true,
                detail: reveals,
            }),
        )
    }

    let cancelled = false

    void Promise.all(reveals).then(() => {
        // An earlier field may still be loading. Its schema update resumes this request.
        const first = targets.find((target) =>
            target.matches('[aria-invalid="true"], [data-fi-deferred-error]'),
        )
        if (
            first?.hasAttribute('data-fi-deferred-error') &&
            !first.closest('[data-fi-schema-panel][hidden]')
        )
            return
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
    beginSlotRead: () => (slots?: SchemaComponent[]) => void
    /** Returns whether the form still had `expected` to replace. */
    installSchemaNode: (
        node: SchemaComponent,
        expected: SchemaComponent,
    ) => boolean
    componentKey: string
    submitting: boolean
    uploading: boolean
    beginUpload: () => (() => void) | undefined
    /** Includes edits made before React has rendered them. */
    currentValues: () => Record<string, FormValue>
    childDrafts: Set<() => boolean>
    recoverDraft: (draft: DetachedDraft) => void
    /** The explicit lazy loading groups that the form's header, body and footers share. */
    lazyGroups: LazyGroups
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
    setValue: (
        name: string,
        value: FormValue,
        debounce?: number,
    ) => (() => void) | undefined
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
        state?: Record<string, FormValue>,
        transport?: FormTransport,
        table?: WriteOptions['table'],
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
> & {
    /**
     * Runs the reading method `method` of the local field `field` through its
     * owner, such as a table searching a filter's options. Without it, fields
     * that load options from the server are disabled.
     */
    call?: (
        field: string,
        method: string,
        methodArguments: Record<string, unknown>,
        signal: AbortSignal,
    ) => Promise<unknown>
}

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
    children?: ReactNode
    body: SchemaComponent[]
    header?: SchemaComponent
    footer?: SchemaComponent
    submitAction?: SchemaComponent[]
    direct?: string
    status?: string
    saving: boolean
    formErrors?: string[]
    failure?: string | null
}

function FormContent({
    element,
    children,
    extraAttributes,
    schema,
    layout,
    body,
    header,
    footer,
    submitAction,
    direct,
    status,
    saving,
    formErrors = [],
    failure,
    onSubmit,
    onInvalidCapture,
    onInputCapture,
}: FormContentProps) {
    const t = useTranslations()
    const { componentKey, errors, submitting, values } = useFieldState()!
    const targets = useContext(FormTargetsContext)!
    const formSubmitter = useRef<HTMLElement | null>(null)
    useFormTarget(componentKey, element)

    const modalActions = useContext(FormActionsContext)
    const { context, navigation } = useFormActions()
    const owner = modalActions?.form === componentKey ? modalActions : context
    const { position } = owner
    const beforeLast = position?.usesFormActions && !position.last
    const showSubmit = !beforeLast && !position?.customSubmit

    const htmlMessageFields = useMemo(() => htmlMessageNames(schema), [schema])
    const [inlineErrors, setInlineErrors] = useState<Set<string>>()
    // The summary repeats only errors no field displays. Match rendered fields
    // by name: an HTML message's text can differ from the server's error.
    useLayoutEffect(() => {
        if (!Object.keys(errors).length) return
        const displayed = formElements<HTMLElement>(
            element.current!,
            '[data-fi-error-for]',
        )
        setInlineErrors(
            new Set(
                Array.from(displayed, (field) => field.dataset.fiErrorFor!),
            ),
        )
    }, [element, errors, schema, values])

    const messages = new Map<string, readonly [string, boolean]>()
    for (const message of formErrors)
        messages.set(`false:${message}`, [message, false])
    for (const [name, error] of Object.entries(errors)) {
        if (inlineErrors?.has(name)) continue
        const html = htmlMessageFields.has(name)
        for (const message of validationMessages(error)) {
            messages.set(`${html}:${message}`, [message, html])
        }
    }
    const feedback = (
        <>
            <p
                className={status ? 'fi-fo-actions-message' : 'fi-sr-only'}
                role="status"
            >
                {saving
                    ? t('filament-forms::form.submitting')
                    : status && <bdi>{status}</bdi>}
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
    const submit = showSubmit && submitAction && (
        <ButtonScopeContext.Provider
            value={{ formSubmitter, className: 'fi-fo-submit' }}
        >
            <Schema unwrapped schema={submitAction} />
        </ButtonScopeContext.Provider>
    )
    let actions = submit
    if (footer && !footer.hidden) {
        let items = footer.schema ?? []
        if (position?.usesFormActions) {
            items = items.filter((action) =>
                action.key === `${componentKey}.footer.cancel`
                    ? position.first && !position.customCancel
                    : position.last,
            )
        }
        if (items.length || submit) {
            actions = (
                <Schema schema={items} layout={footer.schemaLayout}>
                    {submit}
                </Schema>
            )
        }
    }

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
                // A partial native date or time reads as empty, so the server can't distinguish it from a clear.
                for (const input of formElements<HTMLInputElement>(
                    event.currentTarget,
                    'input:is([type="date"], [type="time"], [type="datetime-local"]):invalid',
                )) {
                    if (input.validity.badInput) {
                        input.reportValidity()
                        return
                    }
                }
                if (!beforeLast) onSubmit?.(event)
            }}
        >
            {/* Never let an implicit submit bypass the configured action's confirmation. */}
            <button
                type="submit"
                hidden
                disabled={submitting}
                onClick={(event) => {
                    event.preventDefault()
                    if (beforeLast) return
                    if (submitAction && showSubmit)
                        return formSubmitter.current?.click()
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
            {header && <Schema unwrapped schema={[header]} />}
            <FormActionsContext.Provider value={owner}>
                <Schema schema={body} layout={layout} />
            </FormActionsContext.Provider>
            {children}
            {navigation ? (
                <>
                    <div className="fi-sc-actions">
                        {!position?.first && navigation}
                        {actions}
                        {position?.first && navigation}
                    </div>
                    {!direct && feedback}
                </>
            ) : !direct && !footer && submit ? (
                <div className="fi-sc-actions">
                    {submit}
                    {feedback}
                </div>
            ) : (
                <>
                    {actions}
                    {!direct && feedback}
                </>
            )}
        </form>
    )
}

// Values of an item added since loading are discarded along with the item.
function withoutAddedItems(baseline: Record<string, FormValue>) {
    // A repeater's list holds its item keys. Multiple values have no paths beneath them.
    const lists = Object.entries(baseline).filter(
        (entry): entry is [string, FormValue[]] => Array.isArray(entry[1]),
    )
    return Object.fromEntries(
        Object.entries(baseline).filter(([path]) =>
            lists.every(
                ([list, items]) =>
                    !path.startsWith(`${list}.`) ||
                    items.includes(path.slice(list.length + 1).split('.')[0]),
            ),
        ),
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
    submitDirectly: direct,
    requiresRequestId,
    usesFreshDefaults,
    refreshPage,
    extraAttributes,
    state,
    editBaseline,
    baselineState,
    realtime,
    localItems,
    submitActionLabel,
    successNotification,
    failureNotification,
    schema: initialSchema,
    layout,
    surfaces: initialSurfaces,
    initialLoadedSchemas,
    detached,
}: SchemaFormProps & { detached?: boolean; initialLoadedSchemas?: string[] }) {
    const t = useTranslations()
    const latestTranslate = useRef(t)
    useLayoutEffect(() => {
        latestTranslate.current = t
    }, [t])
    const panel = useContext(PanelIdContext)
    const methodsUrl = useContext(MethodsUrlContext)
    const embedded = useContext(EmbeddedSchemaContext) !== null
    const submitDirectly = !embedded && direct
    const inheritedTransport = useContext(MethodTransportContext)
    const activity = useContext(SurfaceActivityContext)
    const {
        getBlock,
        block,
        directPending,
        setDirectPending,
        setFormBusy,
        refreshers,
    } = useContext(FormTargetsContext)!
    const [draft, recoverDraft] = useState<DetachedDraft>()
    const [lazyGroups] = useState(createLazyGroups)
    const submissionBlock = detached
        ? { message: undefined }
        : getBlock(componentKey)
    const element = useRef<HTMLFormElement>(null)
    const [closing, setClosing] = useState(false)
    useLayoutEffect(() => {
        if (closing) return readOnlyDraft(element.current)
    }, [closing])
    const cancelReload = useRef<(() => void) | undefined>(undefined)
    useEffect(() => () => cancelReload.current?.(), [])
    const reloadPage = useCallback(() => {
        if (!panel || !refreshPage) return
        cancelReload.current?.()
        router.reload({
            only: ['page'],
            onCancelToken: ({ cancel }) => {
                cancelReload.current = cancel
            },
        })
    }, [panel, refreshPage])
    const send = useMemo<FormTransport>(
        () =>
            inheritedTransport ??
            (async (request, signal, _, repeat, unsavedDraft) => {
                // A saved draft stays locked until its redirect leaves the page.
                const deferNotifications =
                    (!!requiresRequestId ||
                        !!usesFreshDefaults ||
                        !!refreshPage) &&
                    request.method === 'submit' &&
                    !repeat
                const response = await callMethod(
                    methodsUrl,
                    request.component === componentKey
                        ? request
                        : { ...request, form: componentKey },
                    signal,
                    undefined,
                    { deferNotifications },
                )
                if (!deferNotifications) return response

                const url = navigationUrl(response.actionSuccess?.redirectUrl)
                const saved =
                    response.submitted &&
                    !response.replacement &&
                    isSubmitResponse(response)
                if (!url || !saved) {
                    response.notifications?.forEach(sendNotification)
                    if (saved && !signal?.aborted) reloadPage()
                    return response
                }

                if (refreshPage && unsavedDraft?.(response)) {
                    response.notifications?.forEach(sendNotification)
                    if (response.submitted?.editBaseline) reloadPage()
                } else {
                    // The old document stays interactive until the destination loads.
                    const form = refreshPage && element.current
                    const lock = form && !form.inert
                    if (lock) form.inert = true
                    try {
                        await redirectWithNotifications(
                            url,
                            response.notifications,
                            signal,
                        )
                        // The notification handoff can time out before navigation finishes.
                        if (lock && !signal?.aborted) setClosing(true)
                    } finally {
                        if (lock) form.inert = false
                    }
                }

                // If navigation didn't happen, never replace the draft with a closing editor's empty refill.
                if (refreshPage && !response.submitted?.editBaseline)
                    return { result: response.result, savedWithoutReload: true }
                return { ...response, actionSuccess: undefined }
            }),
        [
            inheritedTransport,
            methodsUrl,
            componentKey,
            requiresRequestId,
            usesFreshDefaults,
            refreshPage,
            reloadPage,
        ],
    )
    const [values, setValuesState] = useState(state)
    const [errors, setErrors] = useState<
        Partial<Record<string, string | string[]>>
    >({})
    const [formErrors, setFormErrors] = useState<Record<string, string[]>>({})
    const invalidAction = useRef<string | null>(null)
    const [status, setStatus] = useState<
        'idle' | 'saving' | 'saved' | 'invalid'
    >('idle')
    const uploads = useRef(0)
    const submitting = useRef(false)
    const activeSubmitter = useRef<Submitter['setSubmitting'] | undefined>(
        undefined,
    )
    // A named submit button can live outside the form, even in another footer.
    useLayoutEffect(() => {
        if (status !== 'saving') return
        const notify = activeSubmitter.current
        notify?.(true)
        return () => notify?.(false)
    }, [status])
    const [uploading, setUploading] = useState(false)
    const [failure, setFailure] = useState<string | null>(null)
    const [subscription, setSubscription] = useState(realtime)
    const [stale, setStale] = useState<{ only?: string[]; scope?: string }>()
    const [offline, setOffline] = useState(false)
    const [review, setReview] = useState<EditReview>()
    const [reviewOpen, setReviewOpen] = useState(false)
    const [retry, setRetry] = useState<Submitter['retry']>()
    const unavailable = review?.reason === 'unavailable'
    const reviewing = needsReview(review)
    const [updatedSchema, setSchema] = useState(initialSchema)
    const [updatedLayout, setLayout] = useState(layout)
    const cell = useContext(GridItemContext)
    const [placement, setPlacement] =
        useState<MethodResponse['gridPlacement']>()
    const schema = submitDirectly ? initialSchema : updatedSchema
    const { modalFooter, ...content } = useMemo(() => {
        let header: SchemaComponent | undefined
        let footer: SchemaComponent | undefined
        let modalFooter: SchemaComponent | undefined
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
        const body = schema.filter((node) => {
            if (node.hidden || node.type !== 'slot') return true
            if (node.props.slot === 'header') header = node
            else if (node.props.slot === 'footer') footer = node
            else if (node.props.slot === 'modalFooter') modalFooter = node
            else if (node.props.slot === 'submitAction')
                submitAction = node.schema
            else return true
            return false
        })
        return {
            body,
            header,
            footer,
            modalFooter,
            submitAction: embedded ? undefined : submitAction,
        }
    }, [schema, componentKey, submitActionLabel, embedded])
    const revealsInvalidFields = useRef<FocusRequest | null>(null)
    const pendingFocus = useRef<FocusRequest | null>(null)
    const [resetVersion, setResetVersion] = useState(0)
    const [surfaces, setSurfaces] = useState(initialSurfaces)
    const latestSurfaces = useRef(initialSurfaces)
    // The form's values now, which every change sets through `setValues`.
    const latestValues = useRef(state)
    const currentValues = useCallback(() => latestValues.current, [])
    const baseline = useRef(baselineState ?? state)
    const [childDrafts] = useState(() => new Set<() => boolean>())
    const latestSchema = useRef(initialSchema)
    const loadedSchemas = useRef(new Set(initialLoadedSchemas))
    const slotReads = useRef(new Set<Record<string, SchemaComponent>[]>())

    function updateSchema(next: SchemaComponent[]) {
        if (next === latestSchema.current) return
        if (loadedSchemas.current.size) {
            const retained = new Set<string>()
            function visit(node: SchemaComponent) {
                if (node.hidden) return
                if (
                    node.key &&
                    !node.lazyLoaded &&
                    loadedSchemas.current.has(node.key)
                )
                    retained.add(node.key)
                node.schema?.forEach(visit)
            }
            next.forEach(visit)
            loadedSchemas.current = retained
        }
        // A removed field won't appear in the next validation scope. Keep non-field errors and deferred fields.
        const previous = latestSchema.current
        setErrors((errors) => {
            if (!Object.keys(errors).length) return errors
            const before = fieldNames(previous)
            const after = fieldNames(next)
            return Object.fromEntries(
                Object.entries(errors).filter(
                    ([name]) => !before.has(name) || after.has(name),
                ),
            )
        })
        latestSchema.current = next
        setSchema(next)
    }

    // Loaded fields must participate in subsequent patches and queued write checks.
    function installSchemaNode(
        node: SchemaComponent,
        expected?: SchemaComponent,
    ) {
        if (!node.key) return false
        const next = replaceNodes(
            latestSchema.current,
            { [node.key]: node },
            expected,
        )
        const installed = next !== latestSchema.current
        if (expected && installed) loadedSchemas.current.add(node.key)
        updateSchema(next)
        return installed
    }
    const names = useMemo(() => fieldNames(schema), [schema])
    const shown = useMemo(() => shownValues(values, names), [values, names])
    useLayoutEffect(() => {
        if (!cell || detached) return
        const current = placement === undefined ? cell.initial : placement
        cell.update({ placement: current ?? {}, values: shown })
    }, [cell, detached, placement, shown])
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
            panel,
        )
        latestValues.current = reconciled.values
        setValuesState(reconciled.values)
        updateSchema(nextSchema)
        for (const name of reconciled.changed) {
            updates.current?.changed(name)
        }
    }

    // Created when the form mounts and destroyed when it unmounts, so an
    // update can't apply to a form that's gone.
    const updates = useRef<FormUpdates | null>(null)

    const dirty = useCallback(
        () =>
            !sameValue(
                latestValues.current,
                withoutAddedItems(baseline.current),
            ),
        [],
    )
    useEffect(() => {
        if (unavailable) {
            activity?.unavailable()
            return
        }
        activity?.dirty(baseline, dirty)
        return () => {
            activity?.dirty(baseline, null)
        }
    }, [activity, componentKey, dirty, unavailable])

    useEffect(() => trackUnsavedInput(dirty), [dirty])

    const alerts = useContext(UnsavedChangesAlertsContext)
    const guarded = alerts.page && !activity && !detached
    useEffect(() => {
        if (!guarded) return
        return guardUnsavedChanges(dirty, () =>
            latestTranslate.current(
                'filament-panels::unsaved-changes-alert.body',
            ),
        )
    }, [dirty, guarded])

    const busy = reviewing || status === 'saving'
    useLayoutEffect(() => {
        if (!busy) return
        setFormBusy(componentKey, true)
        return () => setFormBusy(componentKey, false)
    }, [componentKey, setFormBusy, busy])

    useEffect(() => {
        if (unavailable || submitDirectly || submissionBlock) return
        const created = new FormUpdates(
            {
                t: (...args) => latestTranslate.current(...args),
                panel,
                values: () => latestValues.current,
                schema: () => latestSchema.current,
                localItems,
                editBaseline,
                onStale: (request) =>
                    setStale((previous) => {
                        if (!previous || !request.only) return request
                        if (!previous.only) return previous
                        return {
                            only: [
                                ...new Set([...previous.only, ...request.only]),
                            ],
                        }
                    }),
                baseline: () => baseline.current,
                onSaved: (next) => {
                    baseline.current = next
                    reloadPage()
                },
                hasChildDraft: () =>
                    uploads.current > 0 ||
                    [...childDrafts].some((dirty) => dirty()),
                onRefreshed: (sent, returned, only) => {
                    reloadPage()
                    baseline.current = advanceBaseline(
                        baseline.current,
                        sent,
                        returned,
                    )
                    setStale((previous) => {
                        if (!only) return undefined
                        if (!previous?.only) return previous
                        const remaining = previous.only.filter(
                            (path) =>
                                !only.some(
                                    (root) =>
                                        path === root ||
                                        path.startsWith(`${root}.`),
                                ),
                        )
                        return remaining.length
                            ? { only: remaining }
                            : undefined
                    })
                },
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
                        const previous = latestValues.current
                        // Reconcile first. If it fails, the editor must stay mounted to show the outcome.
                        setValues(next, schema)
                        if (response?.nodes) {
                            for (const patches of slotReads.current)
                                patches.push(response.nodes)
                        }
                        if (response) {
                            latestSurfaces.current = response.surfaces
                            setSurfaces(response.surfaces)
                            if (response.schemaLayout !== undefined) {
                                setLayout(response.schemaLayout ?? undefined)
                            }
                            if (response.gridPlacement !== undefined) {
                                setPlacement(response.gridPlacement)
                            }
                        }
                        if (response?.submitted) {
                            loadedSchemas.current.clear()
                            setResetVersion((version) => version + 1)
                            setSubscription(response.submitted.realtime)
                            setStale(undefined)
                        } else if (!response?.savedPaths && response?.state) {
                            const returned = response.state
                            const original = {
                                ...returned,
                                ...baseline.current,
                            }
                            if (response.editBaseline !== undefined) {
                                for (const [path, items] of Object.entries(
                                    returned,
                                )) {
                                    const before = previous[path]
                                    const saved = original[path]
                                    if (
                                        !Array.isArray(items) ||
                                        !Array.isArray(before) ||
                                        !Array.isArray(saved)
                                    )
                                        continue
                                    // A hook can reveal saved rows, but echoed local rows stay unsaved.
                                    const revealed = items.filter(
                                        (item) =>
                                            typeof item === 'string' &&
                                            !before.includes(item) &&
                                            Object.keys(returned).some((name) =>
                                                name.startsWith(
                                                    `${path}.${item}.`,
                                                ),
                                            ),
                                    )
                                    original[path] = [
                                        ...new Set([...saved, ...revealed]),
                                    ]
                                }
                            }
                            baseline.current = withoutAddedItems(original)
                        }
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
                send: (request, signal, repeat, transport) =>
                    (transport ?? send)(
                        {
                            ...request,
                            ...(transport && { form: componentKey }),
                            ...(request.method !== 'filament:refreshForm' &&
                                loadedSchemas.current.size && {
                                    loadedSchemas: [
                                        ...loadedSchemas.current,
                                    ].slice(0, 500),
                                }),
                            component: request.component ?? componentKey,
                            arguments: request.arguments ?? {},
                        },
                        signal,
                        request.method === 'filament:refreshForm'
                            ? 'read'
                            : 'write',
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
                                    latestSchema.current,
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
                failed: (error) =>
                    setFailure(
                        requestFailureMessage(error, latestTranslate.current),
                    ),
                clearFailure: () => setFailure(null),
                beginWrite: activity?.beginWrite,
                hasSurfaces: () => latestSurfaces.current !== undefined,
            },
            latestValues.current,
        )
        updates.current = created
        refreshers.set(componentKey, (only) => created.refresh(only))

        return () => {
            refreshers.delete(componentKey)
            updates.current = null
            created.destroy()
        }
    }, [
        panel,
        send,
        componentKey,
        submissionBlock,
        submitDirectly,
        unavailable,
        refreshers,
        reloadPage,
    ])

    const { channel, scope } = subscription ?? {}
    useEffect(() => {
        const editor = updates.current
        if (!channel || !scope || !editor) return
        return subscribeToForm(
            { channel, scope },
            async (socketId, signal) =>
                (
                    await send(
                        {
                            component: componentKey,
                            method: 'filament:authorizeForm',
                            arguments: { scope, socketId },
                            state: {},
                        },
                        signal,
                        'read',
                    )
                ).result,
            (signal) => editor.refresh(undefined, scope, signal),
            () => editor.unavailable(),
            setOffline,
        )
    }, [channel, scope, send, componentKey, submissionBlock, unavailable])

    // The action reports the outcome of applying its surface.
    const appliesSurface =
        !!activity && (activity.applyForm ?? componentKey) === componentKey
    // Like the inline feedback it replaces, the result closes when the form submits again.
    const resultPopup = useRef<string | null>(null)
    const succeeded = () => {
        if (successNotification)
            resultPopup.current = sendNotification({
                status: 'success',
                ...successNotification,
            })
    }
    const failed = (notification: Notification) => {
        resultPopup.current = sendNotification({
            status: 'danger',
            ...notification,
        })
    }
    const retrying = () => {
        if (resultPopup.current) closeNotification(resultPopup.current)
        resultPopup.current = null
    }
    const invalid = () => {
        setStatus('invalid')
        if (failureNotification) failed(failureNotification)
    }

    const ownsFocus = (request = pendingFocus.current) => {
        if (!request || pendingFocus.current !== request || !element.current)
            return false
        const { activeElement, body } = element.current.ownerDocument
        return (
            activeElement === request.focused ||
            activeElement === request.trigger ||
            // A dialog disables its fields during submission and a step can hide the focused control.
            (activeElement === body &&
                request.focused !== null &&
                (!request.focused.isConnected ||
                    !!request.focused.closest(
                        '[data-fi-schema-panel][hidden]',
                    ) ||
                    (!!activity && element.current.contains(request.focused))))
        )
    }

    // A modal disables its fieldset until the submission settles.
    useLayoutEffect(() => {
        const form = element.current
        if (
            status !== 'saved' ||
            !form ||
            !pendingFocus.current?.repeat ||
            !ownsFocus()
        )
            return
        for (const field of formElements<HTMLElement>(
            form,
            `${modalFieldSelector}:not([readonly], [aria-readonly="true"])`,
        )) {
            field.focus()
            if (form.ownerDocument.activeElement === field) break
        }
    }, [status])

    const completed = (response: SurfaceResponse, repeat: boolean) => {
        if (activity) return activity.completed(componentKey, response, repeat)
        if (!response.actionSuccess) return

        const redirect = navigationUrl(response.actionSuccess.redirectUrl)
        if (redirect && !repeat && !response.replacement)
            void redirectWithNotifications(redirect)
    }

    useEffect(() => {
        const request = revealsInvalidFields.current
        if (!request || request !== pendingFocus.current) return

        const form = element.current
        if (!form) return

        return revealInvalidFields(
            form,
            () => {
                if (revealsInvalidFields.current !== request) return false
                revealsInvalidFields.current = null
                return ownsFocus(request)
            },
            request.freshErrorKeys,
            request.validationRoot?.current,
        )
    }, [errors, schema])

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

    function setFieldValue(name: string, value: FormValue, suggested = false) {
        if (detached) return
        setValues(
            { ...latestValues.current, [name]: value },
            submitDirectly ? schema : latestSchema.current,
        )
        const pending = updates.current
        if (!pending) return

        const batch = pending.changed(name, suggested)
        return () => {
            // The form shows the failure.
            pending.update(batch).catch(() => {})
        }
    }

    const fields: FieldState = {
        componentKey,
        submitting: blocked,
        values,
        shownValues: shown,
        errors,
        setValue: (name, value) => setFieldValue(name, value),
    }

    const workspace = useContext(AgentWorkspaceContext)
    const draftSession = useMemo(() => Symbol(), [resetVersion, state])
    useLayoutEffect(() => {
        if (
            !workspace ||
            activity ||
            detached ||
            embedded ||
            blocked ||
            reviewing
        )
            return
        workspace.forms.set(componentKey, {
            session: draftSession,
            read: (name, editing) => {
                if (
                    element.current?.checkVisibility({
                        visibilityProperty: true,
                    })
                )
                    return draftField(schema, shown, name, editing)?.value
            },
            apply: (name, value) => {
                const current = latestValues.current
                const schema = latestSchema.current
                const field = draftField(schema, shown, name, true)
                if (!field) return false
                const next = reconcileValues(
                    schema,
                    current,
                    schema,
                    { ...current, [name]: value },
                    panel,
                )
                // A dependent select may drop values when it switches to single selection.
                if (next.changed.size) {
                    const restored = reconcileValues(
                        schema,
                        next.values,
                        schema,
                        { ...next.values, [name]: current[name] },
                        panel,
                    )
                    if (!sameValue(restored.values, current)) return false
                }
                const update = setFieldValue(name, value, true)
                if (field.live && update)
                    setTimeout(update, field.live.debounce ?? 0)
                return true
            },
        })
        return () => {
            workspace.forms.delete(componentKey)
        }
    })

    if (submitDirectly) {
        if (!methodsUrl)
            throw new Error('Direct submission requires a page URL.')

        const submit = (form: HTMLFormElement) => {
            if (submitting.current || blocked) return
            const submitter = submitters.get(form)
            if (Object.keys(submitter?.arguments ?? {}).length) {
                setFailure(t('filament-forms::form.errors.direct_arguments'))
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
                    activeSubmitter.current = submitter?.setSubmitting
                    setDirectPending(true)
                    setStatus('saving')
                    setFailure(null)
                    retrying()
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
                    invalid()
                },
                onSuccess: () => {
                    if (httpException) return
                    awaitingResult = false
                    setErrors({})
                    setStatus('saved')
                    succeeded()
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
                        block(componentKey, {
                            message: unknownOutcome(t).message,
                        })
                        setStatus('idle')
                    }
                    submitting.current = awaitingResult
                    setDirectPending(false)
                },
            })
        }

        return (
            <MethodsUrlContext.Provider value={null}>
                <LocalFieldContext.Provider value={fields}>
                    <FormContent
                        {...content}
                        extraAttributes={extraAttributes}
                        schema={schema}
                        layout={layout}
                        element={element}
                        direct={methodsUrl}
                        saving={status === 'saving' && !submissionBlock}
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

    if (unavailable) {
        return (
            <div className="fi-fo" role="alert">
                <div className="fi-fo-review">
                    <h2>{t('filament-forms::form.unavailable.heading')}</h2>
                    <p>
                        <bdi>
                            {t('filament-forms::form.unavailable.description')}
                        </bdi>
                    </p>
                </div>
            </div>
        )
    }

    return (
        <FormContext.Provider
            value={{
                ...fields,
                lazyGroups,
                resetVersion,
                installSchemaNode,
                beginSlotRead: () => {
                    // A partial render may target a child that only appears in the incoming slot.
                    const patches: Record<string, SchemaComponent>[] = []
                    slotReads.current.add(patches)
                    return (slots) => {
                        slotReads.current.delete(patches)
                        if (!slots?.length) return
                        let content = slots
                        for (const nodes of patches)
                            content = replaceNodes(content, nodes)
                        for (const slot of content) installSchemaNode(slot)
                    }
                },
                currentValues,
                childDrafts,
                recoverDraft,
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
                            new Error(
                                t('filament-forms::form.errors.not_shown'),
                            ),
                        )
                    }

                    const focus: FocusRequest = {
                        focused: document.activeElement,
                        trigger: options?.menuTrigger,
                    }
                    pendingFocus.current = focus

                    return pending
                        .write(key, method, methodArguments, options)
                        .then((response) => {
                            if (response.savedWithoutReload) {
                                block(componentKey, {
                                    message: t(
                                        'filament-forms::form.errors.saved_without_reload',
                                    ),
                                })
                                return response
                            }
                            if (
                                response.conflict &&
                                !response.conflict.reason
                            ) {
                                setRetry(options?.retry)
                                setReviewOpen(ownsFocus(focus))
                                return response
                            }
                            // A hook can reject an action before it validates any fields.
                            const paths =
                                response.validatedPaths ??
                                ((options?.savesFormComponent ||
                                    options?.validationRoot) &&
                                hasValidationErrors(response)
                                    ? []
                                    : undefined)
                            if (paths) {
                                const fresh = response.errors ?? {}
                                setFormErrors((previous) => {
                                    if (response.formErrors?.length)
                                        return {
                                            ...previous,
                                            [key]: response.formErrors,
                                        }
                                    if (!Object.hasOwn(previous, key))
                                        return previous
                                    const retained = { ...previous }
                                    delete retained[key]
                                    return retained
                                })
                                focus.validationRoot = options?.validationRoot
                                focus.freshErrorKeys = new Set(
                                    Object.keys(fresh),
                                )
                                setErrors((previous) => {
                                    const retained = { ...previous }
                                    for (const path of paths)
                                        delete retained[path]
                                    return { ...retained, ...fresh }
                                })
                                revealsInvalidFields.current = focus
                                    .freshErrorKeys.size
                                    ? focus
                                    : null
                                return response
                            }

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
                                setFormErrors({
                                    [componentKey]: response.formErrors ?? [],
                                })
                                setStatus((previous) =>
                                    previous === 'invalid' ? 'idle' : previous,
                                )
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
                    state = latestValues.current,
                    transport?: FormTransport,
                    table?: WriteOptions['table'],
                ) => {
                    if (detached)
                        return Promise.reject(
                            new DOMException(
                                'The editor has closed.',
                                'AbortError',
                            ),
                        )
                    return (transport ?? send)(
                        {
                            component: key,
                            ...(transport && { form: componentKey }),
                            method,
                            arguments: methodArguments,
                            state,
                            ...(table && { table }),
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
                <FormContent
                    {...content}
                    extraAttributes={extraAttributes}
                    element={element}
                    schema={schema}
                    layout={updatedLayout}
                    saving={status === 'saving' && !submissionBlock}
                    status={
                        submissionBlock?.completed
                            ? submissionBlock.message
                            : undefined
                    }
                    failure={
                        submissionBlock?.completed
                            ? null
                            : (submissionBlock?.message ?? failure)
                    }
                    formErrors={Object.values(formErrors).flat()}
                    onInputCapture={() => {
                        pendingFocus.current = null
                    }}
                    onSubmit={(event) => {
                        if (embedded) return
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
                        const retained = submitter?.resetFormAfterSubmit
                        const focus = {
                            focused:
                                event.currentTarget.ownerDocument.activeElement,
                            trigger: submitter?.trigger,
                            repeat: !!retained,
                        }
                        pendingFocus.current = focus
                        submitting.current = true
                        activeSubmitter.current = submitter?.setSubmitting
                        setStatus('saving')
                        setFailure(null)
                        retrying()
                        const releaseSubmit =
                            activity?.beginSubmit(componentKey)
                        void pending
                            .submit(
                                requiresRequestId
                                    ? {
                                          ...submitter?.arguments,
                                          requestId: actionRequestId(),
                                      }
                                    : submitter?.arguments,
                                retained && {
                                    retain: retained,
                                    useFreshDefaults: usesFreshDefaults,
                                    state,
                                    schema: initialSchema,
                                    schemaLayout: layout ?? null,
                                    gridPlacement: cell?.initial ?? null,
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
                                    setFormErrors({
                                        [componentKey]:
                                            response.formErrors ?? [],
                                    })

                                    if (response.conflict) {
                                        setFailure(null)
                                        setStatus('idle')
                                        if (response.conflict.reason) return
                                        setRetry(submitter?.retry)
                                        setReviewOpen(ownsFocus(focus))
                                    } else if (response.outcome) {
                                        const message = outcomeMessage(
                                            response,
                                            t,
                                        )
                                        if (response.outcome === 'accepted')
                                            block(componentKey, {
                                                requestId: response.requestId,
                                            })
                                        else if (stop)
                                            block(componentKey, {
                                                message: message!,
                                                completed:
                                                    recovered in response &&
                                                    response[recovered] ===
                                                        true,
                                            })
                                        // A halt explains what to correct beside the input.
                                        else if (response.outcome === 'halt')
                                            setFailure(message)
                                        // The action reports applying its surface.
                                        else if (
                                            response.outcome === 'failure' &&
                                            !appliesSurface
                                        )
                                            failed(
                                                (!response.message?.trim() &&
                                                    failureNotification) || {
                                                    title: message!,
                                                },
                                            )
                                        activity?.completed(
                                            componentKey,
                                            response,
                                        )
                                        setStatus('idle')
                                    } else if (response.savedWithoutReload) {
                                        block(componentKey, {
                                            message: t(
                                                'filament-forms::form.errors.saved_without_reload',
                                            ),
                                        })
                                        baseline.current = latestValues.current
                                        setStatus('idle')
                                    } else if (hasValidationErrors(response)) {
                                        revealsInvalidFields.current = focus
                                        invalid()
                                    } else {
                                        if (response.submitted) {
                                            baseline.current =
                                                response.submitted.state
                                            if (pending.hasReview) {
                                                setStatus('idle')
                                                return
                                            }
                                            completed(
                                                response as SurfaceResponse,
                                                !!retained,
                                            )
                                        }
                                        setStatus('saved')
                                        if (!appliesSurface) succeeded()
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
                    {!submissionBlock &&
                        (stale || (subscription && offline)) && (
                            <div className="fi-sc-actions">
                                <p
                                    className="fi-fo-actions-message"
                                    role="status"
                                >
                                    {stale
                                        ? t(
                                              'filament-forms::form.realtime.stale',
                                          )
                                        : t(
                                              'filament-forms::form.realtime.paused',
                                          )}
                                </p>
                                <Button
                                    type="button"
                                    color="gray"
                                    variant="outlined"
                                    size="sm"
                                    disabled={blocked}
                                    onClick={async () => {
                                        await updates.current?.refresh(
                                            stale?.only,
                                            stale ? stale.scope : scope,
                                        )
                                    }}
                                >
                                    {stale
                                        ? t(
                                              'filament::loading.actions.retry.label',
                                          )
                                        : t(
                                              'filament-forms::form.realtime.actions.refresh.label',
                                          )}
                                </Button>
                            </div>
                        )}
                    {review && (
                        <FormReview
                            review={review}
                            schema={schema}
                            values={shown}
                            original={baseline.current}
                            disabled={blocked || uploading}
                            canFocus={ownsFocus}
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
                                    t(
                                        'filament-forms::form.errors.action_unavailable',
                                    ),
                                )
                            }}
                            choose={(path, choice) =>
                                updates.current?.choose(path, choice)
                            }
                        />
                    )}
                </FormContent>
                {!detached &&
                    modalFooter &&
                    !modalFooter.hidden &&
                    modalFooter.schema && (
                        <FormFooter
                            form={componentKey}
                            actions={modalFooter.schema}
                        />
                    )}
            </SurfaceOwner>
            {draft && (
                <Modal
                    open
                    heading={
                        draft.saved
                            ? t('filament-forms::form.draft.saved.heading')
                            : t('filament-forms::form.draft.unsaved.heading')
                    }
                    description={
                        draft.saved
                            ? t('filament-forms::form.draft.saved.description')
                            : t(
                                  'filament-forms::form.draft.unsaved.description',
                              )
                    }
                    closeByEscaping={false}
                    closeByClickingAway={false}
                    closeButton={false}
                    width="4xl"
                >
                    <FormTargets active={false}>
                        <OperationScopeContext.Provider
                            value={{ disabled: true }}
                        >
                            <div
                                className="fi-surface-content"
                                ref={readOnlyDraft}
                                onKeyDownCapture={(event) => {
                                    const target = event.target
                                    if (
                                        (event.ctrlKey || event.metaKey) &&
                                        event.key.toLowerCase() === 'a' &&
                                        target instanceof HTMLElement &&
                                        target.contentEditable === 'false'
                                    ) {
                                        event.preventDefault()
                                        window
                                            .getSelection()
                                            ?.selectAllChildren(target)
                                    }
                                }}
                            >
                                <DisabledFieldsetContext.Provider value={true}>
                                    <Form
                                        {...draft}
                                        detached
                                        submitActionLabel={null}
                                    />
                                </DisabledFieldsetContext.Provider>
                            </div>
                        </OperationScopeContext.Provider>
                    </FormTargets>
                    <div className="fi-modal-footer">
                        <Button
                            color="danger"
                            onClick={() => recoverDraft(undefined)}
                        >
                            {t(
                                'filament-forms::form.draft.actions.discard.label',
                            )}
                        </Button>
                    </div>
                </Modal>
            )}
        </FormContext.Provider>
    )
}
