---
title: Notifications
---

## Sending a notification

Call `sendNotification()` in a browser event handler on a panel page. Outside a panel, wrap your application in `<Notifications>` from `@filament-hq/ui/react`.

```tsx
import { sendNotification } from '@filament-hq/ui/react'

sendNotification({
    title: 'Import finished',
    body: {
        html: '<a href="/imports">Review results</a>',
        plain: 'Review results',
    },
    status: 'success',
    persistent: true,
    id: 'import',
})
```

`title` and `body` accept plain strings or sanitized inline HTML with a plain-text equivalent for announcements. Choose `success`, `info`, `warning` or `danger`, or set `icon`, `iconColor` and `color` yourself. Use `<NotificationContent notification={message} />` to render just the content.

## Adding actions to notifications

Pass `actions` to show buttons below the content. Each one opens a `url`, runs an action on a same-origin `page`, or dispatches a browser event. `close` closes the popup after the action succeeds:

```tsx
import { sendNotification } from '@filament-hq/ui/react'

sendNotification({
    title: 'Draft saved',
    actions: [
        {
            name: 'view',
            label: 'View draft',
            trigger: 'button',
            url: '/drafts/4',
        },
        {
            name: 'undo',
            label: 'Undo',
            color: 'gray',
            dispatch: { event: 'undoDraft', data: { draft: 4 } },
            close: true,
        },
    ],
})
```

When you render `NotificationContent` yourself, pass `actionHandlers` with `close`, `markAsRead` and `markAsUnread` functions so actions can change your notification after they succeed. Without them, those settings do nothing.

A failed page action shows its error and keeps the notification open. Actions sent by [Laravel PHP](../../laravel-php/docs/10-notifications/01-overview.md#adding-actions-to-notifications), [Laravel Rust](../../laravel-rust/docs/10-notifications/01-overview.md#adding-actions-to-notifications) or [Laravel Go](../../laravel-go/docs/10-notifications/01-overview.md#adding-actions-to-notifications) use the same shape.

## Handling notification events

An action with `dispatch` dispatches a `CustomEvent` on `window`, with its `data` as the event's `detail`. Listen for it in your application's code, and check access on the server for anything it changes:

```tsx
import { router } from '@inertiajs/react'

window.addEventListener('undoDraft', (event) => {
    const { draft } = (event as CustomEvent<{ draft: number }>).detail

    router.post(`/drafts/${draft}/restore`)
})
```

## Receiving broadcast notifications

With [real-time updates](02-pages-and-schemas.md#receiving-real-time-updates) configured, panel pages use the same connection for pop-ups and [database notifications](02-pages-and-schemas.md#placing-the-database-notifications-trigger). The bell refreshes its unread count and any open list on reconnect. A pop-up may arrive late, appear more than once or be missed entirely. Don't rely on it replaying after reconnecting.

See [Laravel PHP](../../laravel-php/docs/10-notifications/03-broadcast-notifications.md), [Laravel Rust](../../laravel-rust/docs/10-notifications/03-broadcast-notifications.md) or [Laravel Go](../../laravel-go/docs/10-notifications/03-broadcast-notifications.md) for setup and delivery examples.

## Closing a notification

Use the ID returned by `sendNotification()` or the ID you supplied. Sending the same ID again replaces the open popup.

```tsx
import { closeNotification } from '@filament-hq/ui/react'

closeNotification('import')
```

Press F6 to focus the notifications, then Escape to dismiss one. Timers pause while the region has focus or the pointer is over it.

## Navigating between pages

Open popups stay in the browser during Inertia visits. When an action redirects or Filament reloads the document to switch themes, Filament uses session storage to carry messages to the same-origin destination. If storage is unavailable, the destination changes or the page takes longer than a minute to load, the handoff may fail. Don't rely on exactly-once delivery.

To send a message from a controller before redirecting, see [Laravel PHP](../../laravel-php/docs/10-notifications/01-overview.md), [Laravel Rust](../../laravel-rust/docs/10-notifications/01-overview.md) or [Laravel Go](../../laravel-go/docs/10-notifications/01-overview.md).
