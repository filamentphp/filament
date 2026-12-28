import {
    createContext,
    type ReactNode,
    type RefObject,
    useContext,
    useEffect,
    useImperativeHandle,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

import type {
    ActionProps,
    ActionReplacement,
    FormProps,
    FormValue,
    ModalSurfaceDefinition,
    Notification,
    SchemaComponent,
    SurfaceContent,
    SurfaceResponse,
} from '../core/contract'
import { evaluate } from '../core/expression'
import { ButtonScopeContext } from './action'
import { notifyError, notifyOutcome } from './action-effects'
import { writeAction } from './action-receipt'
import { notifyAccepted } from './action-status'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { Confirmation } from './confirmation'
import {
    FormContext,
    type FormTransport,
    LocalFieldContext,
    useFieldState,
} from './form'
import { FormTargets, FormTargetsContext } from './form-targets'
import {
    blocksResubmission,
    failureMessage,
    hasValidationErrors,
} from './form-updates'
import { isMethodResponse, MethodError, unconfirmed } from './method-error'
import { ModalSurface } from './modal-surface'
import {
    componentScope,
    invocationArguments,
    submissionBlockKey,
    type OperationOptions,
    type OperationScope,
    OperationScopeContext,
} from './operation-scope'
import { PanelIdContext } from './panel-id'
import { componentProps, reconcileValues } from './schema-values'
import {
    MethodTransportContext,
    RefreshScopeContext,
    type SurfaceActivity,
    SurfaceActivityContext,
} from './surface-context'
import { type Translate, useTranslations } from './translations'

type OpeningAction = Pick<
    ActionProps,
    | 'actionName'
    | 'cancelParentActions'
    | 'cancelParentActionsOnClose'
    | 'retryable'
>

interface Feedback {
    blocked: boolean
}

// Keep extra form controls out of the public `useSurface()` options.
export const extraFields = Symbol('extraFields')

interface Invocation extends OpeningAction {
    id: number
    source?: string
    name: string
    key: string
    arguments: Record<string, unknown>
    scope: OperationScope
    confirmation: NonNullable<OperationOptions['confirmation']>
    values: Record<string, FormValue>
    content: SurfaceContent | null
    restoreFocus: boolean
    version: number
    replacement?: ActionReplacement
    cancelParent?: (replacement?: ActionReplacement) => void
    color?: string | null
    [extraFields]?: (
        setArguments: (values: Record<string, unknown>) => void,
    ) => ReactNode
    canStart?: () => boolean
    succeeded?: (
        skipRedirect: boolean,
        success?: SurfaceResponse['actionSuccess'],
        result?: SurfaceResponse['result'],
    ) => void
    failed?: () => void
    /** What a reported failure without its own message shows. */
    failure?: string | Notification
    action?: (
        signal: AbortSignal,
        confirmation: Invocation['confirmation'],
        submitArguments?: Record<string, unknown>,
    ) => Promise<void | 'halt' | 'cancel' | ActionReplacement | Feedback>
}

/** Each opening owns its baseline, including values captured before lazy preparation. */
function initializeContent(
    prepared: SurfaceContent,
    ownerValues: Record<string, FormValue>,
    t: Translate,
    panel?: string,
): SurfaceContent {
    const content = structuredClone(prepared)
    const editable = (
        schema: SchemaComponent[],
        values: Record<string, FormValue>,
        paths = new Map<string, string[]>(),
        owners: string[] = [],
    ): Map<string, string[]> => {
        for (const node of schema) {
            if (
                node.hidden ||
                (node.hiddenWhen && evaluate(node.hiddenWhen, values))
            )
                continue
            const props = componentProps(node, values)
            if (props.disabled) continue
            if (typeof props.name === 'string') paths.set(props.name, owners)
            if (node.schema)
                editable(
                    node.schema,
                    values,
                    paths,
                    node.key && !node.lazyLoaded
                        ? [...owners, node.key]
                        : owners,
                )
        }
        return paths
    }
    const initialize = (schema: SchemaComponent[]) => {
        for (const node of schema) {
            if (node.hidden) continue
            if (node.type !== 'form') {
                initialize(node.schema ?? [])
                continue
            }
            const bindings =
                node.key && Object.hasOwn(content.fill ?? {}, node.key)
                    ? content.fill![node.key]!
                    : {}
            const paths = new Set(Object.keys(bindings))
            if (paths.size === 0) continue
            const props = node.props as unknown as FormProps & {
                initialLoadedSchemas?: string[]
            }
            const baseline = props.state
            const values = { ...baseline }
            for (const [path, expression] of Object.entries(bindings)) {
                if (!Object.hasOwn(baseline, path))
                    throw new Error(
                        t('filament-actions::modal.errors.fill_unavailable', {
                            path,
                        }),
                    )
                Object.defineProperty(values, path, {
                    value: structuredClone(evaluate(expression, ownerValues)),
                    enumerable: true,
                    configurable: true,
                    writable: true,
                })
            }
            const schema = node.schema ?? []
            const settled = reconcileValues(
                schema,
                baseline,
                schema,
                values,
                panel,
                paths,
            ).values
            const before = editable(schema, baseline)
            const after = editable(schema, settled)
            // Opening bindings reveal their owners without a lazy read.
            const loaded = new Set<string>()
            for (const path of paths) {
                const owners = after.get(path)
                if (!before.has(path) || !owners)
                    throw new Error(
                        t('filament-actions::modal.errors.fill_not_editable', {
                            path,
                        }),
                    )
                for (const key of owners) loaded.add(key)
            }
            props.initialLoadedSchemas = [...loaded]
            props.state = settled
        }
    }
    initialize(content.schema)
    return content
}

type OpeningOptions = OpeningAction &
    Pick<
        Invocation,
        | 'action'
        | 'color'
        | typeof extraFields
        | 'canStart'
        | 'succeeded'
        | 'failed'
        | 'failure'
        | 'source'
    > & {
        trigger?: HTMLElement
    }

interface SurfaceOwnerValue {
    componentKey: string
    parent: SurfaceOwnerValue | null
    canOpen: (name: string) => boolean
    open: (
        name: string,
        mountArguments?: Record<string, unknown>,
        options?: OpeningOptions,
    ) => boolean
}

const SurfaceOwnerContext = createContext<SurfaceOwnerValue | null>(null)

// Reopening a serialized editor after access was lost must ask the server
// to prepare it again, rather than showing the original values.
const unavailableContent = new WeakSet<SurfaceContent>()

export type SurfaceAnchor = RefObject<Pick<
    SurfaceOwnerValue,
    'open' | 'canOpen'
> | null>

/** A layout can remove a trigger without unmounting the dialog it opened. */
export function SurfaceTrigger({
    componentKey,
    anchor,
    children,
}: {
    componentKey: string
    anchor: SurfaceAnchor
    children: ReactNode
}) {
    const parent = useContext(SurfaceOwnerContext)
    return (
        <SurfaceOwnerContext.Provider
            value={{
                componentKey,
                parent,
                canOpen: (name) => anchor.current?.canOpen(name) ?? false,
                open: (...parameters) =>
                    anchor.current?.open(...parameters) ?? false,
            }}
        >
            {children}
        </SurfaceOwnerContext.Provider>
    )
}

/** Opens a named surface registered on this schema component, including custom components. */
export function useSurface(componentKey: string) {
    const t = useTranslations()
    let owner = useContext(SurfaceOwnerContext)
    while (owner && owner.componentKey !== componentKey) owner = owner.parent
    return {
        canOpen: (name: string) => owner?.canOpen(name) ?? false,
        open: (
            name: string,
            mountArguments: Record<string, unknown> = {},
            options?: OpeningOptions,
        ) => {
            if (!owner)
                throw new Error(t('filament-actions::modal.errors.no_surfaces'))
            return owner.open(name, mountArguments, options)
        },
    }
}

export function SurfaceOwner({
    componentKey,
    definitions,
    children,
    lifetime,
    anchor,
}: {
    componentKey: string
    definitions: Record<string, ModalSurfaceDefinition>
    children: ReactNode
    lifetime?: string
    anchor?: SurfaceAnchor
}) {
    const t = useTranslations()
    const parent = useContext(SurfaceOwnerContext)
    const panel = useContext(PanelIdContext)
    const activity = useContext(SurfaceActivityContext)
    const targets = useContext(FormTargetsContext)
    const actions = targets?.actions
    const scope = componentScope(
        useContext(OperationScopeContext),
        componentKey,
    )
    const form = useContext(FormContext)
    const [instances, setInstances] = useState<Invocation[]>([])
    const active = useRef(new Map<string, Invocation>()).current
    const retiring = useRef(new Set<Invocation>()).current
    const nextId = useRef(0)
    const ownerLifetime =
        lifetime ?? `${form?.resetVersion ?? 0}:${scope.lifetime ?? ''}`
    const previousLifetime = useRef(ownerLifetime)
    const close = (instance: Invocation) => {
        retiring.delete(instance)
        if (active.get(instance.name) === instance) active.delete(instance.name)
        setInstances((current) =>
            current.filter(
                (currentInstance) => currentInstance.id !== instance.id,
            ),
        )
    }
    useLayoutEffect(() => {
        if (previousLifetime.current !== ownerLifetime) {
            previousLifetime.current = ownerLifetime
            active.clear()
            retiring.clear()
            setInstances([])
        }
    }, [ownerLifetime])
    useEffect(() => {
        for (const [name, instance] of active) {
            if (definitions[name]?.key !== instance.key) active.delete(name)
        }
        for (const instance of retiring) {
            if (definitions[instance.name]?.key !== instance.key)
                retiring.delete(instance)
        }
        setInstances((current) => {
            const remaining = current.filter(
                (instance) => definitions[instance.name]?.key === instance.key,
            )
            return remaining.length === current.length ? current : remaining
        })
    }, [definitions])
    const canOpen = (name: string) =>
        !!definitions[name] &&
        !targets?.getBlock(
            submissionBlockKey(JSON.stringify([componentKey, name]), scope),
        ) &&
        !activity?.closing &&
        !scope.disabled &&
        !scope.busy &&
        !active.has(name)
    const open: SurfaceOwnerValue['open'] = (
        name,
        mountArguments = {},
        { trigger, ...opening } = {},
    ) => {
        const definition = definitions[name]
        if (!definition)
            throw new Error(
                t('filament-actions::modal.errors.not_registered', { name }),
            )
        if (!canOpen(name)) return false
        const values = structuredClone(form?.shownValues ?? {})
        const instance: Invocation = {
            id: nextId.current++,
            name,
            key: definition.key,
            arguments: structuredClone(
                invocationArguments(mountArguments, scope.arguments),
            ),
            scope,
            ...opening,
            values,
            content:
                definition.content &&
                !unavailableContent.has(definition.content)
                    ? initializeContent(definition.content, values, t, panel)
                    : null,
            restoreFocus: true,
            version: actions ? ++actions.version : 0,
            confirmation: {
                trigger:
                    trigger ??
                    (document.activeElement instanceof HTMLElement
                        ? document.activeElement
                        : null),
            },
        }
        activity?.childOpened()
        for (const previous of retiring) previous.restoreFocus = false
        active.set(name, instance)
        setInstances((current) => [...current, instance])
        return true
    }
    useImperativeHandle(anchor, () => ({ canOpen, open }))
    return (
        <SurfaceOwnerContext.Provider
            value={{ componentKey, parent, canOpen, open }}
        >
            {children}
            {instances.map(
                (instance) =>
                    definitions[instance.name]?.key === instance.key && (
                        <MountedSurface
                            key={instance.id}
                            componentKey={componentKey}
                            definition={definitions[instance.name]}
                            invocation={instance}
                            deactivate={() => {
                                if (active.get(instance.name) === instance)
                                    active.delete(instance.name)
                                retiring.add(instance)
                            }}
                            dispose={() => close(instance)}
                        />
                    ),
            )}
        </SurfaceOwnerContext.Provider>
    )
}

function MountedSurface({
    componentKey,
    definition,
    invocation,
    deactivate,
    dispose,
}: {
    componentKey: string
    definition: ModalSurfaceDefinition
    invocation: Invocation
    deactivate: () => void
    dispose: () => void
}) {
    const t = useTranslations()
    const methods = useComponentMethod(componentKey)
    const panel = useContext(PanelIdContext)
    const ownerForm = useContext(FormContext)
    const operation = componentScope(
        useContext(OperationScopeContext),
        componentKey,
    )
    const parentActivity = useContext(SurfaceActivityContext)
    const targets = useContext(FormTargetsContext)
    const actions = targets?.actions
    const latest = useRef({
        t,
        methods,
        ownerForm,
        definition,
        dispose,
        operation,
    })
    latest.current = { t, methods, ownerForm, definition, dispose, operation }
    const [content, setContent] = useState<SurfaceContent | null>(
        invocation.content,
    )
    const [error, setError] = useState<string | null>(null)
    const [feedback, setFeedback] = useState<Feedback>()
    const [attempt, setAttempt] = useState(0)
    const [discarding, setDiscarding] = useState(false)
    const [pending, setPending] = useState(false)
    const [open, setOpen] = useState(true)
    useLayoutEffect(() => invocation.scope.beginSurface?.(), [invocation])
    const extraArguments = useRef<Record<string, unknown>>({})
    const writes = useRef(0)
    const submissions = useRef(0)
    const childVersion = useRef(0)
    const cancelOnSuccess = useRef<Invocation['cancelParent']>(undefined)
    const dirties = useRef(new Map<object, () => boolean>()).current
    const controller = useRef(new AbortController())
    const closeWhenSettled = useRef<'submitted' | 'cancelled' | null>(null)
    const guard = () => {
        controller.current.signal.throwIfAborted()
        if (!(
            invocation.scope.isCurrent?.(
                latest.current.ownerForm?.values ?? {},
            ) ?? true
        )) {
            throw new DOMException(
                latest.current.t(
                    'filament-actions::modal.errors.owner_changed',
                ),
                'AbortError',
            )
        }
    }
    const replace = (replacement: ActionReplacement) => {
        actions?.replace({
            source: invocation.source ?? componentKey,
            actionName: invocation.actionName,
            lifetime: invocation.scope.lifetime,
            replacement,
            trigger: invocation.confirmation.trigger ?? undefined,
            version: invocation.version,
            unavailable: () => {
                invocation.restoreFocus = true
                notifyError(
                    latest.current.t(
                        'filament-actions::feedback.next_unavailable',
                    ),
                )
            },
        })
    }
    const disposeCurrent = (
        reason: 'submitted' | 'cancelled' | 'dismissed',
    ) => {
        if (reason === 'submitted')
            invocation.cancelParent = cancelOnSuccess.current
        if (reason === 'dismissed' && invocation.cancelParentActionsOnClose)
            invocation.cancelParent = parentActivity?.cancellation(
                invocation.cancelParentActionsOnClose,
            )
        if (invocation.cancelParent || invocation.replacement)
            invocation.restoreFocus = false
        controller.current.abort()
        deactivate()
        setOpen(false)
        if (!invocation.cancelParent && invocation.replacement)
            replace(invocation.replacement)
    }
    const finish = () => {
        if (activity.isBusy() || controller.current.signal.aborted) return false
        const reason = closeWhenSettled.current ?? 'dismissed'
        if (
            reason !== 'cancelled' &&
            latest.current.definition.unsavedChangesAlert &&
            [...dirties.values()].some((check) => check())
        ) {
            setDiscarding(true)
        } else disposeCurrent(reason)
        return true
    }
    const blockOpening = (requestId?: string) => {
        targets?.block(
            submissionBlockKey(
                JSON.stringify([componentKey, invocation.name]),
                invocation.scope,
            ),
        )
        if (invocation.source)
            targets?.block(
                submissionBlockKey(invocation.source, invocation.scope),
                { requestId },
            )
    }
    const activity = useMemo<SurfaceActivity>(
        () => ({
            get applyForm() {
                return latest.current.definition.applyForm ?? null
            },
            get closing(): boolean {
                return (
                    !!closeWhenSettled.current ||
                    controller.current.signal.aborted ||
                    !!parentActivity?.closing
                )
            },
            beginWrite: () => {
                writes.current++
                const releaseParent = parentActivity?.beginWrite()
                return () => {
                    writes.current--
                    releaseParent?.()
                    if (closeWhenSettled.current) finish()
                }
            },
            beginSubmit: (formKey) => {
                // A sibling can open during the request.
                if (
                    (activity.applyForm === null ||
                        formKey === activity.applyForm) &&
                    invocation.cancelParentActions
                )
                    cancelOnSuccess.current = parentActivity?.cancellation(
                        invocation.cancelParentActions,
                    )
                submissions.current++
                setPending(true)
                const releaseParent =
                    formKey !== null ? parentActivity?.beginWrite() : undefined
                return () => {
                    submissions.current--
                    releaseParent?.()
                    if (submissions.current === 0) {
                        setPending(false)
                        if (closeWhenSettled.current) finish()
                    }
                }
            },
            isBusy: () => writes.current > 0 || submissions.current > 0,
            unavailable: () => {
                const content = latest.current.definition.content
                if (content) unavailableContent.add(content)
                parentActivity?.unavailable()
            },
            dirty: (owner, check) => {
                if (check) dirties.set(owner, check)
                else dirties.delete(owner)
            },
            close: finish,
            childOpened: () => {
                childVersion.current++
                parentActivity?.childOpened()
            },
            cancellation: (target) => {
                const matched = invocation.actionName === target
                const above = matched
                    ? undefined
                    : parentActivity?.cancellation(target)
                if (
                    !above &&
                    !matched &&
                    !(target === true && invocation.actionName)
                )
                    return undefined
                // Another opener can mount a new draft while this child exits.
                const version = childVersion.current
                return (replacement) => {
                    if (
                        controller.current.signal.aborted ||
                        version !== childVersion.current
                    )
                        return
                    invocation.cancelParent = above
                    invocation.replacement = replacement
                    closeWhenSettled.current = 'cancelled'
                    if (!finish()) setPending(true)
                }
            },
            submit: async (submitArguments) => {
                guard()
                if (activity.isBusy())
                    throw new Error(
                        latest.current.t('filament-actions::feedback.busy'),
                    )
                if (!invocation.action)
                    throw new Error(
                        latest.current.t(
                            'filament-actions::modal.errors.no_operation',
                        ),
                    )
                const release = activity.beginSubmit(null)
                setFeedback(undefined)
                try {
                    const outcome = await invocation.action(
                        controller.current.signal,
                        invocation.confirmation,
                        submitArguments,
                    )
                    guard()
                    if (outcome === 'halt') return
                    if (
                        outcome &&
                        typeof outcome === 'object' &&
                        'blocked' in outcome
                    ) {
                        setFeedback(outcome)
                        return
                    }
                    if (outcome === 'cancel')
                        closeWhenSettled.current = 'cancelled'
                    else if (
                        outcome ||
                        latest.current.definition.closeAfterSubmit !== false
                    ) {
                        invocation.replacement = outcome || undefined
                        closeWhenSettled.current = 'submitted'
                    }
                } finally {
                    release()
                }
            },
            completed: (formKey, response, repeat) => {
                if (
                    activity.applyForm !== null &&
                    formKey !== activity.applyForm
                )
                    return
                // The form shows a halt's message beside the input to correct.
                if (
                    response.outcome !== 'halt' &&
                    notifyOutcome(
                        response,
                        invocation.failure,
                        latest.current.t,
                    )
                ) {
                    if (blocksResubmission(response))
                        blockOpening(response.requestId)
                    return
                }
                if (blocksResubmission(response)) {
                    blockOpening(response.requestId)
                    if (response.outcome === 'accepted' && response.requestId) {
                        notifyAccepted(response.requestId, latest.current.t)
                        closeWhenSettled.current = 'cancelled'
                        finish()
                    }
                    return
                }
                if (response.outcome === 'cancel')
                    closeWhenSettled.current = 'cancelled'
                else {
                    if (!response.completion || response.outcome) return
                    invocation.succeeded?.(
                        repeat || !!response.replacement,
                        response.actionSuccess,
                        response.result,
                    )
                    if (
                        repeat ||
                        (!response.completion.close && !response.replacement)
                    )
                        return
                    invocation.replacement = response.replacement
                    closeWhenSettled.current = 'submitted'
                }
                finish()
            },
        }),
        [],
    )
    // A queued confirmation can outlive the trigger removed by its own write.
    useLayoutEffect(() => {
        invocation.confirmation.closeAfterSubmit = definition.closeAfterSubmit
    }, [invocation, definition.closeAfterSubmit])
    useLayoutEffect(() => {
        if (controller.current.signal.aborted)
            controller.current = new AbortController()
        const lifetime = controller.current
        const dirty = () =>
            !lifetime.signal.aborted &&
            [...dirties.values()].some((check) => check())
        parentActivity?.dirty(activity, dirty)
        ownerForm?.childDrafts.add(dirty)
        return () => {
            ownerForm?.childDrafts.delete(dirty)
            parentActivity?.dirty(activity, null)
            lifetime.abort()
        }
    }, [])

    useEffect(() => {
        if (!open || !definition.unsavedChangesAlert) return
        const dirty = () => [...dirties.values()].some((check) => check())
        const unload = (event: BeforeUnloadEvent) => {
            if (!dirty()) return
            event.preventDefault()
            event.returnValue = true
        }
        const before = (event: Event) => {
            if (
                !event.defaultPrevented &&
                dirty() &&
                !window.confirm(
                    t('filament-actions::modal.discard.confirmation'),
                )
            )
                event.preventDefault()
        }
        window.addEventListener('beforeunload', unload)
        document.addEventListener('inertia:before', before)
        return () => {
            window.removeEventListener('beforeunload', unload)
            document.removeEventListener('inertia:before', before)
        }
    }, [open, definition.unsavedChangesAlert, dirties, t])

    useEffect(() => {
        if (invocation.content) return
        const preparation = new AbortController()
        setError(null)
        void latest.current.methods
            .call<SurfaceContent>(
                'prepareSurface',
                {
                    surface: invocation.name,
                    key: invocation.key,
                    mount: invocation.arguments,
                },
                preparation.signal,
            )
            .then((prepared) => {
                guard()
                preparation.signal.throwIfAborted()
                setContent(
                    initializeContent(
                        prepared,
                        invocation.values,
                        latest.current.t,
                        panel,
                    ),
                )
            })
            .catch((failure) => {
                if (
                    !preparation.signal.aborted &&
                    !controller.current.signal.aborted
                )
                    setError(failureMessage(failure, latest.current.t))
            })
        return () => preparation.abort()
    }, [attempt, panel])

    const transport = useMemo<FormTransport>(
        () =>
            async (request, signal, mode = 'read', repeat, unsavedDraft) => {
                guard()
                signal?.throwIfAborted()
                const execution = new AbortController()
                const abort = () => execution.abort()
                const lifetime = controller.current.signal
                lifetime.addEventListener('abort', abort, {
                    once: true,
                })
                signal?.addEventListener('abort', abort, { once: true })
                try {
                    const methodArguments = {
                        surface: invocation.name,
                        key: invocation.key,
                        mount: invocation.arguments,
                        request,
                    }
                    const applies =
                        mode === 'write' &&
                        request.component === activity.applyForm &&
                        request.method === 'submit'
                    let response: SurfaceResponse
                    if (applies) {
                        methodArguments.mount = {
                            ...invocation.arguments,
                            ...extraArguments.current,
                            ...request.arguments,
                        }
                        const execute = () =>
                            writeAction(
                                latest.current.methods,
                                'applySurface',
                                methodArguments,
                                {
                                    retryable: invocation.retryable,
                                    signal: execution.signal,
                                    canStart: invocation.canStart,
                                    isCurrent: invocation.scope.isCurrent,
                                    onDetached: (response) => {
                                        const applied =
                                            response.result as SurfaceResponse
                                        if (
                                            applied?.outcome === 'accepted' &&
                                            applied.requestId
                                        ) {
                                            blockOpening(applied.requestId)
                                            notifyAccepted(
                                                applied.requestId,
                                                latest.current.t,
                                            )
                                            return
                                        }
                                        if (
                                            applied &&
                                            notifyOutcome(
                                                applied,
                                                invocation.failure,
                                                latest.current.t,
                                            )
                                        ) {
                                            if (blocksResubmission(applied))
                                                blockOpening(applied.requestId)
                                            return
                                        }
                                        if (
                                            !applied ||
                                            applied.outcome ||
                                            hasValidationErrors(response)
                                        )
                                            return

                                        // Applying the owner's schema already unmounted the editor.
                                        const draft = unsavedDraft?.(applied)
                                        if (draft) {
                                            latest.current.ownerForm?.recoverDraft(
                                                draft,
                                            )
                                            return
                                        }
                                        if (applied.completion) {
                                            invocation.succeeded?.(
                                                repeat || !!applied.replacement,
                                                applied.actionSuccess,
                                                applied.result,
                                            )
                                            if (
                                                !repeat &&
                                                (applied.completion.close ||
                                                    applied.replacement)
                                            ) {
                                                const cancel =
                                                    cancelOnSuccess.current
                                                if (cancel)
                                                    cancel(applied.replacement)
                                                else if (applied.replacement)
                                                    replace(applied.replacement)
                                            }
                                        }
                                    },
                                },
                                latest.current.t,
                            )
                        try {
                            const ownerResponse = latest.current.operation.run
                                ? await latest.current.operation.run(
                                      execute,
                                      componentKey,
                                  )
                                : await execute()
                            response = ownerResponse.result as SurfaceResponse
                            if (hasValidationErrors(ownerResponse)) {
                                response = {
                                    result: null,
                                    outcome: 'halt',
                                    formErrors: [
                                        latest.current.t(
                                            'filament-actions::feedback.parent_form_invalid',
                                        ),
                                    ],
                                }
                            }
                        } catch (failure) {
                            if (
                                !execution.signal.aborted &&
                                !unconfirmed(failure)
                            )
                                invocation.failed?.()
                            throw failure
                        }
                    } else {
                        response =
                            await latest.current.methods.call<SurfaceResponse>(
                                mode === 'read' ? 'readSurface' : 'surface',
                                methodArguments,
                                execution.signal,
                                mode === 'read' ? 'read' : 'isolated',
                            )
                    }
                    guard()
                    execution.signal.throwIfAborted()
                    if (!isMethodResponse(response)) {
                        throw new MethodError(
                            'The server response was incomplete.',
                            0,
                        )
                    }
                    return response
                } finally {
                    lifetime.removeEventListener('abort', abort)
                    signal?.removeEventListener('abort', abort)
                }
            },
        [],
    )
    const props = componentProps(definition, useFieldState()?.shownValues ?? {})

    return (
        <SurfaceActivityContext.Provider value={activity}>
            <MethodTransportContext.Provider value={transport}>
                <RefreshScopeContext.Provider value={null}>
                    <FormContext.Provider value={null}>
                        <LocalFieldContext.Provider value={null}>
                            <OperationScopeContext.Provider value={{}}>
                                <ButtonScopeContext.Provider value={{}}>
                                    <FormTargets
                                        active={open}
                                        owner={JSON.stringify([
                                            componentKey,
                                            invocation.name,
                                        ])}
                                    >
                                        <ModalSurface
                                            open={open}
                                            onClosed={() => {
                                                // Release the child's focus trap before closing the next dialog.
                                                latest.current.dispose()
                                                invocation.cancelParent?.(
                                                    invocation.replacement,
                                                )
                                            }}
                                            props={props}
                                            submitActionColor={invocation.color}
                                            definition={definition}
                                            content={content}
                                            afterContent={invocation[
                                                extraFields
                                            ]?.((values) => {
                                                extraArguments.current = values
                                            })}
                                            submitBlocked={feedback?.blocked}
                                            pending={pending}
                                            onOpenChange={(next) => {
                                                if (next) return true
                                                activity.close()
                                                return false
                                            }}
                                            finalFocus={() =>
                                                invocation.restoreFocus &&
                                                invocation.confirmation.trigger
                                                    ?.isConnected
                                                    ? invocation.confirmation
                                                          .trigger
                                                    : null
                                            }
                                        >
                                            <p
                                                role={
                                                    error ? 'alert' : 'status'
                                                }
                                            >
                                                {error ??
                                                    t(
                                                        'filament::loading.label',
                                                    )}
                                            </p>
                                            <div className="fi-modal-footer">
                                                {error && (
                                                    <Button
                                                        onClick={() =>
                                                            setAttempt(
                                                                (current) =>
                                                                    current + 1,
                                                            )
                                                        }
                                                    >
                                                        {t(
                                                            'filament::loading.actions.retry.label',
                                                        )}
                                                    </Button>
                                                )}
                                                <Button
                                                    color="gray"
                                                    onClick={activity.close}
                                                >
                                                    {t(
                                                        'filament-actions::modal.actions.cancel.label',
                                                    )}
                                                </Button>
                                            </div>
                                        </ModalSurface>
                                        <Confirmation
                                            open={discarding}
                                            onOpenChange={(next) => {
                                                if (!next) {
                                                    closeWhenSettled.current =
                                                        null
                                                    invocation.replacement =
                                                        undefined
                                                }
                                                setDiscarding(next)
                                            }}
                                            heading={t(
                                                'filament-actions::modal.discard.heading',
                                            )}
                                            color="danger"
                                            description={t(
                                                'filament-actions::modal.discard.description',
                                            )}
                                            confirmLabel={t(
                                                'filament-actions::modal.discard.actions.confirm.label',
                                            )}
                                            cancelLabel={t(
                                                'filament-actions::modal.discard.actions.cancel.label',
                                            )}
                                            action={async () => {
                                                if (activity.isBusy())
                                                    throw new Error(
                                                        t(
                                                            'filament-actions::feedback.busy',
                                                        ),
                                                    )
                                                disposeCurrent(
                                                    closeWhenSettled.current ??
                                                        'dismissed',
                                                )
                                            }}
                                        />
                                    </FormTargets>
                                </ButtonScopeContext.Provider>
                            </OperationScopeContext.Provider>
                        </LocalFieldContext.Provider>
                    </FormContext.Provider>
                </RefreshScopeContext.Provider>
            </MethodTransportContext.Provider>
        </SurfaceActivityContext.Provider>
    )
}
