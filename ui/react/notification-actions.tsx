import { Fragment, type MouseEvent, useEffect, useRef, useState } from 'react'

import type { NotificationAction } from '../core/contract'
import {
    navigate,
    navigationUrl,
    notifyError,
    notifyOutcome,
} from './action-effects'
import {
    actionAttributes,
    actionTrigger,
    linkAttributes,
} from './action-trigger'
import { Button } from './button'
import { callMethod } from './call-method'
import { failureMessage } from './form-updates'
import { MethodError } from './method-error'
import {
    redirectWithNotifications,
    sendNotification,
} from './notification-queue'
import { type Translate, useTranslations } from './translations'
import { withTooltip } from './tooltip'

/** What a button can do to the notification it's on, after it succeeds. */
export interface NotificationActionHandlers {
    /** Closes a popup or removes a stored notification. */
    close?: () => unknown
    markAsRead?: () => unknown
    markAsUnread?: () => unknown
    /** Keeps a popup open while a button runs, and after it fails. Returns what lets it close on its own again. */
    hold?: () => () => void
}

function sameOrigin(url: string) {
    return new URL(url, document.baseURI).origin === location.origin
}

function unavailable(error: unknown, t: Translate) {
    return error instanceof MethodError &&
        !error.displayMessage &&
        !error.csrfTokenMismatch &&
        [403, 404, 410].includes(error.status)
        ? t('filament-notifications::notification.errors.action_unavailable')
        : failureMessage(error, t)
}

/** Runs the page's action, showing its feedback. Returns where to go next, `'stopped'` when the action stopped itself, or `null` when it failed. */
async function runPageAction(
    page: NonNullable<NotificationAction['page']>,
    t: Translate,
): Promise<{ redirect: string | null } | 'stopped' | null> {
    if (!sameOrigin(page.url))
        throw new Error(t('filament-actions::feedback.cross_origin_post'))

    const response = await callMethod(page.url, {
        component: page.action,
        method: 'filament:notificationAction',
        arguments: {},
        state: {},
    })
    const feedback = response.feedback ?? {}

    if (response.outcome === 'halt' || response.outcome === 'cancel')
        return 'stopped'
    if (response.outcome && response.outcome !== 'accepted') {
        notifyOutcome(
            response,
            feedback.failureNotification ?? feedback.failureNotificationTitle,
            t,
        )
        const redirect = navigationUrl(feedback.failureRedirectUrl)
        if (redirect) void redirectWithNotifications(redirect)
        return null
    }
    // A response with `actionSuccess` sends its own notification about the saved record.
    if (response.outcome === 'accepted') notifyOutcome(response, undefined, t)
    else if (
        !response.actionSuccess &&
        (feedback.successNotification || feedback.successNotificationTitle)
    )
        sendNotification({
            status: 'success',
            ...(feedback.successNotification ?? {
                title: feedback.successNotificationTitle!,
            }),
        })

    return {
        redirect: navigationUrl(
            response.actionSuccess?.redirectUrl ?? feedback.successRedirectUrl,
        ),
    }
}

/** The buttons below a notification's content. Nothing in them runs code: each opens a URL, dispatches an event or asks a page to run its own action. */
export function NotificationActions({
    actions,
    handlers = {},
}: {
    actions: NotificationAction[]
    handlers?: NotificationActionHandlers
}) {
    const t = useTranslations()
    const [running, setRunning] = useState<string | null>(null)
    const mounted = useRef(true)
    useEffect(() => {
        mounted.current = true
        return () => {
            mounted.current = false
        }
    }, [])

    async function after(action: NotificationAction) {
        if (action.markAsRead) await handlers.markAsRead?.()
        if (action.markAsUnread) await handlers.markAsUnread?.()
        if (action.close) await handlers.close?.()
    }

    async function use(action: NotificationAction, url: string | null) {
        if (running) return
        // A refused post must not change the notification first.
        if (url && action.postToUrl && !sameOrigin(url)) {
            notifyError(t('filament-actions::feedback.cross_origin_post'))
            return
        }
        const release = handlers.hold?.()
        setRunning(action.name)
        try {
            let redirect: string | null = null
            if (action.page) {
                const result = await runPageAction(action.page, t)
                if (result === 'stopped') release?.()
                if (!result || result === 'stopped') return
                redirect = result.redirect
            } else if (action.dispatch) {
                window.dispatchEvent(
                    new CustomEvent(action.dispatch.event, {
                        detail: action.dispatch.data ?? {},
                    }),
                )
            }
            // A new tab opens before the notification changes, while the click still allows it.
            if (url && action.openUrlInNewTab)
                await navigate(url, action, true, t)
            await after(action)
            if (!action.close) release?.()
            if (url && !action.openUrlInNewTab)
                await navigate(url, action, true, t)
            else if (redirect) void redirectWithNotifications(redirect)
        } catch (error) {
            notifyError(
                error instanceof Error && !(error instanceof MethodError)
                    ? error.message
                    : unavailable(error, t),
            )
        } finally {
            if (mounted.current) setRunning(null)
        }
    }

    return (
        <div className="fi-ac fi-no-notification-actions">
            {actions.map((action) => {
                const url = navigationUrl(action.url)
                const color = action.color ?? 'primary'
                const look = actionTrigger(
                    { ...action, trigger: action.trigger ?? 'link' },
                    {
                        text: action.label,
                        color,
                        loading: running === action.name,
                    },
                )
                // A plain link keeps the browser's own behaviour, such as opening in a new tab from the context menu.
                const link =
                    url && !action.postToUrl && !action.page && !action.dispatch
                const disabled =
                    action.disabled ||
                    (!!action.url && !url) ||
                    (running !== null && running !== action.name)
                const onClick = (event: MouseEvent<HTMLElement>) => {
                    if (link) {
                        const modified =
                            event.button !== 0 ||
                            event.metaKey ||
                            event.ctrlKey ||
                            event.shiftKey ||
                            event.altKey
                        // A same-page fragment reloads first, so the page checks access again.
                        if (
                            modified ||
                            action.openUrlInNewTab ||
                            event.defaultPrevented
                        ) {
                            void after(action)
                            return
                        }
                        event.preventDefault()
                    }
                    void use(action, url)
                }

                return (
                    <Fragment key={action.name}>
                        {withTooltip(
                            <Button
                                {...actionAttributes(action.extraAttributes)}
                                {...(link
                                    ? linkAttributes({
                                          href: url,
                                          target: action.openUrlInNewTab
                                              ? '_blank'
                                              : undefined,
                                          rel: action.openUrlInNewTab
                                              ? 'noopener'
                                              : undefined,
                                      })
                                    : { type: 'button' as const })}
                                color={color}
                                size={look.size ?? 'sm'}
                                variant={look.variant}
                                className={look.className}
                                disabled={disabled}
                                aria-busy={running === action.name || undefined}
                                onClick={onClick}
                            >
                                {look.content}
                            </Button>,
                            action.tooltip,
                        )}
                    </Fragment>
                )
            })}
        </div>
    )
}
