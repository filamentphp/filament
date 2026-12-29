---
title: Notifications
---

## Sending a notification

Call `sendNotification()` in a browser event handler on a panel page. Outside a panel, wrap your application in `<Notifications>` from `@filament-hq/ui/react`.

```tsx
import { sendNotification } from '@filament-hq/ui/react'

sendNotification({
    title: 'Import finished',
    body: { html: '<a href="/imports">Review results</a>', plain: 'Review results' },
    status: 'success',
    persistent: true,
    id: 'import',
})
```

`title` and `body` accept plain strings or sanitized inline HTML with a plain-text equivalent for announcements. Choose `success`, `info`, `warning` or `danger`, or set `icon`, `iconColor` and `color` yourself. Use `<NotificationContent notification={message} />` to render just the content.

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
