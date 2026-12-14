import {
    createContext,
    type ReactNode,
    useContext,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

import type {
    ActionProps,
    FormProps,
    FormValue,
    ModalSurfaceDefinition,
    SchemaComponent,
    SurfaceContent,
    SurfaceResponse,
} from '../core/contract'
import { evaluate } from '../core/expression'
import { ButtonScopeContext } from './action'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { Confirmation } from './confirmation'
import { FormContext, type FormTransport } from './form'
import { FormTargets } from './form-targets'
import { failureMessage, hasValidationErrors } from './form-updates'
import { ModalSurface } from './modal-surface'
import {
    invocationArguments,
    type OperationScope,
    OperationScopeContext,
} from './operation-scope'
import { componentProps, reconcileValues } from './schema-values'
import {
    MethodTransportContext,
    type SurfaceActivity,
    SurfaceActivityContext,
} from './surface-context'

type OpeningAction = Pick<
    ActionProps,
    'actionName' | 'cancelParentActions' | 'cancelParentActionsOnClose'
>

interface Invocation extends OpeningAction {
    id: number
    name: string
    key: string
    arguments: Record<string, unknown>
    scope: OperationScope
    confirmation: { trigger: HTMLElement | null }
    values: Record<string, FormValue>
    content: SurfaceContent | null
    restoreFocus: boolean
    cancelParent?: () => void
    color?: string | null
    succeeded?: (result: unknown, repeat?: boolean) => void
    failed?: () => void
    action?: (
        signal: AbortSignal,
        confirmation: Invocation['confirmation'],
        submitArguments?: Record<string, unknown>,
    ) => Promise<void | 'halt' | 'cancel'>
}

/** Each opening owns its baseline, including values captured before lazy preparation. */
function initializeContent(
    prepared: SurfaceContent,
    ownerValues: Record<string, FormValue>,
): SurfaceContent {
    const content = structuredClone(prepared)
    const editable = (
        schema: SchemaComponent[],
        values: Record<string, FormValue>,
        paths = new Set<string>(),
    ): Set<string> => {
        for (const node of schema) {
            if (
                node.hidden ||
                (node.hiddenWhen && evaluate(node.hiddenWhen, values))
            )
                continue
            const props = componentProps(node, values)
            if (props.disabled) continue
            if (typeof props.name === 'string') paths.add(props.name)
            editable(node.schema ?? [], values, paths)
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
            const props = node.props as unknown as FormProps
            const baseline = props.state
            const values = { ...baseline }
            for (const [path, expression] of Object.entries(bindings)) {
                if (!Object.hasOwn(baseline, path))
                    throw new Error(
                        `Surface fill target \`${path}\` is unavailable.`,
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
                paths,
            ).values
            const before = editable(schema, baseline)
            const after = editable(schema, settled)
            for (const path of paths) {
                if (!before.has(path) || !after.has(path))
                    throw new Error(
                        `Surface fill target \`${path}\` must remain editable.`,
                    )
            }
            props.state = settled
        }
    }
    initialize(content.schema)
    return content
}

type OpeningOptions = OpeningAction &
    Pick<Invocation, 'action' | 'color' | 'succeeded' | 'failed'> & {
        trigger?: HTMLElement
    }

interface SurfaceOwnerValue {
    componentKey: string
    parent: SurfaceOwnerValue | null
    open: (
        name: string,
        mountArguments?: Record<string, unknown>,
        options?: OpeningOptions,
    ) => void
}

const SurfaceOwnerContext = createContext<SurfaceOwnerValue | null>(null)

/** Opens a named surface registered on this schema component, including custom components. */
export function useSurface(componentKey: string) {
    let owner = useContext(SurfaceOwnerContext)
    while (owner && owner.componentKey !== componentKey) owner = owner.parent
    return {
        open: (
            name: string,
            mountArguments: Record<string, unknown> = {},
            options?: OpeningOptions,
        ) => {
            if (!owner)
                throw new Error('This component has no registered surfaces.')
            owner.open(name, mountArguments, options)
        },
    }
}

export function SurfaceOwner({
    componentKey,
    definitions,
    children,
    lifetime,
}: {
    componentKey: string
    definitions: Record<string, ModalSurfaceDefinition>
    children: ReactNode
    lifetime?: string
}) {
    const parent = useContext(SurfaceOwnerContext)
    const activity = useContext(SurfaceActivityContext)
    const scope = useContext(OperationScopeContext)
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
    return (
        <SurfaceOwnerContext.Provider
            value={{
                componentKey,
                parent,
                open: (
                    name,
                    mountArguments = {},
                    { trigger, ...opening } = {},
                ) => {
                    const definition = definitions[name]
                    if (!definition)
                        throw new Error(
                            `The surface \`${name}\` is not registered.`,
                        )
                    if (scope.disabled || scope.busy || active.has(name)) return
                    const values = structuredClone(form?.shownValues ?? {})
                    const instance: Invocation = {
                        id: nextId.current++,
                        name,
                        key: definition.key,
                        arguments: structuredClone(
                            invocationArguments(
                                mountArguments,
                                scope.arguments,
                            ),
                        ),
                        scope,
                        ...opening,
                        values,
                        content: definition.content
                            ? initializeContent(definition.content, values)
                            : null,
                        restoreFocus: true,
                        confirmation: {
                            trigger:
                                trigger ??
                                (document.activeElement instanceof HTMLElement
                                    ? document.activeElement
                                    : null),
                        },
                    }
                    activity?.childOpened()
                    for (const previous of retiring)
                        previous.restoreFocus = false
                    active.set(name, instance)
                    setInstances((current) => [...current, instance])
                },
            }}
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
    const methods = useComponentMethod(componentKey)
    const ownerForm = useContext(FormContext)
    const operation = useContext(OperationScopeContext)
    const parentActivity = useContext(SurfaceActivityContext)
    const latest = useRef({
        methods,
        ownerForm,
        definition,
        dispose,
        operation,
    })
    latest.current = { methods, ownerForm, definition, dispose, operation }
    const [content, setContent] = useState<SurfaceContent | null>(
        invocation.content,
    )
    const [error, setError] = useState<string | null>(null)
    const [attempt, setAttempt] = useState(0)
    const [discarding, setDiscarding] = useState(false)
    const [pending, setPending] = useState(false)
    const [open, setOpen] = useState(true)
    const writes = useRef(0)
    const submissions = useRef(0)
    const childVersion = useRef(0)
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
            throw new DOMException('The surface owner changed.', 'AbortError')
        }
    }
    const disposeCurrent = (
        reason: 'submitted' | 'cancelled' | 'dismissed',
    ) => {
        const target =
            reason === 'submitted'
                ? invocation.cancelParentActions
                : reason === 'dismissed'
                  ? invocation.cancelParentActionsOnClose
                  : undefined
        if (target)
            invocation.cancelParent = parentActivity?.cancellation(target)
        if (invocation.cancelParent) invocation.restoreFocus = false
        controller.current.abort()
        deactivate()
        setOpen(false)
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
    const activity = useMemo<SurfaceActivity>(
        () => ({
            get applyForm() {
                return latest.current.definition.applyForm ?? null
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
            beginSubmit: (guardParent = true) => {
                submissions.current++
                setPending(true)
                const releaseParent = guardParent
                    ? parentActivity?.beginWrite()
                    : undefined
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
            dirty: (owner, check) => {
                if (check) dirties.set(owner, check)
                else dirties.delete(owner)
            },
            close: finish,
            childOpened: () => {
                childVersion.current++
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
                return () => {
                    if (
                        controller.current.signal.aborted ||
                        version !== childVersion.current
                    )
                        return
                    invocation.cancelParent = above
                    closeWhenSettled.current = 'cancelled'
                    if (!finish()) setPending(true)
                }
            },
            submit: async (submitArguments) => {
                guard()
                if (activity.isBusy())
                    throw new Error('Wait for the current change to finish.')
                if (!invocation.action)
                    throw new Error('This surface has no opening operation.')
                const release = activity.beginSubmit(false)
                try {
                    const outcome = await invocation.action(
                        controller.current.signal,
                        invocation.confirmation,
                        submitArguments,
                    )
                    guard()
                    if (outcome === 'halt') return
                    if (outcome === 'cancel')
                        closeWhenSettled.current = 'cancelled'
                    else if (
                        latest.current.definition.closeAfterSubmit !== false
                    )
                        closeWhenSettled.current = 'submitted'
                } finally {
                    release()
                }
            },
            completed: (response, repeat) => {
                if (response.outcome === 'cancel')
                    closeWhenSettled.current = 'cancelled'
                else {
                    if (!response.completion || response.outcome === 'halt')
                        return
                    invocation.succeeded?.(response.result, repeat)
                    if (repeat || !response.completion.close) return
                    closeWhenSettled.current = 'submitted'
                }
                finish()
            },
        }),
        [],
    )
    useLayoutEffect(() => {
        if (controller.current.signal.aborted)
            controller.current = new AbortController()
        const lifetime = controller.current
        parentActivity?.dirty(activity, () =>
            [...dirties.values()].some((check) => check()),
        )
        return () => {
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
                !window.confirm('Discard unsaved changes?')
            )
                event.preventDefault()
        }
        window.addEventListener('beforeunload', unload)
        document.addEventListener('inertia:before', before)
        return () => {
            window.removeEventListener('beforeunload', unload)
            document.removeEventListener('inertia:before', before)
        }
    }, [open, definition.unsavedChangesAlert, dirties])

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
                setContent(initializeContent(prepared, invocation.values))
            })
            .catch((failure) => {
                if (
                    !preparation.signal.aborted &&
                    !controller.current.signal.aborted
                )
                    setError(failureMessage(failure))
            })
        return () => preparation.abort()
    }, [attempt])

    const transport = useMemo<FormTransport>(
        () =>
            async (request, signal, mode = 'read', repeat) => {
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
                            ...request.arguments,
                        }
                        const execute = () =>
                            latest.current.methods.write(
                                'applySurface',
                                methodArguments,
                                {
                                    signal: execution.signal,
                                    isCurrent: invocation.scope.isCurrent,
                                    onDetached: ({ result }) => {
                                        const applied =
                                            result as SurfaceResponse
                                        if (
                                            applied?.completion &&
                                            !applied.outcome
                                        )
                                            invocation.succeeded?.(
                                                applied.result,
                                                repeat,
                                            )
                                    },
                                },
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
                                        'Correct the errors in the surrounding form before continuing.',
                                    ],
                                }
                            }
                        } catch (failure) {
                            if (!execution.signal.aborted) invocation.failed?.()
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
                    return response
                } finally {
                    lifetime.removeEventListener('abort', abort)
                    signal?.removeEventListener('abort', abort)
                }
            },
        [],
    )
    const props = componentProps(definition, ownerForm?.shownValues ?? {})

    return (
        <SurfaceActivityContext.Provider value={activity}>
            <MethodTransportContext.Provider value={transport}>
                <FormContext.Provider value={null}>
                    <OperationScopeContext.Provider value={{}}>
                        <ButtonScopeContext.Provider value={{}}>
                            <FormTargets>
                                <ModalSurface
                                    open={open}
                                    onClosed={() => {
                                        // Release the child's focus trap before closing the next dialog.
                                        latest.current.dispose()
                                        invocation.cancelParent?.()
                                    }}
                                    props={props}
                                    submitActionColor={invocation.color}
                                    definition={definition}
                                    content={content}
                                    pending={pending}
                                    close={() => {
                                        activity.close()
                                        return false
                                    }}
                                    finalFocus={
                                        invocation.restoreFocus
                                            ? () =>
                                                  invocation.confirmation
                                                      .trigger?.isConnected
                                                      ? invocation.confirmation
                                                            .trigger
                                                      : null
                                            : 'none'
                                    }
                                >
                                    <p role={error ? 'alert' : 'status'}>
                                        {error ?? 'Loading…'}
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
                                                Try again
                                            </Button>
                                        )}
                                        <Button
                                            color="gray"
                                            onClick={activity.close}
                                        >
                                            Cancel
                                        </Button>
                                    </div>
                                </ModalSurface>
                                <Confirmation
                                    open={discarding}
                                    onOpenChange={(next) => {
                                        if (!next)
                                            closeWhenSettled.current = null
                                        setDiscarding(next)
                                    }}
                                    heading="Discard changes?"
                                    color="danger"
                                    description="Your changes in this surface will be lost."
                                    confirmLabel="Discard changes"
                                    cancelLabel="Keep editing"
                                    action={async () => {
                                        if (activity.isBusy())
                                            throw new Error(
                                                'Wait for the current change to finish.',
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
                </FormContext.Provider>
            </MethodTransportContext.Provider>
        </SurfaceActivityContext.Provider>
    )
}
