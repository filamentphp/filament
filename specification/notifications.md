# Notifications

[Specification index](README.md) · **Status: Draft**

## Introduction

After a user saves an address, a brief message is usually enough. If an import finishes while they're away, they'll want to find the result when they come back.

Filament supports both transient and stored notifications, including flash messages and database notifications. You can use either kind on its own, or show a message immediately and keep a copy for later. Neither requires a [work inbox](work-and-reviews.md#work-inbox) or a discussion.

## Shared content

Start with a title and a status: success, information, warning, or danger. You can add a body, an icon, and actions that take the recipient somewhere or let them do something directly.

You can reuse the same content for both kinds of notification and adapt it to each. A popup might simply say how many rows failed to import, while the stored message also offers a link to download the rejected rows.

## Lifecycle and access

Users can dismiss a transient notification. You can set the default time notifications stay on screen or leave a message visible until the user dismisses it. Returning to an earlier page doesn't bring back a dismissed message.

Recipients have a list of their stored notifications and an unread count. They can mark individual messages read or unread, or mark everything as read. Dismissing a popup doesn't have to change the status of a stored copy.

Only authorized recipients can read a stored notification. When someone follows a link or runs an action, the destination or action checks their current permissions. A user who could download the rejected rows yesterday may have lost access to the import since then.

## Delivery

Flash messages survive a redirect or navigation so the feedback appears on the destination page. Background work can send notifications even after the request that started it has finished.

With live updates enabled, new notifications can arrive and the stored list and unread count can change without a page reload. A recipient who was offline can still retrieve stored messages. There's no guarantee a transient popup will appear immediately, appear exactly once, or replay when they reconnect.

---

[Back to the specification index](README.md)
