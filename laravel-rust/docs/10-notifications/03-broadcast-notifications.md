---
title: Broadcast notifications
---

## Sending broadcast notifications

Use `broadcast()` to show a pop-up on a user's open panel pages, even from a background job. You can pass a user, a slice of users or a vector of users:

```rust
use filament::Context;
use filament::notifications::Notification;
use crate::models::User;

async fn project_assigned(context: &Context, user: &User) -> laravel::Result<()> {
    Notification::new()
        .title("Project assigned")
        .info()
        .broadcast(user, context)
        .await
}
```

Filament uses the current panel and tenant. [Outside a panel request](database-notifications#sending-notifications-from-a-background-job), pass the panel ID instead of the context, as in `notification.broadcast(user, "admin").await?`. For a tenant panel, pass the panel ID and tenant model together: `notification.broadcast(user, ("app", team)).await?`.

Delivery is best effort. A pop-up may arrive late, appear more than once or never appear. Filament doesn't replay missed pop-ups after reconnecting. [Store a copy](database-notifications#receiving-database-notifications) if the recipient needs to read it later.

## Setting up WebSockets in a panel

Configure [panel access](../02-panels/authentication) for the recipient's user type with `can_access_panel()` and set up [real-time updates](../03-schemas/realtime) with Reverb. Use the same application key and [cache store](https://github.com/laravel/rust-framework/blob/0.x/docs/cache.md) across web servers and background workers.

You don't need a notifications table, model observers or a queue worker for pop-ups.

After commit, Filament signals a private channel for the user, panel and tenant. Filament checks access when each tab joins and again when it fetches a pop-up, which expires after one minute.

`broadcast()` waits for the innermost Laravel transaction on any connection. Call it in the writing transaction's scope (`tx.scope()` for a manually opened transaction), outside unrelated nested transactions, or after a successful commit.

Authenticated users receive live notifications on regular panel pages by default. To stop a panel receiving live notifications, use `broadcasting(false)`. This leaves real-time updates for records enabled.

<DynamicSetting language="rust" methods="broadcasting()" expressions="none" />
