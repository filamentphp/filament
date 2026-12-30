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

## Sharing a participant check

Use `authorize_participant_using()` on a resource to share an audience check between its record discussions and [presence](09-presence.md). Check the supplied participant, not the signed-in user:

```rust
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::<Project, User>::new(Project::query)
    .authorize_participant_using(|context, participant: User| async move {
        Ok(context.subject::<Project>()?
            .is_some_and(|project| project.organization_id == participant.organization_id))
    })
    .authorize_named_participant_using("staff", |context, participant: User| async move {
        Ok(participant.editor && context.subject::<Project>()?
            .is_some_and(|project| project.organization_id == participant.organization_id))
    })
```

The check applies to the same saved model and audience name on every resource and custom page in that panel. Use `for_record()` for the default audience, or add `name("staff")` to both components for the staff audience:

```rust
use filament::collaboration::Discussion;
use filament::schemas::{Presence, Timeline};
use filament::Schema;

use crate::models::{Project, User};

Schema::new((
    Timeline::new()
        .sources([Discussion::<User>::for_record::<Project>()
            .name("staff")]),
    Presence::for_record::<Project>()
        .name("staff"),
))
```

Register each audience on only one resource. Use `without_authorize_participant_using()` to remove the default check or `without_authorize_named_participant_using("staff")` to remove the staff check.

Use `authorize_using()` on the component only when no check is registered for that audience, including when the model has no resource. Without either check, Filament hides record discussions and presence. Page discussions still require `authorize_using()`.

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

## Asking an agent in a discussion

After [registering an agent](../02-panels/10-agents.md), use `allow_agent_participation(true)` on a page or record discussion:

```rust
use filament::collaboration::Discussion;

use crate::models::User;

Discussion::for_page()
    .authorize_using(|_, participant: User| async move { Ok(participant.editor) })
    .allow_agent_participation(true)
```

<DynamicSetting language="rust" methods="allow_agent_participation()" expressions="none" />

To restrict who can ask the agent without restricting who can read the discussion, pass a callback that checks the participant.

**Colleagues** posts a message without asking the agent. **Assistant** sends the question and, for a reply, the message you're replying to. Switching back doesn't cancel a pending answer.

Everyone who can read the discussion can see the question and answer. The agent receives no private history, page data or tools. Keep its instructions safe for the whole discussion.

Use an agent without SDK middleware or provider-specific options. On resources, use `pages()` rather than `pages_from_extension()` so Filament can recheck access.

Filament checks access, including tenant membership, before sending the question and again before posting the answer. If access changes, the agent can't answer or its answer exceeds 5,000 characters, only the question stays in the discussion.

The option requires access to the page's agent and a discussion that allows replies outside a modal or repeater item. Use `allow_agent_participation(false)` to turn it off.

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
