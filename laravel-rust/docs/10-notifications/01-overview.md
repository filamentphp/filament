---
title: Overview
---

## Sending a notification

Call `send()` during a request with a session, including in a controller before redirecting to a panel page:

```rust
use filament::notifications::Notification;
use laravel::http::Request;

fn saved(request: &Request) -> laravel::Result<()> {
    Notification::new()
        .title("Saved")
        .success()
        .send(request)
}
```

Filament takes queued messages from the session when it renders a panel page or returns a component method result. Concurrent requests or tabs may miss a message or show it more than once. Use [frontend notifications](../../../ui/docs/notifications) to send or dismiss a popup in the browser.

## Setting the content

Strings render as plain text. Use `HtmlString` for sanitized inline markup, including links, in the title or body. Escape interpolated values and check access at the destination.

```rust
use filament::notifications::Notification;
use filament::{Color, HtmlString};

Notification::new()
    .id("import")
    .title("Import finished")
    .body(HtmlString::new(r#"Review the <a href="/admin/imports">import results</a>."#))
    .icon("heroicon-document-text")
    .icon_color(Color::Warning)
    .color(Color::Warning)
    .persistent(true)
```

Use `success()`, `info()`, `warning()` or `danger()` to set the default icon and icon color, or pass a `filament::notifications::Status` to `status()`. `color()` sets the background separately.

## Keeping a notification open

Use `persistent(true)` to keep a message open until dismissed. Set `id()` to replace an open popup with that ID. Otherwise each send generates a new ID.

## Configuring the panel

Notifications appear at the top end of the page for 6 seconds by default. Set the duration in milliseconds:

```rust
use filament::{Alignment, Panel, VerticalAlignment};

Panel::new("admin")
    .notification_duration(8000)
    .notifications_alignment(Alignment::Start)
    .notifications_vertical_alignment(VerticalAlignment::End)
```

## Customizing action feedback

Pass a notification to `success_notification()` or `failure_notification()` without calling `send()`. The action supplies the success or danger status unless you set one. The last notification or title setting for each outcome wins. Forms take the same settings to [report their submission result](../forms/overview#customizing-submission-notifications).

<DynamicSetting language="rust" methods="success_notification() failure_notification()" expressions="none" />

```rust
use filament::actions::Action;
use filament::notifications::Notification;

Action::new("publish")
    .success_notification(Notification::new().title("Published").body("Your post is live."))
```
