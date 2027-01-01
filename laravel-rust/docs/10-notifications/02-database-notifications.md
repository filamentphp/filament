---
title: Database notifications
---

## Setting up the notifications table

Enable Filament's `database` feature and a Laravel database driver such as `database-sqlite`. Create a migration with `laravel make:migration create_filament_notifications_table`, replace its contents with the following, then run `laravel migrate`:

```rust
use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("filament_notifications", |table| {
            table.uuid("id").primary();
            table.string("scope").length(64);
            table.string("kind").length(16);
            table.long_text("data");
            table.timestamp("created_at");
            table.timestamp("read_at").nullable();
            table.index(["scope", "kind", "read_at"]);
            table.index(["scope", "created_at", "id"]);
        })
        .await
}
```

## Enabling database notifications

Enable `database_notifications(true)` on your [authenticated panel](../02-panels/authentication) to show a bell with the signed-in user's unread count:

```rust
use filament::Panel;
use crate::models::User;

Panel::new("admin")
    .can_access_panel::<User>(|user: &User| user.editor)
    .database_notifications(true)
```

<DynamicSetting language="rust" methods="database_notifications()" expressions="none" />

Opening the slide-over loads the latest notifications without marking them as read. Users can mark one notification as read or unread, mark all as read, or clear one or all notifications.

If you use a custom layout, [place the database notifications trigger](../../../ui/docs/02-pages-and-schemas.md#placing-the-database-notifications-trigger) in your layout.

## Sending database notifications

Pass a user, a slice of users, or a vector of users and the panel context to `send_to_database()`. The user and tenant types must match the panel's registered types.

Filament identifies each recipient by panel ID, tenant key and authentication ID. If you switch a panel to a different set of accounts or tenants that reuse those IDs, use a new panel ID or migrate its stored notifications first.

```rust
use filament::{Context, HtmlString};
use filament::notifications::Notification;
use crate::models::User;

async fn import_finished(context: &Context, user: &User) -> laravel::Result<()> {
    Notification::new()
        .title("Import finished")
        .success()
        .body(HtmlString::new(r#"<a href="/admin/imports">View imports</a>"#))
        .send_to_database(user, context)
        .await
}
```

Authorize access on the destination page even when only the recipient can see the link.

To also show a pop-up in the current browser, call `send()` on the same notification. Dismissing the pop-up leaves the stored copy unread.

```rust
use filament::Context;
use filament::notifications::Notification;
use laravel::OrAbort;
use crate::models::User;

async fn export_ready(context: &Context) -> laravel::Result<()> {
    let user = context.request().user::<User>().await?.or_abort(401)?;
    let notification = Notification::new()
        .title("Export ready")
        .success();

    notification.send_to_database(&user, context).await?;
    notification.send(context.request()).await
}
```

## Receiving database notifications

After [setting up WebSockets](broadcast-notifications#setting-up-websockets-in-a-panel), use `send_to_database_and_dispatch()` to refresh each recipient's unread count and open list when the notification is stored. Call `broadcast()` to show a pop-up too:

```rust
use filament::Context;
use filament::notifications::Notification;
use crate::models::User;

async fn assign_project(context: &Context, user: &User) -> laravel::Result<()> {
    let notification = Notification::new()
        .title("Project assigned")
        .info();

    notification.send_to_database_and_dispatch(user, context).await?;
    notification.broadcast(user, context).await
}
```

`send_to_database()` stores the notification without signaling open pages. The list and unread count refresh on reconnect, so recipients can still read notifications they missed while offline or with the page closed.

Inside a transaction, `send_to_database_and_dispatch()` uses a savepoint on the default connection to signal after the write commits. If your transaction guard disallows savepoints, call it after commit.

## Marking notifications as read from actions

Use `mark_as_read(true)` on a notification [action](overview#adding-actions-to-notifications) to mark the notification as read after its action is used from the list, or `mark_as_unread(true)` to mark it as unread:

```rust
use filament::Context;
use filament::actions::Action;
use filament::notifications::Notification;
use crate::models::User;

async fn import_finished(context: &Context, user: &User) -> laravel::Result<()> {
    Notification::new()
        .title("Import finished")
        .actions([Action::new("view")
            .url("/admin/imports/12")
            .mark_as_read(true)])
        .send_to_database(user, context)
        .await
}
```

Stored actions keep the URLs and page actions they were sent with. The destination page or action checks the recipient's access again when the action is used.

## Sending notifications from a background job

Outside a panel request, pass the panel ID instead of the context, as in `notification.send_to_database(user, "admin").await?`. For a [tenant panel](../02-panels/tenancy), pass the panel ID and tenant model together.

Use `send_on_next_visit()` to show a pop-up on the recipient's next full visit to the enabled panel. Call both methods to keep a copy:

```rust
use filament::notifications::Notification;
use crate::models::{Organization, User};

async fn report_ready(user: &User, team: &Organization) -> laravel::Result<()> {
    let notification = Notification::new()
        .title("Report ready")
        .success();

    notification.send_to_database(user, ("app", team)).await?;
    notification.send_on_next_visit(user, ("app", team)).await
}
```
