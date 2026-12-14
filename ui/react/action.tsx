import { ToolbarButton, ToolbarLink } from '@ui-sdk/react/toolbar'
import { useShortcut, useShortcutHint } from '@ui-sdk/react/shortcuts'
import { Tooltip, TooltipContent, TooltipTrigger } from '@ui-sdk/react/tooltip'
import {
    createContext,
    type HTMLAttributes,
    type ReactElement,
    type ReactNode,
    useContext,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { ActionProps, MethodResponse, ModalProps } from '../core/contract'
import { navigate, navigationUrl, NotificationsContext } from './action-effects'
import { useActionGroup } from './action-group'
import { ActionIcon, hasIcon } from './action-icon'
import { Badge } from './badge'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { FormContext } from './form'
import { failureMessage, hasValidationErrors } from './form-updates'
import { FormTargetsContext, submitters } from './form-targets'
import {
    invocationArguments,
    type OperationOptions,
    type OperationScope,
    OperationScopeContext,
} from './operation-scope'
import { SurfaceActivityContext } from './surface-context'
import { useSurface } from './use-surface'

interface ButtonScope {
    modalLabels?: ModalProps
    defaultFooter?: boolean
    submitActionColor?: string | null
    appendTo?: string
    toolbar?: boolean
    color?: string
    labelSuffix?: string
    className?: string
    attributes?: HTMLAttributes<HTMLElement> & {
        ref?: (element: HTMLElement | null) => void
    }
    componentKey?: string
}

/** Lets a component arrange schema buttons without replacing their renderers or operations. */
export const ButtonScopeContext = createContext<ButtonScope>({})

export function ButtonScope({
    value,
    children,
}: {
    value: ButtonScope & OperationScope
    children: ReactNode
}) {
    const {
        arguments: methodArguments,
        lifetime,
        isCurrent,
        run,
        disabled,
        busy,
        ...presentation
    } = value

    return (
        <OperationScopeContext.Provider
            value={{
                arguments: methodArguments,
                lifetime,
                isCurrent,
                run,
                disabled,
                busy,
            }}
        >
            <ButtonScopeContext.Provider
                value={{ color: 'gray', ...presentation }}
            >
                {children}
            </ButtonScopeContext.Provider>
        </OperationScopeContext.Provider>
    )
}

/** A schema control whose presentation is independent of navigation and server actions. */
export function Action({
    componentKey,
    arguments: defaults,
    size,
    outlined,
    iconPosition,
    labeledFrom,
    badge,
    tooltip,
    keyBindings,
    extraAttributes,
    postToUrl,
    openUrlInNewTab,
    openFromUrl,
    createAnother,
    successNotificationTitle,
    failureNotificationTitle,
    successRedirectUrl,
    dispatch,
    label,
    actionName,
    modalLabel,
    cancelParentActions,
    cancelParentActionsOnClose,
    color,
    presentation = 'button',
    icon,
    url,
    disabled = false,
    action,
    surface: configuredSurface,
    requiresConfirmation = true,
    submit,
    close,
}: ActionProps & { componentKey: string }) {
    const surface = requiresConfirmation ? configuredSurface : null
    const group = useActionGroup()
    const notify = useContext(NotificationsContext)
    const element = useRef<HTMLElement | null>(null)
    const scope = useContext(ButtonScopeContext)
    const operation = useContext(OperationScopeContext)
    const surfaces = useSurface(componentKey)
    const targets = useContext(FormTargetsContext)
    const activity = useContext(SurfaceActivityContext)
    const form = useContext(FormContext)
    const methods = useComponentMethod(action?.component ?? componentKey)
    const [pending, setPending] = useState(false)
    const [error, setError] = useState<string | null>(null)
    const running = useRef(false)
    const controller = useRef<AbortController | null>(null)

    const appendTo =
        action?.repeaterOperation === 'add' ? scope.appendTo : undefined
    useLayoutEffect(() => {
        setPending(false)
        setError(null)
        return () => {
            controller.current?.abort()
            controller.current = null
            running.current = false
        }
    }, [operation.lifetime, appendTo ? undefined : form?.resetVersion])

    const formKey = submit === true ? activity?.applyForm : submit
    const primary = scope.defaultFooter && componentKey === 'footer.submit'
    const blocked = disabled || operation.disabled
    const unavailable =
        blocked ||
        operation.busy ||
        pending ||
        Boolean(formKey && targets?.saved.has(formKey))
    const modalText =
        modalLabel && scope.modalLabels?.[`${modalLabel}ActionLabel`]
    const text = (modalText ?? label).trim() || 'Continue'
    const buttonColor =
        color ??
        (primary ? scope.submitActionColor : undefined) ??
        scope.color ??
        (close ? 'gray' : 'primary')
    const name = scope.labelSuffix ? `${text} ${scope.labelSuffix}` : text
    const safeUrl = navigationUrl(url)
    const keys = keyBindings?.join(' ')
    const hint = useShortcutHint(keys ?? '')
    useShortcut(unavailable ? null : keys, () => element.current?.click(), {
        description: text,
        layer: activity ? element : undefined,
    })
    const succeeded = (result: unknown, repeat = false) => {
        if (successNotificationTitle) notify?.success(successNotificationTitle)
        if (dispatch)
            window.dispatchEvent(new CustomEvent(dispatch, { detail: result }))
        const redirect = navigationUrl(successRedirectUrl)
        if (redirect && !repeat) window.location.assign(redirect)
    }
    const failed = () => {
        if (failureNotificationTitle) notify?.error(failureNotificationTitle)
    }

    const identity = JSON.stringify([
        safeUrl,
        defaults,
        createAnother,
        postToUrl,
        openUrlInNewTab,
        actionName,
        cancelParentActions,
        cancelParentActionsOnClose,
        submit,
        formKey,
        close,
        action?.method,
        action?.component,
        action?.repeaterOperation,
        action?.writing,
        action?.repeaterOperation ? undefined : action?.arguments,
        surface,
    ])
    const latest = useRef({ identity, unavailable, blocked })
    useLayoutEffect(() => {
        latest.current = { identity, unavailable, blocked }
    })

    const execute = async (
        signal?: AbortSignal,
        confirmation?: OperationOptions['confirmation'],
        supplied = defaults,
    ) => {
        if (
            signal &&
            (latest.current.unavailable || latest.current.identity !== identity)
        ) {
            throw new Error(
                'This action changed. Close the dialog and try again.',
            )
        }
        if (unavailable || running.current) return

        const cancelParents =
            !surface && action && cancelParentActions
                ? activity?.cancellation(cancelParentActions)
                : undefined
        const execution = new AbortController()
        signal?.throwIfAborted()
        const abort = () => execution.abort()
        // After agreement an append belongs to the surviving list, even if
        // a preceding save resets the confirmation that accepted it.
        if (!appendTo) signal?.addEventListener('abort', abort, { once: true })
        const executionSignal = execution.signal
        controller.current = execution
        running.current = true
        setPending(true)
        setError(null)
        let reportedByForm = false

        try {
            const invoke = async (): Promise<MethodResponse> => {
                if (submit) {
                    if (formKey == null) {
                        if (!activity)
                            throw new Error(
                                'This button must be inside a surface.',
                            )
                        await activity.submit(supplied)
                        return { result: null }
                    }
                    const target = targets?.forms.get(formKey)
                    if (!target)
                        throw new Error(
                            `The form \`${formKey}\` is not mounted.`,
                        )
                    submitters.set(target, {
                        arguments: supplied,
                        createAnother,
                    })
                    try {
                        target.requestSubmit()
                    } finally {
                        submitters.delete(target)
                    }
                    return { result: null }
                }

                if (close) {
                    if (!activity)
                        throw new Error('This button must be inside a surface.')
                    if (!activity.close())
                        throw new Error(
                            'Wait for the current change to finish.',
                        )
                    return { result: null }
                }

                if (!action) return { result: null }
                const methodArguments = invocationArguments(
                    { ...action.arguments, ...supplied },
                    operation.arguments,
                )
                try {
                    if (action.writing)
                        return await methods.write(
                            action.method,
                            methodArguments,
                            {
                                signal: executionSignal,
                                appendTo,
                                canStart: () =>
                                    !latest.current.blocked &&
                                    latest.current.identity === identity,
                                isCurrent: operation.isCurrent,
                                onDetached: (response) => {
                                    if (
                                        !response.outcome &&
                                        !hasValidationErrors(response)
                                    )
                                        succeeded(response.result)
                                },
                            },
                        )
                    return await methods.read(
                        action.method,
                        methodArguments,
                        executionSignal,
                    )
                } catch (failure) {
                    executionSignal.throwIfAborted()
                    reportedByForm = Boolean(form && action.writing)
                    throw new Error(failureMessage(failure))
                }
            }
            const response =
                operation.run && action
                    ? await operation.run(
                          invoke,
                          action.component ?? componentKey,
                          {
                              expectsItemChange: !!action.repeaterOperation,
                              confirmation,
                          },
                      )
                    : await invoke()
            executionSignal.throwIfAborted()
            if (signal && hasValidationErrors(response))
                throw new Error(
                    'Correct the errors in the surrounding form before continuing.',
                )
            if (response.outcome) return response.outcome
            if (safeUrl) navigate(safeUrl, { postToUrl, openUrlInNewTab })
            if (action) succeeded(response.result)
            cancelParents?.()
        } catch (failure) {
            executionSignal.throwIfAborted()
            failed()
            const message =
                failure instanceof Error
                    ? failure.message
                    : failureMessage(failure)
            if (
                group &&
                !surface &&
                !failureNotificationTitle &&
                !reportedByForm
            ) {
                notify?.error(message)
            } else if ((!surface || signal?.aborted) && !reportedByForm) {
                if (form && action?.writing) form.reportFailure(message)
                else setError(message)
            }
            throw new Error(message)
        } finally {
            signal?.removeEventListener('abort', abort)
            if (controller.current === execution) {
                controller.current = null
                running.current = false
                setPending(false)
            }
        }
    }

    const open = (trigger?: HTMLElement, mount?: Record<string, unknown>) => {
        if (!surface || unavailable) return
        setError(null)
        try {
            const supplied = { ...defaults, ...mount }
            surfaces.open(surface, supplied, {
                trigger: group?.trigger() ?? trigger,
                color: buttonColor,
                actionName,
                cancelParentActions,
                cancelParentActionsOnClose,
                succeeded,
                failed,
                action:
                    action || safeUrl || submit || close
                        ? (signal, confirmation, submitArguments) =>
                              execute(signal, confirmation, {
                                  ...supplied,
                                  ...submitArguments,
                              })
                        : undefined,
            })
        } catch (failure) {
            setError(
                failure instanceof Error
                    ? failure.message
                    : failureMessage(failure),
            )
        }
    }
    const openedFromUrl = useRef(false)
    useEffect(() => {
        if (!surface || unavailable || !componentKey) return
        if (
            openFromUrl &&
            !activity &&
            !openedFromUrl.current &&
            new URLSearchParams(location.search).get('action') === componentKey
        ) {
            openedFromUrl.current = true
            open(element.current ?? undefined)
        }
        const listener = (event: Event) => {
            if (
                !(event instanceof CustomEvent) ||
                event.defaultPrevented ||
                event.detail?.key !== componentKey
            )
                return
            event.preventDefault()
            open(undefined, event.detail.mount)
        }
        window.addEventListener('filament:open-action', listener)
        return () =>
            window.removeEventListener('filament:open-action', listener)
    })

    const graphic = hasIcon(icon) ? <ActionIcon icon={icon} /> : null
    const content = (
        <>
            {iconPosition !== 'after' && graphic}
            {(presentation !== 'icon' || !graphic || group) &&
                (labeledFrom && graphic && !group ? (
                    <span className="fi-btn-label" data-from={labeledFrom}>
                        {text}
                    </span>
                ) : (
                    text
                ))}
            {iconPosition === 'after' && graphic}
            {badge && <Badge color={buttonColor}>{badge}</Badge>}
        </>
    )
    const scoped =
        scope.componentKey === undefined || scope.componentKey === componentKey
            ? scope.attributes
            : undefined
    const attributes = {
        ...Object.fromEntries(
            Object.entries(extraAttributes ?? {}).filter(([key]) =>
                /^(?:id|title|aria-describedby|data-(?!fi-)[\w-]+)$/.test(key),
            ),
        ),
        ...scoped,
        ref: (node: HTMLElement | null) => {
            element.current = node
            if (primary && formKey && targets) {
                if (node) targets.primarySubmitters.set(formKey, node)
                else targets.primarySubmitters.delete(formKey)
            }
            scoped?.ref?.(node)
        },
        size,
        'aria-keyshortcuts': keys ? hint.ariaKeyshortcuts : undefined,
        color: buttonColor,
        variant:
            presentation === 'link' || outlined
                ? ('outlined' as const)
                : ('solid' as const),
        className: [
            presentation === 'link' && 'fi-btn-link',
            presentation === 'icon' && !group && 'fi-btn-icon-only',
            extraAttributes?.class,
            scope.className,
        ]
            .filter(Boolean)
            .join(' '),
        disabled: unavailable,
        focusableWhenDisabled:
            pending || Boolean(operation.busy) || Boolean(scope.toolbar),
        'aria-label': name,
        'aria-busy': pending || undefined,
        'aria-haspopup': surface ? ('dialog' as const) : undefined,
        'data-fi-action': componentKey || undefined,
        'data-fi-surface-close': close ? '' : undefined,
    }

    const wrap = (control: ReactElement, link: boolean) => {
        if (group) return group.wrap(control, link)
        if (!tooltip) return control
        return (
            <Tooltip>
                <TooltipTrigger render={control} />
                <TooltipContent className="fi-btn-tooltip">
                    {tooltip}
                </TooltipContent>
            </Tooltip>
        )
    }
    if (safeUrl && !surface && !postToUrl) {
        const link = (
            <Button
                {...attributes}
                render={
                    <a
                        href={safeUrl}
                        target={openUrlInNewTab ? '_blank' : undefined}
                        rel={openUrlInNewTab ? 'noopener' : undefined}
                    />
                }
            >
                {content}
            </Button>
        )

        return wrap(scope.toolbar ? <ToolbarLink render={link} /> : link, true)
    }

    const trigger = (
        <Button
            {...attributes}
            type="button"
            onClick={(event) => {
                if (!surface) {
                    void execute().catch(() => {})
                    return
                }
                open(event.currentTarget)
            }}
        >
            {content}
        </Button>
    )

    return (
        <>
            {wrap(
                scope.toolbar ? (
                    <ToolbarButton disabled={unavailable} render={trigger} />
                ) : (
                    trigger
                ),
                false,
            )}
            {error && (
                <p className="fi-modal-error" role="alert">
                    {error}
                </p>
            )}
        </>
    )
}
