import { ToolbarButton, ToolbarLink } from '@ui-sdk/react/toolbar'
import {
    createContext,
    type HTMLAttributes,
    type ReactNode,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { ActionProps, MethodResponse, ModalProps } from '../core/contract'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { FormContext } from './form'
import { failureMessage } from './form-updates'
import { FormTargetsContext } from './form-targets'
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

const icons: Record<string, string> = {
    plus: 'M12 5v14M5 12h14',
    trash: 'M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7',
    copy: 'M9 9h12v12H9zM15 9V3H3v12h6',
    'arrow-up': 'M12 20V4M5 11l7-7 7 7',
    'arrow-down': 'M12 4v16M5 13l7 7 7-7',
    'arrow-right': 'M4 12h16M13 5l7 7-7 7',
    'external-link': 'M14 3h7v7M21 3L10 14M10 3H3v18h18v-7',
}

/** A schema control whose presentation is independent of navigation and server actions. */
export function Action({
    componentKey,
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
        (componentKey === 'footer.submit'
            ? scope.submitActionColor
            : undefined) ??
        scope.color ??
        (close ? 'gray' : 'primary')
    const name = scope.labelSuffix ? `${text} ${scope.labelSuffix}` : text
    const safeUrl =
        url &&
        URL.canParse(url, 'https://filament.invalid') &&
        ['http:', 'https:', 'mailto:', 'tel:'].includes(
            new URL(url, 'https://filament.invalid').protocol,
        )
            ? url
            : null

    const identity = JSON.stringify([
        safeUrl,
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
                        await activity.submit()
                        return { result: null }
                    }
                    const target = targets?.forms.get(formKey)
                    if (!target)
                        throw new Error(
                            `The form \`${formKey}\` is not mounted.`,
                        )
                    target.requestSubmit()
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
                    action.arguments,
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
                            },
                        )
                    return {
                        result: await methods.call(
                            action.method,
                            methodArguments,
                            executionSignal,
                        ),
                    }
                } catch (failure) {
                    executionSignal.throwIfAborted()
                    reportedByForm = Boolean(form && action.writing)
                    throw new Error(failureMessage(failure))
                }
            }
            if (operation.run && action)
                await operation.run(invoke, action.component ?? componentKey, {
                    expectsItemChange: !!action.repeaterOperation,
                    confirmation,
                })
            else await invoke()
            executionSignal.throwIfAborted()
            if (safeUrl) window.location.assign(safeUrl)
            cancelParents?.()
        } catch (failure) {
            executionSignal.throwIfAborted()
            const message =
                failure instanceof Error
                    ? failure.message
                    : failureMessage(failure)
            if ((!surface || signal?.aborted) && !reportedByForm) {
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

    const content = (
        <>
            {icon && icons[icon] && (
                <svg
                    className="fi-btn-icon"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    strokeWidth="1.5"
                    aria-hidden="true"
                >
                    <path d={icons[icon]} />
                </svg>
            )}
            {(presentation !== 'icon' || !icon || !icons[icon]) && text}
        </>
    )
    const attributes = {
        ...(scope.componentKey === undefined ||
        scope.componentKey === componentKey
            ? scope.attributes
            : {}),
        color: buttonColor,
        variant:
            presentation === 'link'
                ? ('outlined' as const)
                : ('solid' as const),
        className: [
            presentation === 'link' && 'fi-btn-link',
            presentation === 'icon' && 'fi-btn-icon-only',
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
        'data-fi-surface-close': close ? '' : undefined,
    }

    if (safeUrl && !surface) {
        const link = (
            <Button {...attributes} render={<a href={safeUrl} />}>
                {content}
            </Button>
        )

        return scope.toolbar ? <ToolbarLink render={link} /> : link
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
                setError(null)
                try {
                    surfaces.open(
                        surface,
                        {},
                        {
                            trigger: event.currentTarget,
                            color: buttonColor,
                            actionName,
                            cancelParentActions,
                            cancelParentActionsOnClose,
                            action:
                                action || safeUrl || submit || close
                                    ? execute
                                    : undefined,
                        },
                    )
                } catch (failure) {
                    setError(
                        failure instanceof Error
                            ? failure.message
                            : failureMessage(failure),
                    )
                }
            }}
        >
            {content}
        </Button>
    )

    return (
        <>
            {scope.toolbar ? (
                <ToolbarButton disabled={unavailable} render={trigger} />
            ) : (
                trigger
            )}
            {error && (
                <p className="fi-modal-error" role="alert">
                    {error}
                </p>
            )}
        </>
    )
}
