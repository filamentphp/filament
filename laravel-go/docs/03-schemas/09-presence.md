---
title: Presence
---

## Showing who is on a page

Place `schemas.PresenceForPage()` where you want to show the other people on the page. Use `AuthorizeUsing()` to decide who may participate:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

schemas.PresenceForPage().
	AuthorizeUsing(func(_ *filament.Context, participant *models.User) error {
		return auth.Allow(participant.IsAdmin)
	})
```

Configure [panel access](../panels/authentication) and [real-time updates](realtime), and use a [cache store](https://laravel.com/go/docs/cache) shared by your servers that supports atomic locks. Filament uses the signed-in user's `Name` and groups their tabs together.

Check the supplied `participant`, who may be someone other than the current user. Filament separates panels and tenants and checks access again before sharing a participant's name or focus.

## Showing who is working on a record

Use `schemas.PresenceForRecord()` inside a form to share presence across pages for the same saved [subject](../forms/subjects):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/models"
)

forms.NewForm("post").
	Subject(filament.NewSubject[models.Post]().
		ResolveUsing(func(ctx *filament.Context) (*models.Post, error) {
			post, err := model.Query[models.Post]().
				Find(db.Writer(ctx), ctx.Request().URL.Query().Get("post"))
			if err != nil {
				return nil, err
			}

			return &post, auth.Authorize(ctx, models.UpdatePost(&post))
		})).
	Schema([]filament.Component{
		schemas.PresenceForRecord().
			AuthorizeUsing(func(ctx *filament.Context, participant *models.User) error {
				post, err := ctx.Subject[models.Post]()
				if err != nil {
					return err
				}

				return models.UpdatePost(post)(ctx, participant)
			}),
		forms.NewTextInput("title"),
		forms.NewTextInput("summary"),
	})
```

You may [share a participant check](10-discussions.md#sharing-a-participant-check) with record discussions by calling `AuthorizeParticipantUsing()` on the resource.

Filament shows focus beside a visible field with the same path on the same page, form and record. Fields inside modals or repeater items and fields revealed only by unsaved changes don't share focus.

Use `PresenceForPage()` for focus on forms without a subject. For forms with a subject, only `PresenceForRecord()` shares focus, so a change of record can't move a focus indicator to the wrong record.

Presence doesn't send draft values, lock fields, grant access or replace [conflict protection](../forms/persistence#resolving-concurrent-edits).

## Separating audiences

Give each audience a distinct `Name()` when different groups work on the same page or record. If you place two presence components in the same schema, give them different [keys](overview#setting-component-keys):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

schemas.PresenceForPage().
	Key("staffPresence").
	Name("staff").
	AuthorizeUsing(func(_ *filament.Context, participant *models.User) error {
		return auth.Allow(participant.IsAdmin)
	})
```

## Recovering from a dropped connection

Filament checks presence every 10 seconds and when you reconnect. A tab that stops responding expires after 30 seconds. Other participants stop seeing it on their next check.
