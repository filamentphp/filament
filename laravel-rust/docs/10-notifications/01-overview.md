---
title: Overview
---

## Sending a notification

Call `send()` during a request with a session, including in a controller before redirecting to a panel page:

```rust
use filament::notifications::Notification;
use laravel::http::Request;

async fn saved(request: &Request) -> laravel::Result<()> {
    Notification::new()
        .title("Saved")
        .success()
        .send(request)
        .await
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

## Adding actions to notifications

Notifications support [actions](../actions/overview), which render as small links below the content. Use `button()` or other [trigger styles](../actions/overview#choosing-a-trigger-style) to change how they look:

```rust
use filament::Color;
use filament::actions::Action;
use filament::notifications::Notification;
use laravel::http::Request;

async fn shipped(request: &Request) -> laravel::Result<()> {
    Notification::new()
        .title("Order shipped")
        .success()
        .actions([
            Action::new("view")
                .button()
                .url("/admin/orders/5"),
            Action::new("unship")
                .color(Color::Gray)
                .page("/admin/orders/5"),
        ])
        .send(request)
        .await
}
```

A notification action opens a URL, runs an action on a page or dispatches a browser event. It can't run its own `action()` handler or open a modal. Actions hidden with `hidden()` or `visible()` are left out when the notification is sent, so a condition on the current user describes the sender, not the recipient. Showing an action is never permission: the destination page or action checks access when it's used.

### Opening URLs from notification actions

Pass a URL to `url()`, and use `open_url_in_new_tab(true)` to open it in a new tab. Use `post_to_url(true)` to send a POST request to a URL on the same origin:

```rust
use filament::actions::Action;

Action::new("view")
    .url("/admin/orders/5")
    .open_url_in_new_tab(true)
```

Filament only follows `http`, `https`, `mailto` and `tel` URLs. Authorize the destination route.

### Running a page action from a notification

Use `page()` with a page's URL to run that page's action with the same key when the button is used. The page resolves its action for the current user and checks visibility, authorization and the record as its own button would, then shows the action's success notification and follows its redirect:

```rust
use filament::Context;
use filament::actions::Action;
use filament::notifications::Notification;
use filament::resources::Resource;
use crate::models::{Order, User};

async fn notify_shipped(
    context: &Context,
    orders: &Resource<Order, User>,
    user: &User,
    order: &Order,
) -> laravel::Result<()> {
    let url = orders
        .url()
        .context(context)
        .page("edit")
        .record(order)
        .build()?;

    Notification::new()
        .title("Order shipped")
        .actions([Action::new("unship").page(url)])
        .send_to_database(user, context)
        .await
}
```

The page action must not need a modal or a form. If more than one action on the page uses the key, pass the full key, such as `Action::new("headerActions.unship")`. To keep an action off the page itself, call `hidden_trigger(true)` on it. A stored action stops working if the page or its action is removed; using it then shows an error.

### Dispatching browser events from notification actions

Use `dispatch()` to dispatch a browser event on `window`, and `dispatch_data()` to set the event's `detail`. Listen for it in your [frontend code](../../../ui/docs/notifications#handling-notification-events):

```rust
use filament::actions::Action;
use serde_json::json;

Action::new("track")
    .dispatch("trackOrder")
    .dispatch_data(json!({"order": 5}))
```

### Closing notifications from actions

Use `close()` to close the pop-up after its action succeeds. For a [database notification](database-notifications), `close()` removes it from the list. A failed action keeps the notification open:

```rust
use filament::actions::Action;

Action::new("unship")
    .page("/admin/orders/5")
    .close()
```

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
