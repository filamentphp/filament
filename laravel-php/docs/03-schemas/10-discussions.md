---
title: Discussions
---

## Adding a discussion to a page

Add `Discussion::forPage()` as a source of a [timeline](09-timeline.md) to give the page its own discussion. Participants can post messages, reply, copy a link to a message, and resolve or reopen the discussion.

Each participant marks messages as read independently. Your own messages start as read.

Add a [collaboration center](11-collaboration-center.md) to let participants find conversations across pages.

Keep the panel ID and page slug stable. Changing either starts a new page discussion.

```php
use App\Models\User;
use Filament\Collaboration\Discussion;
use Filament\Schemas\Components\Timeline;

Timeline::make()
    ->sources([
        Discussion::forPage()
            ->authorizeUsing(static fn (User $participant): bool => $participant->can('planProjects')),
    ]);
```

For a new installation, publish and run the discussion migrations before opening the page:

```bash
php artisan vendor:publish --tag=filament-discussions-migrations
php artisan migrate
```

If you already have the discussion tables, publish only the migration that adds discussion origins. Run it even if you don't use the collaboration center:

```bash
php artisan vendor:publish --tag=filament-discussion-origins-migration
php artisan migrate
```

Configure `canAccessPanel()` on the panel. Filament checks panel and tenant access before calling `authorizeUsing()`. Check the supplied `$participant` against the page and any record permissions, since Filament also checks people other than the signed-in user. You may return a boolean or an `Illuminate\Auth\Access\Response`.

## Discussing a record

Use `forRecord()` when the discussion should follow a saved Eloquent [subject](../forms/subjects) across pages in the same panel and tenant. You may include other sources alongside the discussion. Each source checks access independently.

Keep the model's morph alias, connection name, database name and table stable. Moving the database to another server keeps its discussions.

```php
use App\Models\Project;
use App\Models\User;
use Filament\Collaboration\Discussion;
use Filament\Schemas\Components\Timeline;

Timeline::make()
    ->sources([
        Discussion::forRecord()
            ->authorizeUsing(static fn (User $participant, Project $subject): bool => $participant->can('view', $subject)),
    ]);
```

Use the same audience check everywhere you show the same discussion. To keep separate conversations for different audiences on the same record or page, give each source a distinct `name()`, such as `name('staff')`. Changing the name starts a separate discussion.

The name also sets the timeline source key, which defaults to `discussion`. Use unique, nonblank keys without colons.

## Sharing a participant check

Use `authorizeParticipantUsing()` on a resource to share a participant check between its record discussions and [presence](09-presence.md):

```php
use App\Models\Project;
use App\Models\User;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->authorizeParticipantUsing(static fn (User $participant, Project $subject): bool => $participant->can('view', $subject))
    ->authorizeParticipantUsing(static fn (User $participant, Project $subject): bool => $participant->can('edit', $subject), name: 'staff');
```

The check applies to the same model and audience name on every resource and custom page in that panel. Use `Discussion::forRecord()` and `Presence::forRecord()` for the default audience, or add `->name('staff')` to both for the staff audience.

Register each audience on only one resource. Models with the same morph alias share the check, even across database connections. Pass `null` to `authorizeParticipantUsing()` to remove a check.

Use `authorizeUsing()` on the component only when no check is registered for that audience, including when the model has no resource. Without either check, Filament hides record discussions and presence. Page discussions still require `authorizeUsing()`.

## Mentioning people

Use `mentionableUsersUsing()` to return users matching the search. Filament checks their access again before saving a mention and hides names when people lose access.

Filament displays each user's `name` or `Participant` if it's missing. Pass `null` to `mentionableUsersUsing()` to disable mentions.

```php
use App\Models\User;
use Filament\Collaboration\Discussion;

Discussion::forPage()
    ->authorizeUsing(static fn (User $participant): bool => $participant->can('planProjects'))
    ->mentionableUsersUsing(static fn (string $search) => User::query()
        ->whereLike('name', "%{$search}%")
        ->orderBy('name')
        ->limit(20)
        ->get());
```

## Asking an agent in a discussion

After [registering an agent](../02-panels/10-agents.md), use `allowAgentParticipation()` on a page or record discussion:

```php
use App\Models\User;
use Filament\Collaboration\Discussion;

Discussion::forPage()
    ->authorizeUsing(static fn (User $participant): bool => $participant->can('planProjects'))
    ->allowAgentParticipation();
```

<DynamicSetting language="php" methods="allowAgentParticipation()" expressions="none" />

To restrict who can ask the agent without restricting who can read the discussion, pass a callback that checks the participant.

**Colleagues** posts a message without asking the agent. **Assistant** sends the question and, for a reply, the message you're replying to. Switching back doesn't cancel a pending answer.

Everyone who can read the discussion can see the question and answer. The agent receives no private history, page data or tools. Keep its instructions safe for the whole discussion.

Filament hides the option if the agent implements `HasMiddleware` or `HasProviderOptions`.

Filament checks access, including tenant membership, before sending the question and again before posting the answer. If access changes, the agent can't answer or its answer exceeds 5,000 characters, only the question stays in the discussion.

The option requires access to the page's agent and a discussion that allows replies outside a modal or repeater item. Use `allowAgentParticipation(false)` to turn it off.

## Notifying followers and mentioned users

Use Laravel's `Notifiable` trait on your user model and [set up database notifications](../10-notifications/02-database-notifications.md) on the panel. Each new message or reply notifies followers and mentioned users once, excluding the author.

Use a page route that identifies the record without query parameters or submitted form data. Filament doesn't send notifications for posts inside a mounted modal or repeater item.

The notification links to the message on the original page. Filament hides it from the list and unread count if the recipient can no longer view the discussion. Marking the notification as read doesn't mark the message as read.

## Restricting participation

Use `readOnly()` to prevent posting, replying and resolving. Participants can still follow or unfollow the discussion and mark individual messages as read.

```php
use App\Models\User;
use Filament\Collaboration\Discussion;

Discussion::forPage()
    ->authorizeUsing(static fn (User $participant): bool => $participant->can('viewProjects'))
    ->readOnly();
```

Resolving a discussion prevents new messages and replies until it is reopened. To allow new messages but prevent replies or limit who can resolve and reopen the discussion, use `replyable()` and `resolvable()`:

```php
use App\Models\User;
use Filament\Collaboration\Discussion;

Discussion::forPage()
    ->authorizeUsing(static fn (User $participant): bool => $participant->can('planProjects'))
    ->replyable(false)
    ->resolvable(static fn (User $participant): bool => $participant->can('manageProjects'));
```

<DynamicSetting language="php" methods="readOnly() replyable() resolvable()" expressions="none" />
