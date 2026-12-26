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
