---
title: Inbox
---

## Introduction

An `Inbox` shows outstanding work on a [page](../panels/pages) or dashboard. **Mine** includes work assigned to you and your groups. You can also filter by person or group, see unassigned items or view all the work you have access to.

## Defining sources

Pass one callback per source to `Sources()`. This example uses an authenticated panel where administrators form the Sales group.

On a [tenant panel](../panels/tenancy), register `Project` as a tenant-scoped resource so `ctx.NewQuery[models.Project]()` filters by the current tenant. Return an `InboxItem` for each of the user's projects that needs a follow-up call:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

func followUpCalls(ctx *filament.Context) ([]*schemas.InboxItem, error) {
	user := models.CurrentUser(ctx)
	query, err := ctx.NewQuery[models.Project]()
	if err != nil {
		return nil, err
	}

	projects, err := query.
		WhereEq("owner", user.AuthIdentifier()).
		WhereEq("needs_call", true).
		OrderBy("id").
		Get(ctx)
	if err != nil {
		return nil, err
	}

	var items []*schemas.InboxItem
	for _, project := range projects {
		items = append(items, schemas.NewInboxItem(fmt.Sprintf("call-%d", project.ID)).
			Title("Follow up on " + project.Name).
			AssignedToGroup("sales", "Sales", user.IsAdmin))
	}

	return items, nil
}

filament.NewPage("inbox").
	Content([]filament.Component{
		schemas.NewInbox().
			Sources(followUpCalls),
	})
```

Only return work the current user may see. Filament sends every returned item to the browser so it can filter and count them.

Use a stable, non-blank key without dots, unique across sources. To show the same work on a dashboard, pass `followUpCalls` to another inbox there. Give each inbox on the same page a distinct `Key()`.

## Assigning work

Use `AssignedTo()` for a person or `AssignedToGroup()` for a group. Pass the assignee's ID, display name and whether the item belongs in **Mine** for this user. Omit both methods for unassigned work.

```go
import (
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

func callAcme(assignee, viewer *models.User) *schemas.InboxItem {
	return schemas.NewInboxItem("call-42").
		Title("Call Acme").
		AssignedTo(assignee.AuthIdentifier(), assignee.Name, viewer.ID == assignee.ID)
}
```

Assignment grants no access. Calculate group membership each time the source runs.

## Acting on an item

Use [actions](../actions/overview) to open, assign, reassign, complete or withdraw an item. Filament runs the sources again before dispatching an action. Check access on the destination route too.

```go
import (
	"net/http"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/web"

	"app/models"
)

func callActions(item *schemas.InboxItem, project models.Project, projectURL, inboxURL string) *schemas.InboxItem {
	return item.Actions(
		actions.NewAction("open").
			URL(projectURL),
		actions.NewAction("complete").
			AuthorizeUsing(func(ctx *filament.Context) error {
				return auth.Allow(models.CurrentUser(ctx).IsAdmin)
			}).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				query, err := ctx.NewQuery[models.Project]()
				if err != nil {
					return nil, err
				}
				changed, err := query.
					WhereEq("id", project.ID).
					WhereEq("owner", auth.ID(ctx)).
					WhereEq("needs_call", true).
					Update(ctx, db.Values{"needs_call": false})
				if err != nil {
					return nil, err
				}
				if changed != 1 {
					return nil, web.Errorf(http.StatusConflict, "This call has changed.")
				}

				return nil, nil
			})).
			SuccessRedirectURL(inboxURL),
	)
}
```

Update the shared record once and redirect to refresh the inbox. When anyone opens the inbox again, the source omits the completed call. Reading a notification leaves the call open.

## Listing review requests and agent tasks

Add [`actions.ApprovalsInbox()`](../actions/approvals#deciding-requests-in-the-inbox) for each resource whose approval requests you want to list, and [`agents.TasksInbox()`](../panels/agents#adding-tasks-to-the-inbox) for delegated tasks waiting for an answer. Pass them alongside your own sources:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func WorkInbox[T any](orders *filament.Resource[T]) *schemas.Inbox {
	return schemas.NewInbox().
		Sources(
			actions.ApprovalsInbox(orders),
			agents.TasksInbox(),
		)
}
```

Users decide requests and answer tasks from the inbox with the same permission checks as in the timeline and the assistant.
