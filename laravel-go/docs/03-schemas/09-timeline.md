---
title: Timeline
---

## Showing activity

Add a `Timeline` to a page or modal schema. Pass one or more sources to `Sources()`. Filament shows the newest entries first, breaking ties by source key and then entry ID.

To show changes to a saved record, use the [record history](record-history) source. Its source key for [links to entries](../../../ui/docs/02-pages-and-schemas.md#rendering-a-timeline) is `history`.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func AccountActivity(source filament.TimelineSource) *schemas.Timeline {
	return schemas.NewTimeline().
		Sources([]filament.TimelineSource{source})
}
```

The default component key is `timeline`. Use `Key("accountActivity")` to distinguish two timelines in the same schema.

## Defining a source

Implement `filament.TimelineSource` to return a page of entries. Application sources use the `text` renderer, which displays `data.text` as plain text. For example, you can show when the [signed-in user](../security/authorizing-users#reading-the-user-from-the-request) verified their email address:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/models"
)

type AccountUpdates struct{}

var _ filament.TimelineSource = AccountUpdates{}

func (AccountUpdates) Key() string { return "account" }

func (AccountUpdates) Type() string { return "text" }

func (AccountUpdates) Methods() map[string]filament.Method { return nil }

func (AccountUpdates) Page(ctx *filament.Context, cursor, focus *string) (*filament.TimelinePage, error) {
	user := auth.User[models.User](ctx)
	if user == nil {
		return nil, nil
	}
	if user.EmailVerifiedAt == nil {
		return &filament.TimelinePage{}, nil
	}

	return &filament.TimelinePage{
		Entries: []filament.TimelineEntry{{
			ID:         "verified",
			OccurredAt: user.EmailVerifiedAt.UTC().Format("2006-01-02T15:04:05.000000Z"),
			Data:       map[string]any{"text": "Email address verified"},
		}},
	}, nil
}
```

Each source must check the current viewer's access to its [subject](../forms/subjects) and every value it returns. Return `nil, nil` to omit a source or `&filament.TimelinePage{}, nil` to show an empty one.

Give each source a unique nonempty key without colons. Use a stable string ID within each source and UTC timestamps with six fractional digits and a trailing `Z`.

## Loading older entries

Set `TimelinePage.NextCursor` to a string pointer when more entries are available. Filament passes each source its own `cursor` when the viewer requests older activity. A link to an entry passes its ID as `focus` only to that source.

Treat both values as untrusted input and look up entries only within the viewer's current tenant and record scope.

If the record or the viewer's access can change between requests, set `Props["scope"]` to a stable string identifying that scope. When it changes, Filament discards previously loaded entries and requests the first page again.

## Adding server methods

Return [read and write methods](custom-components#adding-server-methods) from `Methods()` using `filament.NewMethod()` and `filament.NewWriteMethod()`. Filament prefixes each name with the source key, so a method named `details` on the `account` source is called as `account:details` on the timeline.

Disabling the timeline or a component around it blocks write methods but still allows reads, including loading older entries.

Authorize each method separately, even when `Page()` omits the source.
