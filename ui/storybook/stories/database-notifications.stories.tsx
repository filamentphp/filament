import {
    DatabaseNotifications,
    type DatabaseNotificationList,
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

export const Inbox: StoryObj<typeof meta> = {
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
}
