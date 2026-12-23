import { createToaster } from '@ui-sdk/core/toast'

import type { Notification, TextContent } from '../core/contract'

export const toaster = createToaster()
let duration = 6000
const storageKey = 'filament.notifications'

export function setNotificationDuration(milliseconds = 6000) {
    duration = milliseconds
}

function plain(content?: TextContent) {
    return typeof content === 'string' ? content : content?.plain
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
        duration: notification.persistent ? Infinity : duration,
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
) {
    const messages = toaster
        .toasts()
        .map(({ id, data }) => ({ ...(data as Notification), id }))
        .reverse()
    if (!messages.length && !flash.length) return window.location.assign(url)
    const destination = new URL(url, location.href)
    if (
        destination.origin === location.origin &&
        !(
            destination.hash &&
            destination.pathname === location.pathname &&
            destination.search === location.search
        )
    ) {
        try {
            sessionStorage.setItem(
                storageKey,
                JSON.stringify({
                    destination: destination.href,
                    messages: [...messages, ...flash],
                    expires: Date.now() + 60000,
                }),
            )
        } catch {
            // Storage may be disabled. Never block navigation after a write.
        }
    }
    window.location.assign(url)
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
