import {
    useContext,
    useEffect,
    useId,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type {
    DatabaseNotificationList,
    DatabaseNotificationsProps,
} from '../core/contract'
import { Badge } from './badge'
import { DatabaseRefreshContext } from './broadcast-notifications'
import { Button } from './button'
import { callMethod } from './call-method'
import { followFragment } from './follow-fragment'
import { Icon } from './icon'
import { Modal } from './modal'
import { NotificationContent } from './notifications'
import { denied } from './realtime'
import { useTranslations } from './translations'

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

function Center({ scope, unreadCount, methodsUrl }: Props) {
    const t = useTranslations()
    const listeners = useContext(DatabaseRefreshContext)
    const prefix = useId()
    const [count, setCount] = useState(unreadCount)
    const [list, setList] = useState<DatabaseNotificationList>()
    const [page, setPage] = useState(1)
    const [busy, setBusy] = useState(false)
    const [failed, setFailed] = useState(false)
    const request = useRef<{
        controller: AbortController
        reading: boolean
        reload: boolean
        refresh: boolean
    } | null>(null)
    const isOpen = useRef(false)
    const container = useRef<HTMLDivElement>(null)

    useEffect(() => () => request.current?.controller.abort(), [])
    useEffect(() => setCount(unreadCount), [unreadCount])

    useLayoutEffect(() => {
        if (!listeners) return
        function refresh() {
            if (request.current) request.current.refresh = true
            else
                void load(
                    isOpen.current ? 'getNotifications' : 'getUnreadCount',
                    page,
                    undefined,
                    true,
                )
        }
        listeners.add(refresh)
        return () => {
            listeners.delete(refresh)
        }
    })

    /** Returns whether the request completed. */
    async function load(
        operation = 'getNotifications',
        target = 1,
        id?: string,
        background = false,
    ): Promise<boolean> {
        if (request.current) return false
        const controller = new AbortController()
        const pending = {
            controller,
            reading:
                operation === 'getNotifications' ||
                operation === 'getUnreadCount',
            reload: false,
            refresh: false,
        }
        request.current = pending
        setBusy(operation !== 'getUnreadCount')
        if (!background) setFailed(false)

        try {
            const { result } = await callMethod<DatabaseNotificationList>(
                methodsUrl,
                {
                    component: 'filament:databaseNotifications',
                    method: operation,
                    arguments: { scope, page: target, id },
                    state: {},
                },
                background
                    ? AbortSignal.any([
                          controller.signal,
                          AbortSignal.timeout(15000),
                      ])
                    : controller.signal,
                'manual',
            )
            if (controller.signal.aborted) return false
            if (!result) throw new Error('Missing notification list')
            setCount(result.unreadCount)
            if (
                !isOpen.current ||
                pending.reload ||
                operation === 'getUnreadCount'
            )
                return true
            setFailed(false)
            setList(result)
            setPage(target)
            if (
                target !== page ||
                operation === 'removeNotification' ||
                operation === 'clearNotifications'
            ) {
                container.current?.focus()
            }
            return true
        } catch (error) {
            if (controller.signal.aborted) return false
            if (denied(error)) setCount(0)
            else if (background) return false
            if (!isOpen.current || pending.reload) return false
            setFailed(true)
            setList(undefined)
            return false
        } finally {
            if (request.current === pending) {
                request.current = null
                setBusy(false)
                if (
                    pending.reload &&
                    isOpen.current &&
                    !controller.signal.aborted
                ) {
                    void load()
                } else if (pending.refresh && !controller.signal.aborted) {
                    void load(
                        isOpen.current ? 'getNotifications' : 'getUnreadCount',
                        target,
                        undefined,
                        true,
                    )
                }
            }
        }
    }

    /** Changes a notification for one of its buttons, which runs after the click, so a refresh mustn't swallow it. */
    async function change(operation: string, target: number, id: string) {
        if (request.current?.reading) {
            request.current.controller.abort()
            request.current = null
        }
        if (!(await load(operation, target, id)))
            throw new Error(
                t('filament-notifications::database.modal.load_error'),
            )
    }

    return (
        <Modal
            heading={t('filament-notifications::database.modal.heading')}
            width="lg"
            slideOver
            closeButton
            trigger={
                <button
                    type="button"
                    className="fi-topbar-database-notifications-btn"
                    aria-label={
                        count
                            ? t(
                                  'filament-panels::layout.actions.open_database_notifications.label_with_unread_count',
                                  { count },
                              )
                            : t(
                                  'filament-panels::layout.actions.open_database_notifications.label',
                              )
                    }
                >
                    <Icon
                        alias="panels::topbar.open-database-notifications-button"
                        size="lg"
                    />
                    {count > 0 && (
                        <Badge color="primary">
                            {count > 99 ? '99+' : count}
                        </Badge>
                    )}
                </button>
            }
            onOpenChange={(open) => {
                isOpen.current = open
                if (open) {
                    if (request.current?.reading) {
                        request.current.controller.abort()
                        request.current = null
                    }
                    if (request.current) request.current.reload = true
                    else void load()
                } else {
                    if (request.current?.reading) {
                        request.current.controller.abort()
                        request.current = null
                        if (listeners)
                            void load('getUnreadCount', 1, undefined, true)
                    }
                    setList(undefined)
                    setFailed(false)
                    setPage(1)
                }
            }}
            afterHeader={
                count > 0 && (
                    <Badge color="primary">
                        {t(
                            'filament-notifications::database.modal.unread_count',
                            { count },
                        )}
                    </Badge>
                )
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
                        <p>
                            {t(
                                'filament-notifications::database.modal.load_error',
                            )}
                        </p>
                        <Button color="gray" onClick={() => void load()}>
                            {t(
                                'filament-notifications::database.modal.actions.reload.label',
                            )}
                        </Button>
                    </div>
                ) : !list ? (
                    <div
                        className="fi-no-notifications-loading-ctn"
                        role="status"
                    >
                        {t('filament-notifications::database.modal.loading')}
                    </div>
                ) : list.items.length === 0 && page === 1 ? (
                    <div className="fi-no-database-empty" role="status">
                        <Icon
                            alias="notifications::database.modal.empty-state"
                            size="lg"
                        />
                        <p>
                            {t(
                                'filament-notifications::database.modal.empty.heading',
                            )}
                        </p>
                        <span>
                            {t(
                                'filament-notifications::database.modal.empty.description',
                            )}
                        </span>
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
                                {t(
                                    'filament-notifications::database.modal.actions.mark_all_as_read.label',
                                )}
                            </button>
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => void load('clearNotifications')}
                            >
                                {t(
                                    'filament-notifications::database.modal.actions.clear.label',
                                )}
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
                                            actionHandlers={{
                                                close: () =>
                                                    change(
                                                        'removeNotification',
                                                        list.items.length === 1
                                                            ? Math.max(
                                                                  1,
                                                                  page - 1,
                                                              )
                                                            : page,
                                                        id,
                                                    ),
                                                markAsRead: () =>
                                                    read ||
                                                    change(
                                                        'markNotificationAsRead',
                                                        page,
                                                        id,
                                                    ),
                                                markAsUnread: () =>
                                                    !read ||
                                                    change(
                                                        'markNotificationAsUnread',
                                                        page,
                                                        id,
                                                    ),
                                            }}
                                        >
                                            <button
                                                type="button"
                                                className="fi-no-notification-close-btn"
                                                aria-label={t(
                                                    'filament-notifications::database.modal.actions.clear_notification.label',
                                                )}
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
                                                    ? t(
                                                          'filament-notifications::database.modal.actions.mark_as_unread.label',
                                                      )
                                                    : t(
                                                          'filament-notifications::database.modal.actions.mark_as_read.label',
                                                      )}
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
                                    {t(
                                        'filament::components/pagination.actions.previous.label',
                                    )}
                                </Button>
                                <Button
                                    size="sm"
                                    color="gray"
                                    disabled={busy || !list.hasMore}
                                    onClick={() =>
                                        void load('getNotifications', page + 1)
                                    }
                                >
                                    {t(
                                        'filament::components/pagination.actions.next.label',
                                    )}
                                </Button>
                            </div>
                        )}
                    </>
                )}
            </div>
        </Modal>
    )
}
