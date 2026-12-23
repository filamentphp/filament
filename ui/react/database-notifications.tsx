import { type MouseEvent, useEffect, useId, useRef, useState } from 'react'

import type {
    DatabaseNotificationList,
    DatabaseNotificationsProps,
} from '../core/contract'
import { Badge } from './badge'
import { Button } from './button'
import { callMethod } from './call-method'
import { Icon } from './icon'
import { Modal } from './modal'
import { NotificationContent } from './notifications'

interface Props extends DatabaseNotificationsProps {
    methodsUrl: string
}

/** A panel's notification trigger and slide-over, including in custom layouts. */
export function DatabaseNotifications(props: Props) {
    return <Center key={`${props.scope}:${props.methodsUrl}`} {...props} />
}

const date = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
})

function followFragment(event: MouseEvent) {
    if (
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
    )
        return
    const link =
        event.target instanceof Element && event.target.closest('a[href]')
    if (
        !(link instanceof HTMLAnchorElement) ||
        !link.hash ||
        link.origin !== location.origin ||
        link.pathname !== location.pathname ||
        link.search !== location.search
    )
        return

    // A fragment alone skips destination authorization and leaves the dialog over the target.
    event.preventDefault()
    if (location.hash !== link.hash) location.hash = link.hash
    location.reload()
}

function Center({ scope, unreadCount, methodsUrl }: Props) {
    const prefix = useId()
    const [count, setCount] = useState(unreadCount)
    const [list, setList] = useState<DatabaseNotificationList>()
    const [page, setPage] = useState(1)
    const [busy, setBusy] = useState(false)
    const [failed, setFailed] = useState(false)
    const request = useRef<{ controller: AbortController; reading: boolean; reload: boolean } | null>(null)
    const isOpen = useRef(false)
    const container = useRef<HTMLDivElement>(null)

    useEffect(() => () => request.current?.controller.abort(), [])
    useEffect(() => setCount(unreadCount), [unreadCount])

    async function load(
        operation = 'getNotifications',
        target = 1,
        id?: string,
    ) {
        if (request.current) return
        const controller = new AbortController()
        const pending = { controller, reading: operation === 'getNotifications', reload: false }
        request.current = pending
        setBusy(true)
        setFailed(false)

        try {
            const { result } = await callMethod<DatabaseNotificationList>(
                methodsUrl,
                {
                    component: 'filament:databaseNotifications',
                    method: operation,
                    arguments: { scope, page: target, id },
                    state: {},
                },
                controller.signal,
                'manual',
            )
            if (controller.signal.aborted) return
            if (!result) throw new Error('Missing notification list')
            setCount(result.unreadCount)
            if (!isOpen.current || pending.reload) return
            setList(result)
            setPage(target)
            if (
                target !== page ||
                operation === 'removeNotification' ||
                operation === 'clearNotifications'
            ) {
                container.current?.focus()
            }
        } catch {
            if (controller.signal.aborted || !isOpen.current || pending.reload) return
            setFailed(true)
            setList(undefined)
        } finally {
            if (request.current === pending) {
                request.current = null
                setBusy(false)
                if (pending.reload && isOpen.current && !controller.signal.aborted) void load()
            }
        }
    }

    return (
        <Modal
            heading="Notifications"
            width="lg"
            slideOver
            closeButton
            trigger={
                <button
                    type="button"
                    className="fi-topbar-database-notifications-btn"
                    aria-label={
                        count
                            ? `Notifications, ${count} unread`
                            : 'Notifications'
                    }
                >
                    <Icon
                        alias="panels::topbar.open-database-notifications-button"
                        size="lg"
                    />
                    {count > 0 && <Badge color="primary">{count > 99 ? '99+' : count}</Badge>}
                </button>
            }
            onOpenChange={(open) => {
                isOpen.current = open
                if (open) {
                    if (request.current) request.current.reload = true
                    else void load()
                } else {
                    if (request.current?.reading) {
                        request.current.controller.abort()
                        request.current = null
                    }
                    setList(undefined)
                    setFailed(false)
                    setPage(1)
                }
            }}
            afterHeader={
                count > 0 && <Badge color="primary">{count} unread</Badge>
            }
        >
            <div
                className="fi-no-database"
                ref={container}
                tabIndex={-1}
                aria-busy={busy}
            >
                {failed ? (
                    <div className="fi-no-database-empty" role="alert">
                        <p>Couldn’t load notifications.</p>
                        <Button color="gray" onClick={() => void load()}>
                            Reload
                        </Button>
                    </div>
                ) : !list ? (
                    <div
                        className="fi-no-notifications-loading-ctn"
                        role="status"
                    >
                        Loading notifications…
                    </div>
                ) : list.items.length === 0 && page === 1 ? (
                    <div className="fi-no-database-empty" role="status">
                        <Icon
                            alias="notifications::database.modal.empty-state"
                            size="lg"
                        />
                        <p>No notifications</p>
                        <span>Please check again later.</span>
                    </div>
                ) : (
                    <>
                        <div className="fi-no-database-actions">
                            <button
                                type="button"
                                disabled={busy || !count}
                                onClick={() =>
                                    void load(
                                        'markAllNotificationsAsRead',
                                        page,
                                    )
                                }
                            >
                                Mark all as read
                            </button>
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => void load('clearNotifications')}
                            >
                                Clear
                            </button>
                        </div>
                        <ul
                            className="fi-no-database-list"
                            onClickCapture={followFragment}
                        >
                            {list.items.map(
                                ({ id, read, content, createdAt }) => (
                                    <li
                                        key={id}
                                        className={
                                            read
                                                ? 'fi-no-notification-read-ctn'
                                                : 'fi-no-notification-unread-ctn'
                                        }
                                    >
                                        <NotificationContent
                                            notification={content}
                                            titleId={`${prefix}-${id}`}
                                        >
                                            <button
                                                type="button"
                                                className="fi-no-notification-close-btn"
                                                aria-label="Clear notification"
                                                aria-describedby={`${prefix}-${id}`}
                                                aria-disabled={busy}
                                                onClick={() =>
                                                    void load(
                                                        'removeNotification',
                                                        list.items.length === 1
                                                            ? Math.max(
                                                                  1,
                                                                  page - 1,
                                                              )
                                                            : page,
                                                        id,
                                                    )
                                                }
                                            >
                                                <Icon
                                                    alias="notifications::notification.close-button"
                                                    size="sm"
                                                />
                                            </button>
                                        </NotificationContent>
                                        <div className="fi-no-database-meta">
                                            <time dateTime={createdAt}>
                                                {date.format(
                                                    new Date(createdAt),
                                                )}
                                            </time>
                                            <button
                                                type="button"
                                                aria-describedby={`${prefix}-${id}`}
                                                aria-disabled={busy}
                                                onClick={() =>
                                                    void load(
                                                        read
                                                            ? 'markNotificationAsUnread'
                                                            : 'markNotificationAsRead',
                                                        page,
                                                        id,
                                                    )
                                                }
                                            >
                                                {read
                                                    ? 'Mark as unread'
                                                    : 'Mark as read'}
                                            </button>
                                        </div>
                                    </li>
                                ),
                            )}
                        </ul>
                        {(page > 1 || list.hasMore) && (
                            <div className="fi-ac">
                                <Button
                                    size="sm"
                                    color="gray"
                                    disabled={busy || page === 1}
                                    onClick={() =>
                                        void load('getNotifications', page - 1)
                                    }
                                >
                                    Previous
                                </Button>
                                <Button
                                    size="sm"
                                    color="gray"
                                    disabled={busy || !list.hasMore}
                                    onClick={() =>
                                        void load('getNotifications', page + 1)
                                    }
                                >
                                    Next
                                </Button>
                            </div>
                        )}
                    </>
                )}
            </div>
        </Modal>
    )
}
