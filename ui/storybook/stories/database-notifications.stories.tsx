import { createPageResolver } from '@filament-hq/ui/pages'
import {
    DatabaseNotifications,
    type DatabaseNotificationList,
    Notifications,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { methodsUrl, type Server } from './support/server'

const meta = {
    title: 'Overlays/Database notifications',
    component: DatabaseNotifications,
    args: { methodsUrl, scope: 'admin', unreadCount: 1 },
} satisfies Meta<typeof DatabaseNotifications>

export default meta

let items: DatabaseNotificationList['items']

export const Inbox = {
    beforeEach() {
        items = [
            {
                id: 'import',
                read: false,
                createdAt: '2026-12-22T09:00:00Z',
                content: {
                    title: 'Import finished',
                    status: 'success',
                    body: 'Added 48 products to the catalog.',
                    actions: [
                        {
                            name: 'view',
                            label: 'View products',
                            trigger: 'button',
                            size: 'sm',
                            url: '#products',
                            markAsRead: true,
                        },
                        {
                            name: 'undo',
                            label: 'Undo import',
                            trigger: 'link',
                            size: 'sm',
                            color: 'gray',
                            page: { url: methodsUrl, action: 'undoImport' },
                            close: true,
                        },
                    ],
                },
            },
            {
                id: 'stock',
                read: true,
                createdAt: '2026-12-21T15:30:00Z',
                content: {
                    title: 'Low stock',
                    status: 'warning',
                    body: 'Only 3 notebooks remain in stock.',
                },
            },
        ]
    },
    parameters: {
        server: (({ method, arguments: { id } }) => {
            if (method === 'filament:notificationAction')
                return {
                    result: null,
                    feedback: { successNotificationTitle: 'Import undone' },
                }
            if (method === 'clearNotifications') items = []
            if (method === 'removeNotification')
                items = items.filter((item) => item.id !== id)
            for (const item of items) {
                if (method === 'markAllNotificationsAsRead' || item.id === id) {
                    item.read = method !== 'markNotificationAsUnread'
                }
            }
            return {
                result: {
                    items,
                    unreadCount: items.filter((item) => !item.read).length,
                    hasMore: false,
                },
            }
        }) satisfies Server,
    },
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('button', { name: /Notifications/ }),
        )
    },
} satisfies StoryObj<typeof meta>

export const CatchingUpAfterReconnect: StoryObj<typeof meta> = {
    ...Inbox,
    args: { unreadCount: 0 },
    render: (args) => (
        <Notifications
            methodsUrl={methodsUrl}
            broadcastNotifications={{
                channel: 'private-notifications',
                scope: args.scope,
            }}
        >
            <DatabaseNotifications {...args} />
        </Notifications>
    ),
    async beforeEach() {
        Inbox.beforeEach()
        const resolveAppPage = async () => DatabaseNotifications
        await createPageResolver(resolveAppPage, {
            realtime: () => ({
                connection: { socket_id: '1.2', state: 'connected' },
                connect() {},
                disconnect() {},
                subscribe: () => ({
                    subscribed: true,
                    subscriptionPending: false,
                    bind() {},
                    unbind() {},
                }),
                unsubscribe() {},
            }),
        })('filament/Page')
        return async () => {
            await createPageResolver(resolveAppPage)('filament/Page')
        }
    },
    play: async ({ canvas }) => {
        await canvas.findByRole('button', { name: 'Notifications, 1 unread' })
    },
}
