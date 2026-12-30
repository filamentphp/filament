---
title: Broadcast notifications
---

## Sending broadcast notifications

Use `Broadcast()` to show a pop-up on a user's open panel pages, even from a background job. You can pass one or more users:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func projectAssigned(ctx *filament.Context, user *models.User) error {
	return filament.NewNotification().
		Title("Project assigned").
		Info().
		Broadcast(ctx, user)
}
```

Filament uses the current panel and tenant. [Outside a panel request](database-notifications#sending-notifications-from-a-background-job), pass the configured panel to `Panel()` and, for a tenant panel, the tenant model to `Tenant()`.

Delivery is best effort. A pop-up may arrive late, appear more than once or never appear. Filament doesn't replay missed pop-ups after reconnecting. [Store a copy](database-notifications#receiving-database-notifications) if the recipient needs to read it later.

## Setting up WebSockets in a panel

Configure [panel access](../02-panels/authentication) and [real-time updates](../03-schemas/realtime) with Reverb. Use the same application key and [cache store](https://laravel.com/go/docs/cache) across web servers and background workers. You don't need a notifications table, model observers or a queue worker for pop-ups.

After commit, Filament signals a private channel for the user, panel and tenant. Filament checks access when each tab joins and again when it fetches a pop-up, which expires after one minute.

Pass the transaction context when sending a notification inside a transaction.

Authenticated users receive live notifications on regular panel pages by default. To stop a panel receiving live notifications, use `Broadcasting(false)`. This leaves real-time updates for records enabled.

<DynamicSetting language="go" methods="Broadcasting()" expressions="none" />
