import { Button as ButtonRoot } from '@ui-sdk/react/button'
import { ToolbarButton, ToolbarLink } from '@ui-sdk/react/toolbar'
import { useShortcut, useShortcutHint } from '@ui-sdk/react/shortcuts'
import {
    createContext,
    type HTMLAttributes,
    type ReactElement,
    type ReactNode,
    type Ref,
    type RefObject,
    useCallback,
    useContext,
    useEffect,
    useImperativeHandle,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'
import { createPortal } from 'react-dom'

import type {
    ActionGroupProps,
    ActionProps,
    ActionReplacement,
    FormValue,
    MethodResponse,
    ModalProps,
} from '../core/contract'
import { sameValue } from '../core/expression'
import {
    navigate,
    navigationUrl,
    notifyError,
    notifyOutcome,
} from './action-effects'
import {
    redirectWithNotifications,
    sendNotification,
} from './notification-queue'
import { useActionGroup } from './dropdown'
import { recovered, writeAction } from './action-receipt'
import { ActionStatus, notifyAccepted } from './action-status'
import { actionAttributes, actionTrigger, withBadge } from './action-trigger'
import { Button, type ButtonProps } from './button'
import { useComponentMethod } from './component-methods'
import { FormContext, useFieldState } from './form'
import {
    blocksResubmission,
    failureMessage,
    hasValidationErrors,
    outcomeMessage,
} from './form-updates'
import type { ItemEdit } from './local-items'
import { FormTargetsContext, submitters } from './form-targets'
import {
    componentScope,
    invocationArguments,
    submissionBlockKey,
    type OperationOptions,
    type OperationScope,
    OperationScopeContext,
} from './operation-scope'
import {
    type ModalActions,
    SurfaceActivityContext,
    TableScopeContext,
} from './surface-context'
import { useTranslations } from './translations'
import { useSurface } from './use-surface'
import { withTooltip } from './tooltip'

interface ButtonScope {
    inertia?: boolean
    formSubmitter?: RefObject<HTMLElement | null>
    validationRoot?: RefObject<HTMLElement | null>
    /** The local operation for a button without a server action. */
    onPress?: () => void
    edit?: () => ItemEdit
    /** A drag handle invokes its action on drop instead of on click. */
    drop?: Ref<(items: string[]) => void>
    /** A picker supplies arguments before opening or executing the action. */
    picker?: (
        trigger: ReactElement<ButtonProps>,
        choose: (values: Record<string, unknown>) => void,
        tooltip?: string | null,
    ) => ReactNode
    modalLabels?: ModalProps
    modalActions?: ModalActions
    footerForm?: string
    defaultFooter?: boolean
    submitBlocked?: boolean
    submitActionColor?: string | null
    appendTo?: string
    toolbar?: boolean
    color?: string
    labelSuffix?: string
    dropdownPlacement?: ActionGroupProps['dropdownPlacement']
    shortcutsDisabled?: boolean
    alternateTrigger?: Ref<(trigger: HTMLElement) => void>
    /** The built-in icon alias for a button without its own icon. */
    defaultIcon?: string
    className?: string
    attributes?: HTMLAttributes<HTMLElement> & {
        ref?: (element: HTMLElement | null) => void
    }
    componentKey?: string
    /** Replaces the button's label and styling, such as with an entry's value that runs the action. */
    content?: ReactNode
    /** Replaces the button's tooltip, such as with the tooltip of an entry's value that runs the action. */
    tooltip?: string
    /** Draws buttons inside an input's frame in their color alone, without a fill. */
    attached?: boolean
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
        submissionScope,
        forComponent,
        beginSurface,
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
                submissionScope,
                forComponent,
                beginSurface,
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

// Failures a notification already reported, so the dialog doesn't report them again.
const reported = new WeakSet<Error>()

/** A schema control whose presentation is independent of navigation and server actions. */
export function Action({
    componentKey,
    retryable,
    hiddenTrigger: hideTrigger,
    arguments: defaults,
    size,
    outlined,
    hiddenLabel,
    iconPosition,
    iconSize,
    labeledFrom,
    badge,
    badgeColor,
    tooltip,
    keyBindings,
    extraAttributes,
    postToUrl,
    openUrlInNewTab,
    openFromUrl,
    resetFormAfterSubmit,
    successNotification,
    failureNotification,
    successNotificationTitle,
    failureNotificationTitle,
    successRedirectUrl,
    failureRedirectUrl,
    label,
    actionName,
    modalLabel,
    cancelParentActions,
    cancelParentActionsOnClose,
    color,
    trigger: kind = 'button',
    icon: ownIcon,
    url,
    disabled = false,
    action,
    surface: configuredSurface,
    surfaceKey,
    requiresConfirmation = true,
    validateParentForm,
    submit,
    refreshForm,
    close,
}: ActionProps & { componentKey: string; surfaceKey?: string }) {
    const t = useTranslations()
    const surface = requiresConfirmation ? configuredSurface : null
    const group = useActionGroup()
    const element = useRef<HTMLElement | null>(null)
    const scope = useContext(ButtonScopeContext)
    const icon = ownIcon || scope.defaultIcon
    const address = scope.footerForm
        ? `footer.${componentKey.slice(scope.footerForm.length + '.modalFooter.'.length)}`
        : componentKey
    const operation = componentScope(
        useContext(OperationScopeContext),
        componentKey,
    )
    const surfaces = useSurface(componentKey)
    const targets = useContext(FormTargetsContext)
    const tableScope = useContext(TableScopeContext)
    const activity = useContext(SurfaceActivityContext)
    // A write from a dialog opened by a table action skips the table's transport.
    const inTable = tableScope?.activity === activity
    const modal = scope.modalActions ?? activity
    const form = useContext(FormContext)
    const enclosingForm = useFieldState()
    const methods = useComponentMethod(action?.component ?? componentKey)
    const [pending, setPending] = useState(false)
    const [submitting, setSubmitting] = useState(false)
    const [validating, setValidating] = useState(false)
    const validation = useRef<AbortController | null>(null)
    const blockAddress = submissionBlockKey(address, operation)
    const block = targets?.getBlock(blockAddress)
    const requestId = block?.requestId
    const running = useRef(false)
    const controller = useRef<{
        execution: AbortController
        owned: boolean
    } | null>(null)

    const appendTo =
        action?.repeaterOperation === 'add' ? scope.appendTo : undefined
    useLayoutEffect(() => {
        setPending(false)
        setValidating(false)
        return () => {
            validation.current?.abort()
            validation.current = null
            if (controller.current?.owned) controller.current.execution.abort()
            controller.current = null
            running.current = false
        }
    }, [
        componentKey,
        operation.lifetime,
        appendTo ? undefined : form?.resetVersion,
    ])

    const implicitForm = scope.modalActions
        ? scope.modalActions.applyForm
        : (enclosingForm?.componentKey ?? activity?.applyForm)
    const formKey = submit === true ? implicitForm : submit
    const refreshKey =
        refreshForm?.form === true ? implicitForm : refreshForm?.form
    const targetKey = formKey ?? refreshKey
    const primary =
        (scope.modalLabels || scope.footerForm) && address === 'footer.submit'
    const saving = submitting || (!!submit && pending)
    const blocked =
        disabled ||
        submitting ||
        operation.disabled ||
        !!block ||
        (submit && !formKey && scope.submitBlocked) ||
        (targetKey &&
            targetKey === enclosingForm?.componentKey &&
            (enclosingForm.submitting || form?.uploading)) ||
        ((validateParentForm || action?.savesFormComponent) && form?.uploading)
    const unavailable =
        blocked ||
        operation.busy ||
        pending ||
        Boolean(
            targetKey &&
            (targets?.busyForms.has(targetKey) || targets?.getBlock(targetKey)),
        )
    const modalText =
        modalLabel && scope.modalLabels?.[`${modalLabel}ActionLabel`]
    const text = (modalText ?? label).trim()
    const accessibleText = text || t('filament-actions::trigger.continue.label')
    const buttonColor =
        color ??
        (primary && scope.defaultFooter
            ? scope.submitActionColor
            : undefined) ??
        scope.color ??
        (close ? 'gray' : 'primary')
    const name = scope.labelSuffix
        ? `${accessibleText} ${scope.labelSuffix}`
        : accessibleText
    const safeUrl = navigationUrl(url)
    const hiddenTrigger = hideTrigger || (scope.formSubmitter && !label)
    const keys = hiddenTrigger ? undefined : keyBindings?.join(' ')
    const hint = useShortcutHint(keys ?? '')
    useShortcut(
        unavailable || scope.shortcutsDisabled ? null : keys,
        () => element.current?.click(),
        {
            description: accessibleText,
            layer: activity ? element : undefined,
        },
    )
    const bindRefresh = () => {
        if (!refreshForm) return
        const refresh = refreshKey && targets?.refreshers.get(refreshKey)
        if (!refresh)
            throw new Error(t('filament-actions::feedback.refresh_unavailable'))

        // A pending write or an open dialog can outlive the target draft.
        const current = () => targets?.refreshers.get(refreshKey) === refresh
        return {
            current,
            run: async () => {
                if (!current())
                    throw new Error(
                        t('filament-actions::feedback.refresh_changed'),
                    )
                return refresh(refreshForm.only)
            },
        }
    }
    const succeeded = async (
        wrote: boolean,
        skipRedirect: boolean,
        refresh?: ReturnType<typeof bindRefresh>,
        success?: MethodResponse['actionSuccess'],
    ) => {
        if (wrote && !inTable)
            for (const table of targets?.tables ?? []) table()
        // A response with `actionSuccess` sends its own notification about the saved record.
        if (!success && (successNotification || successNotificationTitle)) {
            sendNotification({
                status: 'success',
                ...(successNotification ?? {
                    title: successNotificationTitle!,
                }),
            })
        }
        if (refresh) {
            try {
                await refresh.run()
            } catch {
                notifyError(t('filament-actions::feedback.refresh_failed'))
            }
        }
        const redirect = navigationUrl(
            success?.redirectUrl ?? successRedirectUrl,
        )
        if (redirect && !skipRedirect) void redirectWithNotifications(redirect)
    }
    const failureNotice = failureNotification ?? failureNotificationTitle
    const failed = (invalid: boolean) => {
        if (failureNotice) notifyError(failureNotice)
        const redirect = navigationUrl(failureRedirectUrl)
        // Leave the page alone, so the user can correct invalid input.
        if (redirect && !invalid) void redirectWithNotifications(redirect)
    }

    const identity = JSON.stringify([
        safeUrl,
        defaults,
        resetFormAfterSubmit,
        postToUrl,
        openUrlInNewTab,
        actionName,
        cancelParentActions,
        cancelParentActionsOnClose,
        submit,
        formKey,
        refreshForm,
        refreshKey,
        close,
        action?.method,
        action?.component,
        action?.repeaterOperation,
        action?.savesFormComponent,
        action?.writing,
        action?.repeaterOperation ? undefined : action?.arguments,
        validateParentForm,
        surface,
        surface && surfaceKey,
    ])
    const latest = useRef({ identity, unavailable, blocked })
    useLayoutEffect(() => {
        latest.current = { identity, unavailable, blocked }
    })
    const dialogs = targets?.actions.dialogs
    const canExecute = (expected: string, queued: boolean) =>
        latest.current.identity === expected &&
        !(queued ? latest.current.blocked : latest.current.unavailable)

    const execute = async (
        signal?: AbortSignal,
        confirmation?: OperationOptions['confirmation'],
        opening = defaults,
        submitArguments?: Record<string, unknown>,
        refresh?: ReturnType<typeof bindRefresh>,
    ) => {
        const supplied = submitArguments
            ? { ...opening, ...submitArguments }
            : opening
        // A refreshed schema can move the trigger while its dialog stays mounted.
        const current = (queued: boolean) =>
            signal && dialogs && componentKey
                ? (dialogs.get(address)?.canExecute(identity, queued) ?? false)
                : canExecute(identity, queued)
        if (signal && !current(false)) {
            throw new Error(t('filament-actions::feedback.action_changed'))
        }
        if (unavailable || running.current) return

        const version = targets?.actions.version
        const trigger =
            confirmation?.trigger ??
            group?.trigger() ??
            element.current ??
            undefined
        const cancelParents =
            (action || refreshForm) && cancelParentActions
                ? activity?.cancellation(cancelParentActions)
                : undefined
        const transition = (replacement?: ActionReplacement) => {
            if (cancelParents) cancelParents(replacement)
            else if (replacement && targets && version !== undefined) {
                targets.actions.replace({
                    source: address,
                    actionName,
                    lifetime: operation.lifetime,
                    replacement,
                    trigger,
                    version,
                    unavailable: () =>
                        notifyError(
                            t('filament-actions::feedback.next_unavailable'),
                        ),
                })
            }
        }
        const execution = new AbortController()
        signal?.throwIfAborted()
        const abort = () => execution.abort()
        const watchDialog = () =>
            signal?.addEventListener('abort', abort, { once: true })
        // An append can survive a preceding save resetting its confirmation.
        // Watch for its own response removing the dialog only once it starts.
        if (!appendTo) watchDialog()
        const executionSignal = execution.signal
        controller.current = { execution, owned: !signal }
        running.current = true
        setPending(true)
        let reportedByForm = false
        let detached = false
        let invalid = false

        try {
            refresh ??= bindRefresh()
            if (refresh && !refresh.current())
                throw new Error(t('filament-actions::feedback.refresh_changed'))
            const invoke = async (): Promise<MethodResponse> => {
                // Re-enter the same action, including any confirmation. Menu items have no persistent trigger.
                const confirmedBy = document.activeElement
                const reopen = (trigger: HTMLElement) => {
                    if (!signal || signal.aborted)
                        return opener.current(trigger, opening)

                    // `closeAfterSubmit(false)` kept this confirmation open under the review.
                    if (confirmedBy instanceof HTMLElement) confirmedBy.focus()
                    return true
                }
                const retry =
                    group || hiddenTrigger
                        ? undefined
                        : {
                              label: accessibleText,
                              target: () =>
                                  canExecute(identity, false)
                                      ? element.current
                                      : null,
                              reopen: surface ? reopen : undefined,
                          }
                if (submit) {
                    if (formKey == null) {
                        if (!modal)
                            throw new Error(
                                t(
                                    'filament-actions::feedback.surface_required',
                                ),
                            )
                        await modal.submit(supplied)
                        return { result: null }
                    }
                    const target = targets?.forms.get(formKey)
                    if (!target)
                        throw new Error(
                            t('filament-actions::feedback.form_unavailable', {
                                form: formKey,
                            }),
                        )
                    submitters.set(target, {
                        arguments: supplied,
                        resetFormAfterSubmit,
                        trigger,
                        setSubmitting,
                        retry,
                    })
                    try {
                        // Named controls can shadow the form's own methods.
                        HTMLFormElement.prototype.requestSubmit.call(target)
                    } finally {
                        submitters.delete(target)
                    }
                    return { result: null }
                }

                if (close) {
                    if (!modal)
                        throw new Error(
                            t('filament-actions::feedback.surface_required'),
                        )
                    if (!modal.close())
                        throw new Error(t('filament-actions::feedback.busy'))
                    return { result: null }
                }

                if (!action) {
                    if (refresh && !(await refresh.run()))
                        return { result: null, outcome: 'halt' }
                    scope.onPress?.()
                    return { result: null }
                }
                const methodArguments = invocationArguments(
                    { ...action.arguments, ...supplied },
                    operation.arguments,
                )
                try {
                    if (action.writing)
                        return await writeAction(
                            methods,
                            action.method,
                            methodArguments,
                            {
                                retry,
                                retryable,
                                signal: executionSignal,
                                menuTrigger: group?.trigger(),
                                savesFormComponent: action.savesFormComponent,
                                validationRoot: scope.validationRoot,
                                edit: scope.edit?.(),
                                appendTo,
                                canStart: () => {
                                    if (appendTo) watchDialog()
                                    return (
                                        current(true) &&
                                        (!refresh || refresh.current())
                                    )
                                },
                                isCurrent: operation.isCurrent,
                                onDetached: () => {
                                    // The repeater still has to accept the result before we can close a parent.
                                    detached = true
                                },
                            },
                            t,
                        )
                    return await methods.read(
                        action.method,
                        methodArguments,
                        executionSignal,
                    )
                } catch (failure) {
                    executionSignal.throwIfAborted()
                    reportedByForm = Boolean(form && action.writing)
                    throw new Error(failureMessage(failure, t))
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
            if (!detached) executionSignal.throwIfAborted()
            if (response.conflict || response.savedWithoutReload) return 'halt'
            if (hasValidationErrors(response)) {
                if (!signal || detached) return
                invalid = true
                throw new Error(
                    t('filament-actions::feedback.parent_form_invalid'),
                )
            }
            if (response.outcome === 'accepted' && response.requestId) {
                targets?.block(blockAddress, { requestId: response.requestId })
                notifyAccepted(response.requestId, t)
                return 'cancel' as const
            }
            if (notifyOutcome(response, failureNotice, t)) {
                const blocked = blocksResubmission(response)
                if (blocked)
                    targets?.block(blockAddress, {
                        message: outcomeMessage(response, t)!,
                        completed:
                            recovered in response &&
                            response[recovered] === true,
                        requestId: response.requestId,
                    })
                if (signal && !detached) return { blocked }
                return
            }
            if (response.outcome === 'halt' || response.outcome === 'cancel')
                return response.outcome
            if (safeUrl)
                await navigate(
                    safeUrl,
                    { postToUrl, openUrlInNewTab },
                    scope.inertia,
                    t,
                )
            if (action || refresh)
                await succeeded(
                    !!action?.writing,
                    !!response.replacement,
                    action ? refresh : undefined,
                )
            if (signal && !detached) return response.replacement
            if (
                response.replacement ||
                confirmation?.closeAfterSubmit !== false
            )
                transition(response.replacement)
        } catch (failure) {
            if (!detached) executionSignal.throwIfAborted()
            failed(invalid)
            const message =
                failure instanceof Error
                    ? failure.message
                    : failureMessage(failure, t)
            const error = new Error(message)
            // `failed()` sent any configured notification. Otherwise the button
            // in the dialog reports the failure, since the dialog covers the form.
            if (
                failureNotice ||
                (failure instanceof Error && reported.has(failure))
            )
                reported.add(error)
            else if ((!surface || signal?.aborted) && !reportedByForm) {
                notifyError(message)
                reported.add(error)
            }
            throw error
        } finally {
            signal?.removeEventListener('abort', abort)
            if (controller.current?.execution === execution) {
                controller.current = null
                running.current = false
                setPending(false)
            }
        }
    }

    const open = (
        trigger?: HTMLElement,
        mount?: Record<string, unknown>,
        replacing = false,
        validated = false,
    ): boolean => {
        if (!surface || unavailable || validation.current) return false
        try {
            // The browser can't focus an invalid field once the dialog makes the form inert.
            const target = formKey && targets?.forms.get(formKey)
            if (
                target &&
                !Element.prototype.hasAttribute.call(target, 'novalidate') &&
                !HTMLFormElement.prototype.reportValidity.call(target)
            )
                return false

            const supplied = { ...defaults, ...mount }
            // A replacement can forward the row arguments it received. The row still owns them.
            if (replacing && mount && operation.arguments) {
                for (const [name, value] of Object.entries(
                    operation.arguments,
                )) {
                    if (!Object.hasOwn(mount, name)) continue
                    if (
                        !sameValue(
                            mount[name] as FormValue,
                            value as FormValue,
                        ) ||
                        (defaults && Object.hasOwn(defaults, name))
                    )
                        return false
                    delete supplied[name]
                }
            }
            if (validateParentForm && !validated) {
                if (!surfaces.canOpen(surface)) return false
                if (!form)
                    throw new Error(
                        t('filament-actions::feedback.parent_form_required'),
                    )
                const request = new AbortController()
                const version = targets?.actions.version
                validation.current = request
                setValidating(true)
                void form
                    .write(
                        componentKey,
                        'validateParentForm',
                        {},
                        {
                            signal: request.signal,
                            menuTrigger: group?.trigger(),
                            canStart: () => canExecute(identity, true),
                            isCurrent: operation.isCurrent,
                        },
                    )
                    .then(
                        (response) => {
                            if (
                                request.signal.aborted ||
                                response.outcome ||
                                hasValidationErrors(response) ||
                                version !== targets?.actions.version ||
                                !canExecute(identity, false)
                            )
                                return
                            validation.current = null
                            opener.current(trigger, mount, replacing, true)
                        },
                        () => {
                            // The parent form reports validation request failures.
                        },
                    )
                    .finally(() => {
                        if (request.signal.aborted) return
                        validation.current = null
                        setValidating(false)
                    })
                return true
            }
            const refresh = bindRefresh()
            return surfaces.open(surface, supplied, {
                source: address,
                retryable,
                trigger: trigger ?? group?.trigger() ?? undefined,
                color: buttonColor,
                actionName,
                cancelParentActions,
                cancelParentActionsOnClose,
                canStart: () =>
                    (!refresh || refresh.current()) &&
                    (dialogs?.get(address)?.canApply() ??
                        !latest.current.blocked),
                succeeded: (skipRedirect, success) =>
                    void succeeded(true, skipRedirect, refresh, success),
                failed: () => failed(false),
                failure: failureNotice ?? undefined,
                action:
                    action ||
                    safeUrl ||
                    submit ||
                    refresh ||
                    close ||
                    scope.onPress
                        ? (signal, confirmation, submitArguments) =>
                              execute(
                                  signal,
                                  confirmation,
                                  supplied,
                                  submitArguments,
                                  refresh,
                              )
                        : undefined,
            })
        } catch (failure) {
            notifyError(
                failure instanceof Error
                    ? failure.message
                    : failureMessage(failure, t),
            )
            return false
        }
    }
    const opener = useRef(open)
    useLayoutEffect(() => {
        opener.current = open
    })
    useLayoutEffect(() => {
        if (!dialogs || !surface || !componentKey) return
        return dialogs.register(address, {
            canExecute,
            canApply: () => !latest.current.blocked,
            open: (trigger, mount, transition) => {
                if (transition && transition.lifetime !== operation.lifetime)
                    return false
                return opener.current(trigger, mount, !!transition)
            },
        })
    }, [dialogs, surface, componentKey, address, operation.lifetime])
    useEffect(() => {
        if (!surface || unavailable || !componentKey || !targets) return
        const link = openFromUrl && !activity && urlLink(componentKey)
        if (link && !targets.actions.openedFromUrl.has(link)) {
            // The parent form installs its write queue after its children's effects.
            let cancelled = false
            queueMicrotask(() => {
                if (cancelled || targets.actions.openedFromUrl.has(link)) return
                targets.actions.openedFromUrl.add(link)
                opener.current(group?.trigger() ?? element.current ?? undefined)
            })
            return () => {
                cancelled = true
            }
        }
    })

    // `?action=` names the action or its full key. A row action also needs
    // `?tableActionRecord=` to name its record. Each link opens one dialog.
    function urlLink(key: string) {
        const query = new URLSearchParams(location.search)
        const record = tableScope?.recordKey
        if (record !== undefined)
            return query.get('tableActionRecord') === record &&
                query.get('tableAction') === actionName
                ? `tableAction:${actionName}:${record}`
                : undefined
        const requested = query.get('action')
        return requested && (requested === key || requested === actionName)
            ? `action:${requested}`
            : undefined
    }

    const invokeWith = (values: Record<string, unknown>) => {
        if (surface) open(element.current ?? undefined, values)
        else
            void execute(undefined, undefined, {
                ...defaults,
                ...values,
            }).catch(() => {})
    }
    useImperativeHandle(
        scope.drop,
        () => (items: string[]) => invokeWith({ items }),
    )

    useImperativeHandle(
        scope.componentKey === componentKey ? scope.alternateTrigger : null,
        () => (trigger: HTMLElement) => {
            if (unavailable || validating) return
            if (surface) open(trigger)
            else void execute().catch(() => {})
        },
    )

    const scoped =
        scope.componentKey === undefined || scope.componentKey === componentKey
            ? scope.attributes
            : undefined
    const scopedRef = scoped?.ref
    const actions = targets?.submitActions
    const submitKey = primary ? formKey : componentKey
    const formSubmitter = scope.formSubmitter
    const ref = useCallback(
        (node: HTMLElement | null) => {
            if (formSubmitter) {
                formSubmitter.current = formKey ? node : null
            } else if (formKey && submitKey && actions) {
                if (node) actions.set(submitKey, node)
                else if (actions.get(submitKey) === element.current)
                    actions.delete(submitKey)
            }
            element.current = node
            scopedRef?.(node)
        },
        [actions, formKey, submitKey, formSubmitter, scopedRef],
    )

    const receipt = requestId ? (
        <ActionStatus
            key={requestId}
            requestId={requestId}
            componentKey={action?.component ?? componentKey}
        />
    ) : null
    const status =
        receipt && group?.tooltips
            ? createPortal(receipt, group.tooltips)
            : receipt
    if (hiddenTrigger) return status

    const look = actionTrigger(
        {
            trigger: kind,
            icon,
            size,
            outlined: outlined || scope.attached,
            hiddenLabel,
            iconPosition,
            // Inside an input's frame, icons match the built-in buttons'.
            iconSize: iconSize ?? (scope.attached ? 'sm' : undefined),
            labeledFrom,
            badge,
            badgeColor,
        },
        { text, color: buttonColor, inMenu: Boolean(group), loading: saving },
    )
    const attributes = {
        ...actionAttributes(extraAttributes),
        ...scoped,
        ref,
        size: look.size,
        'aria-keyshortcuts': keys ? hint.ariaKeyshortcuts : undefined,
        color: buttonColor,
        variant: look.variant,
        className: [
            look.className,
            saving && 'fi-loading',
            extraAttributes?.class,
            scope.className,
            scoped?.className,
        ]
            .filter(Boolean)
            .join(' '),
        disabled: unavailable || validating,
        focusableWhenDisabled:
            pending ||
            validating ||
            submitting ||
            Boolean(operation.busy) ||
            Boolean(scope.toolbar),
        'aria-label':
            scope.content === undefined ? withBadge(name, badge) : undefined,
        'aria-busy': pending || validating || submitting || undefined,
        'aria-haspopup': surface ? ('dialog' as const) : undefined,
        'data-fi-action': address || undefined,
        'data-fi-surface-close': close ? '' : undefined,
    }

    const wrap = (control: ReactElement) => {
        if (group)
            return withTooltip(group.wrap(control), tooltip, {
                container: group.tooltips,
            })
        return withTooltip(control, scope.tooltip ?? tooltip)
    }
    const Control = scope.content === undefined ? Button : UnstyledButton
    if (safeUrl && !surface && !postToUrl) {
        const link = (
            <Control
                {...attributes}
                render={
                    <a
                        href={safeUrl}
                        target={openUrlInNewTab ? '_blank' : undefined}
                        rel={openUrlInNewTab ? 'noopener' : undefined}
                    />
                }
            >
                {scope.content ?? look.content}
            </Control>
        )

        return wrap(scope.toolbar ? <ToolbarLink render={link} /> : link)
    }

    const trigger = (
        <Control
            {...attributes}
            type="button"
            onClick={(event) => {
                if (scope.picker) return
                if (scope.drop) {
                    event.stopPropagation()
                    return
                }
                if (!surface) {
                    void execute().catch(() => {})
                    return
                }
                open(group?.trigger() ?? event.currentTarget)
            }}
        >
            {scope.content ?? look.content}
        </Control>
    )

    return (
        <>
            {scope.picker
                ? scope.picker(trigger, invokeWith, tooltip)
                : wrap(
                      scope.toolbar ? (
                          <ToolbarButton
                              disabled={unavailable}
                              render={trigger}
                          />
                      ) : (
                          trigger
                      ),
                  )}
            {status}
        </>
    )
}

function UnstyledButton({
    color: _color,
    variant: _variant,
    size: _size,
    ...props
}: ButtonProps) {
    const t = useTranslations()
    return (
        <ButtonRoot
            pendingAnnouncement={t('filament::loading.label')}
            {...props}
        />
    )
}
