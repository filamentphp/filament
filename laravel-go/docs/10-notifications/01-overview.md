---
title: Overview
---

## Sending a notification

Call `Send()` during a request with a session, including in a controller before redirecting to a panel page:

```go
import (
    "github.com/filamentphp/filament-laravel-go"
    "go.laravel.com/web"
)

func saved(request *web.Request) error {
    return filament.NewNotification().
        Title("Saved").
        Success().
        Send(request)
}
```

Filament takes queued messages from the session when it renders a panel page or returns a component method result. Concurrent requests or tabs may miss a message or show it more than once. Use [frontend notifications](../../../ui/docs/notifications) to send or dismiss a popup in the browser.

## Setting the content

Strings render as plain text. Use `HTMLString` for sanitized inline markup, including links, in the title or body. Escape interpolated values and check access at the destination.

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewNotification().
    ID("import").
    Title("Import finished").
    Body(filament.HTMLString(`Review the <a href="/admin/imports">import results</a>.`)).
    Icon("heroicon-document-text").
    IconColor(filament.ColorWarning).
    Color(filament.ColorWarning).
    Persistent(true)
```

Use `Success()`, `Info()`, `Warning()` or `Danger()` to set the default icon and icon color, or pass the lowercase name to `Status()`. `Color()` sets the background separately.

## Adding actions to notifications

Notifications support [actions](../actions/overview), which render as small links below the content. Use `Button()` or other [trigger styles](../actions/overview#choosing-a-trigger-style) to change how they look:

```go
import (
    "github.com/filamentphp/filament-laravel-go"
    "github.com/filamentphp/filament-laravel-go/actions"
    "go.laravel.com/web"
)

func shipped(request *web.Request) error {
    return filament.NewNotification().
        Title("Order shipped").
        Success().
        Actions(
            actions.NewAction("view").
                Button().
                URL("/admin/orders/5"),
            actions.NewAction("unship").
                Color(filament.ColorGray).
                Page("/admin/orders/5"),
        ).
        Send(request)
}
```

A notification action opens a URL, runs an action on a page or dispatches a browser event. It can't run its own `Action()` handler or open a modal, and sending such a notification returns an error. Actions hidden with `Hidden()` or `Visible()` are left out when the notification is sent, so a condition on the current user describes the sender, not the recipient. Showing an action is never permission: the destination page or action checks access when it's used.

### Opening URLs from notification actions

Pass a URL to `URL()`, and use `OpenURLInNewTab(true)` to open it in a new tab. Use `PostToURL(true)` to send a POST request to a URL on the same origin:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("view").
    URL("/admin/orders/5").
    OpenURLInNewTab(true)
```

Filament only follows `http`, `https`, `mailto` and `tel` URLs. Authorize the destination route.

### Running a page action from a notification

Use `Page()` with a page's URL to run that page's action with the same key when the button is used. The page resolves its action for the current user and checks visibility, authorization and the record as its own button would, then shows the action's success notification and follows its redirect:

```go
import (
    "github.com/filamentphp/filament-laravel-go"
    "github.com/filamentphp/filament-laravel-go/actions"

    "app/models"
)

func notifyShipped(ctx *filament.Context, orders filament.ResourceReader, user *models.User, order *models.Order) error {
    url, err := orders.URL().Page("edit").Record(order).Build(ctx)
    if err != nil {
        return err
    }

    return filament.NewNotification().
        Title("Order shipped").
        Actions(
            actions.NewAction("unship").
                Page(url),
        ).
        SendToDatabase(ctx, user)
}
```

The page action must not need a modal or a form. If more than one action on the page uses the key, pass the full key, such as `actions.NewAction("headerActions.unship")`. To keep an action off the page itself, call `HiddenTrigger(true)` on it. A stored action stops working if the page or its action is removed; using it then shows an error.

### Dispatching browser events from notification actions

Use `Dispatch()` to dispatch a browser event on `window`, and `DispatchData()` to set the event's `detail`. Listen for it in your [frontend code](../../../ui/docs/notifications#handling-notification-events):

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("track").
    Dispatch("trackOrder").
    DispatchData(map[string]any{"order": 5})
```

### Closing notifications from actions

Use `Close()` to close the pop-up after its action succeeds. For a [database notification](database-notifications), `Close()` removes it from the list. A failed action keeps the notification open:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("unship").
    Page("/admin/orders/5").
    Close()
```

## Keeping a notification open

Use `Persistent(true)` to keep a message open until dismissed. Set `ID()` to replace an open popup with that ID. Otherwise each send generates a new ID.

## Configuring the panel

Notifications appear at the top end of the page for 6 seconds by default. Set the duration in milliseconds:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
    NotificationDuration(8000).
    NotificationsAlignment(filament.AlignmentStart).
    NotificationsVerticalAlignment(filament.VerticalAlignmentEnd)
```

## Customizing action feedback

Pass a notification to `SuccessNotification()` or `FailureNotification()` without calling `Send()`. The action supplies the success or danger status unless you set one. The last notification or title setting for each outcome wins. Forms take the same settings to [report their submission result](../forms/overview#customizing-submission-notifications).

<DynamicSetting language="go" methods="SuccessNotification() FailureNotification()" expressions="none" />

```go
import (
    "github.com/filamentphp/filament-laravel-go"
    "github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewAction("publish").
    SuccessNotification(filament.NewNotification().Title("Published").Body("Your post is live."))
```
