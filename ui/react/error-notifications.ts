import { createContext } from 'react'

import type { ErrorNotification, Notification } from '../core/contract'
import { ownValue } from '../core/object'
import { sendNotification } from './notification-queue'

/** The page's `errorNotifications`. */
export const ErrorNotificationsContext = createContext<
    Record<string, ErrorNotification> | undefined
>(undefined)

/**
 * Shows the page's notification for a request that failed with `status`, or
 * without one, such as a network failure. A visit uses `''` for a status
 * without its own notification. A component passes its own `fallback`
 * instead, which shows when the page has no notification for the status or
 * disables it. Returns whether the failure was handled.
 */
export function notifyRequestFailure(
    notifications: Record<string, ErrorNotification> | undefined,
    status: number | undefined,
    fallback?: Notification,
): boolean {
    const notification =
        notifications &&
        ((status ? ownValue(notifications, String(status)) : undefined) ??
            (fallback ? undefined : ownValue(notifications, '')))

    if (!notification || 'disabled' in notification) {
        if (!fallback) return false
        sendNotification({ status: 'danger', ...fallback })
    } else if ('title' in notification) {
        sendNotification({
            status: 'danger',
            title: notification.title,
            body: notification.body,
        })
    }

    return true
}
