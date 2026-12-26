---
title: Discussions
---

## Adding a discussion to a page

Add `Discussion::for_page()` as a source of a [timeline](09-timeline.md) to give the page its own discussion. Participants can post messages, reply, copy a link to a message, and resolve or reopen the discussion.

Each participant marks messages as read independently. Your own messages start as read.

Add a [collaboration center](11-collaboration-center.md) to let participants find conversations across pages.

Keep the panel ID and page slug stable. Changing either starts a new page discussion.

```rust
use filament::collaboration::Discussion;
use filament::schemas::Timeline;

use crate::models::User;

Timeline::new()
    .sources([
        Discussion::for_page()
            .authorize_using(|_, participant: User| async move { Ok(participant.editor) }),
    ])
```

Enable Filament's `database` feature, configure `can_access_panel()` and use an `Authenticatable` user model whose authentication ID is its primary key. Filament rechecks panel and tenant access before calling `authorize_using()`, so check the supplied participant's permissions, not the signed-in user's. Return a `bool` or `laravel::auth::Access` in the result.

Create a migration in `database/migrations` for the discussion tables:

```rust
use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    filament::collaboration::migrate_discussions(transaction).await
}
```

In a second migration, add discussion origins. Run `cargo run -- migrate` before opening the page, even if you don't use the collaboration center:

```rust
use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    filament::collaboration::migrate_discussion_origins(transaction).await
}
```

## Discussing a record

Use `for_record()` when a discussion should follow a saved model [subject](../forms/subjects) across pages in the same panel and tenant. Each source alongside it checks access independently.

Keep the model's morph name, connection name, database name and table stable. Moving the database to another server keeps its discussions.

```rust
use filament::collaboration::Discussion;
use filament::schemas::Timeline;

use crate::models::{Project, User};

Timeline::new()
    .sources([
        Discussion::for_record::<Project>()
            .authorize_using(|context, participant: User| async move {
                let project = context.subject::<Project>()?;
                Ok(project.is_some_and(|project| project.organization_id == participant.organization_id))
            }),
    ])
```

Use the same audience check everywhere you show the same discussion. To keep separate conversations for different audiences on the same record or page, give each source a distinct `name()`, such as `name("staff")`. Use `without_name()` to return to the unnamed discussion.

The default source key is `discussion`. Each key in a timeline must be unique, nonblank and free of colons.

## Mentioning people

Use `mentionable_users_using()` to return users matching the search. Filament checks their access again before saving a mention and hides names when people lose access.

```rust
use filament::collaboration::Discussion;

use crate::models::User;

Discussion::for_page()
    .authorize_using(|_, participant: User| async move { Ok(participant.editor) })
    .mentionable_users_using(|context, _, search| async move {
        context.new_query::<User>()?
            .filter(User::email.contains(search))
            .order_by(User::email.asc())
            .limit(20)
            .get().await
    })
```

Filament displays the user's `name` or `Participant` if the name is missing or blank. Use `without_mentionable_users()` to disable a previously configured mention search.

## Notifying followers and mentioned users

[Set up database notifications](../10-notifications/02-database-notifications.md) on the panel. Each new message or reply notifies followers and mentioned users once, excluding the author.

Use a page route that identifies the record without query parameters or submitted form data. Filament doesn't send notifications for posts inside a mounted modal or repeater item.

The notification links to the message on the original page. Filament hides it from the list and unread count if the recipient can no longer view the discussion. Marking the notification as read doesn't mark the message as read.

## Restricting participation

Use `read_only(true)` to prevent posting, replying and resolving. Participants can still follow or unfollow the discussion and mark individual messages as read.

```rust
use filament::collaboration::Discussion;

use crate::models::User;

Discussion::for_page()
    .authorize_using(|_, participant: User| async move { Ok(participant.editor) })
    .read_only(true)
```

Resolving a discussion blocks new messages and replies until someone reopens it. Use `replyable()` to prevent replies and `resolvable()` to limit who can resolve and reopen the discussion:

```rust
use filament::Context;
use filament::collaboration::Discussion;

use crate::models::User;

Discussion::<User>::for_page()
    .authorize_using(|_, _| async { Ok(true) })
    .replyable(false)
    .resolvable(|_: Context, participant: User| async move { Ok(participant.editor) })
```

<DynamicSetting language="rust" methods="read_only() replyable() resolvable()" expressions="none" />
