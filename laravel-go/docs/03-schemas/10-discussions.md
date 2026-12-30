---
title: Discussions
---

## Adding a discussion to a page

Add `collaboration.ForPage[models.User]()` as a source of a [timeline](09-timeline.md) to give the page its own discussion. Participants can post messages, reply, copy a link to a message, and resolve or reopen the discussion.

Each participant marks messages as read independently. Your own messages start as read.

Add a [collaboration center](11-collaboration-center.md) to let participants find conversations across pages.

Keep the panel ID and page slug stable. Changing either starts a new page discussion.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

schemas.NewTimeline().
	Sources([]filament.TimelineSource{
		collaboration.ForPage[models.User]().
			AuthorizeUsing(func(_ *filament.Context, participant *models.User) error {
				return auth.Allow(participant.IsAdmin)
			}),
	})
```

Add these migrations to your application's `database/migrations` list and run `go run . migrate` before opening the page. Both migrations are required even if you don't use the collaboration center:

```go
import (
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"go.laravel.com/db"
)

[]db.Migration{
	{Name: "2026_12_21_000000_create_filament_discussions", Run: collaboration.CreateTables},
	{Name: "2026_12_26_000000_create_filament_discussion_origins", Run: collaboration.AddOrigins},
}
```

Configure `CanAccessPanel()` for a database-backed session user model whose `AuthIdentifier()` returns its primary key as a string.

Filament checks panel and tenant access before calling `AuthorizeUsing()`. Check the supplied `participant` against the page and record permissions, since Filament also checks people other than the signed-in user.

## Discussing a record

Use `ForRecord()` when the discussion should follow a saved model [subject](../forms/subjects) across pages in the same panel and tenant. Each source alongside it checks access independently.

Keep the model's type, connection name, database name and table stable. Moving the database to another server keeps its discussions.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

schemas.NewTimeline().
	Sources([]filament.TimelineSource{
		collaboration.ForRecord[models.User]().
			AuthorizeUsing(func(ctx *filament.Context, participant *models.User) error {
				project, err := ctx.Subject[models.Project]()
				if err != nil {
					return err
				}

				return auth.Allow(project != nil && project.Owner == participant.AuthIdentifier())
			}),
	})
```

Use the same audience check everywhere you show the same discussion. To keep separate conversations for different audiences on the same record or page, give each source a distinct `Name()`, such as `Name("staff")`. Changing the name starts a separate discussion.

The name is also the timeline source key. `WithoutName()` restores the unnamed discussion and its default key, `discussion`. Source keys must be unique within the timeline, nonblank and free of colons.

## Sharing a participant check

Use `AuthorizeParticipantUsing()` on a resource to share a participant check between its record discussions and [presence](09-presence.md). Use `AuthorizeNamedParticipantUsing()` for a named audience:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/models"
)

var _ = filament.NewResource[models.Project]().
	AuthorizeParticipantUsing(func(ctx *filament.Context, participant *models.User) error {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return err
		}

		return auth.Allow(project != nil && project.Owner == participant.AuthIdentifier())
	}).
	AuthorizeNamedParticipantUsing("staff", func(_ *filament.Context, participant *models.User) error {
		return auth.Allow(participant.IsAdmin)
	})
```

The check applies to the same model and audience name on every resource and custom page in that panel. Use `collaboration.ForRecord[models.User]()` and `schemas.PresenceForRecord()` for the default audience, or add `Name("staff")` to both for the staff audience.

Register each audience on only one resource. Use `WithoutAuthorizeParticipantUsing()` or `WithoutAuthorizeNamedParticipantUsing()` to remove a check.

Use `AuthorizeUsing()` on the component only when no check is registered for that audience, including when the model has no resource. Without either check, Filament hides record discussions and presence. Page discussions still require `AuthorizeUsing()`.

## Mentioning people

Use `MentionableUsersUsing()` to return users matching the search. The callback receives the current participant reloaded from the database. Filament checks candidates' access again before saving a mention and hides names when people lose access.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"go.laravel.com/auth"

	"app/models"
)

collaboration.ForPage[models.User]().
	AuthorizeUsing(func(_ *filament.Context, participant *models.User) error {
		return auth.Allow(participant.IsAdmin)
	}).
	MentionableUsersUsing(func(ctx *filament.Context, participant *models.User, search string) ([]models.User, error) {
		query, err := ctx.NewQuery[models.User]()
		if err != nil {
			return nil, err
		}

		return query.Where("id", "!=", participant.ID).
			WhereLike("name", "%"+search+"%", false).
			OrderBy("name").
			Limit(20).
			Get(ctx)
	})
```

Filament displays the user's `Name` or `Participant` if the name is missing or blank. Use `WithoutMentionableUsers()` to disable mention search and selection.

## Asking an agent in a discussion

After [registering an agent](../02-panels/10-agents.md), use `AllowAgentParticipation(true)` on a page or record discussion:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"go.laravel.com/auth"

	"app/models"
)

collaboration.ForPage[models.User]().
	AuthorizeUsing(func(_ *filament.Context, participant *models.User) error {
		return auth.Allow(participant.IsAdmin)
	}).
	AllowAgentParticipation(true)
```

<DynamicSetting language="go" methods="AllowAgentParticipation()" expressions="none" />

To restrict who can ask the agent without restricting who can read the discussion, pass a callback that checks the participant.

**Colleagues** posts a message without asking the agent. **Assistant** sends the question and, for a reply, the message you're replying to. Switching back doesn't cancel a pending answer.

Everyone who can read the discussion can see the question and answer. The agent receives no private history, page data or tools. Keep its instructions, hooks and middleware safe for the whole discussion.

Filament hides the option for agents with an output schema or options on a provider target, including failover targets. Middleware must return the provider's answer unchanged.

Filament checks access, including tenant membership, before sending the question and again before posting the answer. If access changes, the agent can't answer or its answer exceeds 5,000 characters, only the question stays in the discussion.

The option requires access to the page's agent and a discussion that allows replies outside a modal or repeater item. Use `AllowAgentParticipation(false)` to turn it off.

## Notifying followers and mentioned users

[Set up database notifications](../10-notifications/02-database-notifications.md) on the panel. Each new message or reply notifies followers and mentioned users once, excluding the author.

Use a page route that identifies the record without query parameters or submitted form data. Filament doesn't send notifications for posts inside a mounted modal or repeater item.

The notification links to the message on the original page. Filament hides it from the list and unread count if the recipient can no longer view the discussion. Marking the notification as read doesn't mark the message as read.

## Restricting participation

Use `ReadOnly(true)` to prevent posting, replying and resolving. Participants can still follow or unfollow the discussion and mark individual messages as read.

Resolving a discussion blocks new messages and replies until it is reopened. To allow new messages but prevent replies or limit who can resolve and reopen the discussion, use `Replyable()` and `Resolvable()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"go.laravel.com/auth"

	"app/models"
)

collaboration.ForPage[models.User]().
	AuthorizeUsing(func(_ *filament.Context, participant *models.User) error {
		return auth.Allow(participant.HasVerifiedEmail())
	}).
	Replyable(false).
	Resolvable(func(_ *filament.Context, participant *models.User) (bool, error) {
		return participant.IsAdmin, nil
	})
```

<DynamicSetting language="go" methods="ReadOnly() Replyable() Resolvable()" expressions="none" />
