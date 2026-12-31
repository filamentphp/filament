---
title: Database notifications
---

## Setting up the notifications table

Append a migration to `All` in `database/migrations/migrations.go`, then run `laravel migrate`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
)

db.Migration{
	Name: "2026_12_22_000001_create_filament_notifications_table",
	Run:  filament.CreateNotificationsTable,
}
```

## Enabling database notifications

Enable `DatabaseNotifications(true)` on your [authenticated panel](../02-panels/authentication) to show a bell with the signed-in user's unread count:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("admin").
	Login[models.User]().
	CanAccessPanel(func(user *models.User) bool { return user.IsAdmin }).
	DatabaseNotifications(true)
```

<DynamicSetting language="go" methods="DatabaseNotifications()" expressions="none" />

Opening the list loads the latest notifications without marking them as read. Users can mark one notification as read or unread, mark all as read, or clear one or all notifications.

If you use a custom layout, [place the database notifications trigger](../../../ui/docs/02-pages-and-schemas.md#placing-the-database-notifications-trigger) where you want the bell to appear.

## Sending database notifications

Use `SendToDatabase()` to notify one or more users. Each recipient can only read notifications for their user type and authentication ID in the current panel and tenant.

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func importFinished(ctx *filament.Context, user *models.User) error {
	return filament.NewNotification().
		Title("Import finished").
		Success().
		Body(filament.HTMLString(`<a href="/admin/imports">View imports</a>`)).
		SendToDatabase(ctx, user)
}
```

Authorize access on the destination page even when only the recipient can see the link.

To also show a pop-up in the current browser, call `Send()` on the same notification. Dismissing the pop-up leaves the stored copy unread.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/models"
)

func exportReady(ctx *filament.Context) error {
	notification := filament.NewNotification().
		Title("Export ready").
		Success()

	if err := notification.SendToDatabase(ctx, auth.User[models.User](ctx)); err != nil {
		return err
	}

	return notification.Send(ctx.Request())
}
```

## Receiving database notifications

After [setting up WebSockets](broadcast-notifications#setting-up-websockets-in-a-panel), use `SendToDatabaseAndDispatch()` to refresh each recipient's unread count and open list when the notification is stored. Call `Broadcast()` to show a pop-up too:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func assignProject(ctx *filament.Context, user *models.User) error {
	notification := filament.NewNotification().
		Title("Project assigned").
		Info()

	if err := notification.SendToDatabaseAndDispatch(ctx, user); err != nil {
		return err
	}

	return notification.Broadcast(ctx, user)
}
```

`SendToDatabase()` stores the notification without signaling open pages. The list and unread count refresh on reconnect, so recipients can still read notifications they missed while offline or with the page closed.

## Marking notifications as read from actions

Use `MarkAsRead(true)` on a notification [action](overview#adding-actions-to-notifications) to mark the notification as read after its action is used from the list, or `MarkAsUnread(true)` to mark it as unread:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"

	"app/models"
)

func notifyImported(ctx *filament.Context, user *models.User) error {
	return filament.NewNotification().
		Title("Import finished").
		Actions(
			actions.NewAction("view").
				URL("/admin/imports/12").
				MarkAsRead(true),
		).
		SendToDatabase(ctx, user)
}
```

Stored actions keep the URLs and page actions they were sent with. The destination page or action checks the recipient's access again when the action is used.

## Sending notifications from a background job

Outside a panel request, pass the configured panel to `Panel()` and, for a [tenant panel](../02-panels/tenancy), the tenant model to `Tenant()`.

Use `SendOnNextVisit()` to show a pop-up on the recipient's next full visit to the enabled panel. Call both methods to keep a copy:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func notifyOwner(ctx context.Context, panel *filament.Panel, organization *models.Organization, user *models.User) error {
	notification := filament.NewNotification().
		Title("Report ready").
		Panel(panel).
		Tenant(organization)

	if err := notification.SendToDatabase(ctx, user); err != nil {
		return err
	}

	return notification.SendOnNextVisit(ctx, user)
}
```
