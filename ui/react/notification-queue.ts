import { createToaster } from '@ui-sdk/core/toast'

import type { Notification, TextContent } from '../core/contract'
import { leavePage } from './unsaved-changes'

export const toaster = createToaster()
let duration = 6000
const storageKey = 'filament.notifications'

export function setNotificationDuration(milliseconds = 6000) {
    duration = milliseconds
}

function plain(content?: TextContent) {
    return typeof content === 'string' ? content : content?.plain
}

/** How long a popup shows before it closes by itself. */
export function notificationDuration(notification: Notification) {
    return notification.persistent ? Infinity : duration
}

/** Shows a popup or replaces the one with the same ID. */
export function sendNotification(notification: Notification) {
    return toaster({
        // The SDK's counter starts over in each document, including after a redirect.
        id: notification.id?.trim()
            ? notification.id
            : crypto.getRandomValues(new Uint32Array(4)).join('-'),
        title: plain(notification.title),
        description: plain(notification.body),
        data: notification,
        type:
            notification.status === 'danger'
                ? 'error'
                : (notification.status ?? 'default'),
        duration: notificationDuration(notification),
    })
}

export function closeNotification(id: string) {
    toaster.dismiss(id)
}

type PanelNotification = Notification & { scope?: string }

export function dismissOtherPanelNotifications(scope?: string) {
    for (const { id, data } of toaster.toasts()) {
        const owner = (data as PanelNotification).scope
        if (owner && owner !== scope) toaster.dismiss(id)
    }
}

export function redirectWithNotifications(
    url: string,
    flash: PanelNotification[] = [],
    signal?: AbortSignal,
) {
    const messages = toaster
        .toasts()
        .map(({ id, data }) => ({ ...(data as Notification), id }))
        .reverse()
    const destination = new URL(url, location.href)
    const sameOrigin = destination.origin === location.origin
    const leavesPage =
        ['http:', 'https:'].includes(destination.protocol) &&
        !(
            sameOrigin &&
            destination.href.includes('#') &&
            destination.pathname === location.pathname &&
            destination.search === location.search
        )
    let handoff: string | undefined
    if (leavesPage && sameOrigin && (messages.length || flash.length)) {
        try {
            handoff = JSON.stringify({
                destination: destination.href,
                messages: [...messages, ...flash],
                expires: Date.now() + 60000,
            })
            sessionStorage.setItem(storageKey, handoff)
        } catch {
            // Storage may be disabled. Never block navigation after a write.
        }
    }
    if (leavesPage) leavePage()
    window.location.assign(url)
    if (!leavesPage) return flash.forEach(sendNotification)
    if (!signal || signal.aborted) return

    // Keep the submitted draft locked until it can reset offscreen. A cancelled
    // navigation or a 204 never fires `pagehide`, so settle the save locally.
    return new Promise<void>((resolve) => {
        const finish = () => {
            clearTimeout(timeout)
            window.removeEventListener('pagehide', finish)
            signal.removeEventListener('abort', finish)
            resolve()
        }
        const timeout = setTimeout(() => {
            finish()
            try {
                if (handoff && sessionStorage.getItem(storageKey) === handoff)
                    sessionStorage.removeItem(storageKey)
            } catch {
                // Storage may be disabled.
            }
            flash.forEach(sendNotification)
        }, 15000)
        signal.addEventListener('abort', finish)
        window.addEventListener('pagehide', finish)
    })
}

export function restoreNotifications(scope?: string) {
    try {
        const value = sessionStorage.getItem(storageKey)
        if (!value) return
        sessionStorage.removeItem(storageKey)
        const pending = JSON.parse(value)
        const navigation = performance.getEntriesByType('navigation')[0] as
            PerformanceNavigationTiming | undefined
        if (
            (pending.destination === location.href ||
                (navigation?.redirectCount ?? 0) > 0) &&
            pending.expires > Date.now()
        ) {
            const current = new Set(toaster.toasts().map(({ id }) => id))
            for (const message of pending.messages) {
                if (message.scope && message.scope !== scope) continue
                if (!current.has(message.id)) sendNotification(message)
            }
        }
    } catch {
        // A blocked or unreadable handoff must not prevent rendering the page.
    }
}
