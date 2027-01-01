import { Toast, ToastClose, ToastRegion } from '@ui-sdk/react/toast'
import {
    createContext,
    type ReactNode,
    useContext,
    useLayoutEffect,
    useState,
} from 'react'

import type { ColorMap } from '../core/colors'
import type {
    Notification,
    NotificationContentProps,
    NotificationSettings,
    RealtimeSubscription,
} from '../core/contract'
import { badgeColors } from './badge'
import {
    DatabaseRefreshContext,
    useBroadcastNotifications,
} from './broadcast-notifications'
import { useColor } from './colors'
import { Icon } from './icon'
import {
    NotificationActions,
    type NotificationActionHandlers,
} from './notification-actions'
import {
    dismissOtherPanelNotifications,
    notificationDuration,
    restoreNotifications,
    setNotificationDuration,
    toaster,
} from './notification-queue'
import { useInlineContent } from './rich-content'
import { useLocalization } from './translations'

const iconColors: ColorMap = {
    authored: 'color',
    light: [{ color: { shades: 'ascending', against: 'surface' } }],
    dark: [{ color: { shades: 'descending', against: 'surface' } }],
}

/** Shared message content, independent of popup timing and dismissal. */
export function NotificationContent({
    notification,
    titleId,
    actionHandlers,
    children,
}: {
    notification: NotificationContentProps
    titleId?: string
    /** What the notification's buttons can do to it after they succeed. */
    actionHandlers?: NotificationActionHandlers
    children?: ReactNode
}) {
    const { title, body, status, icon, iconColor, color, actions } =
        notification
    const background = useColor(color, badgeColors)
    const foreground = useColor(iconColor ?? status, iconColors)
    const heading = useInlineContent(title)
    const description = useInlineContent(body ?? null)

    return (
        <div className="fi-no-notification" ref={background}>
            {(icon || status) && (
                <span className="fi-no-notification-icon" ref={foreground}>
                    <Icon
                        name={icon || `notifications::notification.${status}`}
                    />
                </span>
            )}
            <div className="fi-no-notification-main">
                <div className="fi-no-notification-title" id={titleId}>
                    <bdi>{heading.label}</bdi>
                </div>
                {body && (
                    <div className="fi-no-notification-body">
                        <bdi>{description.label}</bdi>
                    </div>
                )}
                {!!actions?.length && (
                    <NotificationActions
                        actions={actions}
                        handlers={actionHandlers}
                    />
                )}
            </div>
            {children}
        </div>
    )
}

const Hosted = createContext(false)

// Sibling embedded schemas share one region, even across React roots.
const hosts = new Set<() => void>()

interface Props extends NotificationSettings {
    children?: ReactNode
    scope?: string
    methodsUrl?: string
    broadcastNotifications?: RealtimeSubscription
}

export function Notifications({
    children,
    methodsUrl,
    broadcastNotifications,
    scope = broadcastNotifications?.scope,
    duration,
    alignment = 'end',
    verticalAlignment = 'start',
}: Props) {
    const { t, lang, dir } = useLocalization()
    const hosted = useContext(Hosted)
    const listeners = useBroadcastNotifications(
        methodsUrl,
        hosted ? undefined : broadcastNotifications,
    )
    const [active, setActive] = useState(false)
    useLayoutEffect(() => {
        if (hosted) return
        let unsubscribe: (() => void) | undefined
        const claim = () => {
            setNotificationDuration(duration)
            dismissOtherPanelNotifications(scope)
            restoreNotifications(scope)
            if (toaster.toasts().length) setActive(true)
            else unsubscribe = toaster.subscribe(() => setActive(true))
        }
        hosts.add(claim)
        if (hosts.size === 1) claim()
        // A document restored from the back/forward cache must not revive old popups.
        const clear = () => toaster.dismiss()
        window.addEventListener('pagehide', clear)
        return () => {
            window.removeEventListener('pagehide', clear)
            const owner = hosts.values().next().value === claim
            hosts.delete(claim)
            if (!owner) return
            unsubscribe?.()
            setActive(false)
            setNotificationDuration()
            hosts.values().next().value?.()
        }
    }, [duration, hosted, scope])

    if (hosted) return children
    return (
        <Hosted.Provider value={true}>
            <DatabaseRefreshContext.Provider value={listeners}>
                {children}
            </DatabaseRefreshContext.Provider>
            {active && (
                <ToastRegion
                    lang={lang}
                    dir={dir}
                    toaster={toaster}
                    expanded
                    aria-label={t(
                        'filament-notifications::notification.region_label',
                    )}
                    pendingAnnouncement={t(
                        'filament-notifications::notification.pending_announcement',
                    )}
                    className="fi-no-notifications"
                    data-position={alignment}
                    data-vertical={verticalAlignment}
                    align={
                        alignment === 'left'
                            ? 'start'
                            : alignment === 'right'
                              ? 'end'
                              : alignment
                    }
                    side={verticalAlignment === 'end' ? 'bottom' : 'top'}
                >
                    {(item) => (
                        <Toast aria-label={item.title as string}>
                            <NotificationContent
                                notification={
                                    item.data as NotificationContentProps
                                }
                                actionHandlers={{
                                    close: () => toaster.dismiss(item.id),
                                    hold: () => {
                                        toaster.update(item.id, {
                                            duration: Infinity,
                                        })
                                        return () =>
                                            toaster.update(item.id, {
                                                duration: notificationDuration(
                                                    item.data as Notification,
                                                ),
                                            })
                                    },
                                }}
                            >
                                <ToastClose
                                    className="fi-no-notification-close-btn"
                                    aria-label={t(
                                        'filament-notifications::notification.actions.close.label',
                                    )}
                                >
                                    <Icon
                                        alias="notifications::notification.close-button"
                                        size="sm"
                                    />
                                </ToastClose>
                            </NotificationContent>
                        </Toast>
                    )}
                </ToastRegion>
            )}
        </Hosted.Provider>
    )
}
