---
title: Overview
---

## Sending a notification

Call `send()` during a request with a session, including in a controller before redirecting to a panel page:

```php
use Filament\Notifications\Notification;

Notification::make()
    ->title('Saved')
    ->success()
    ->send();
```

Filament takes queued messages from the session when it renders a panel page or returns a component method result. Concurrent requests or tabs may miss a message or show it more than once. Use [frontend notifications](../../../ui/docs/notifications) to send or dismiss a popup in the browser.

## Setting the content

Strings render as plain text. Use `HtmlString` for sanitized inline markup, including links, in the title or body. Escape interpolated values and check access at the destination.

```php
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;

Notification::make('import')
    ->title('Import finished')
    ->body(new HtmlString('Review the <a href="/admin/imports">import results</a>.'))
    ->icon('heroicon-document-text')
    ->iconColor('warning')
    ->color('warning')
    ->persistent()
    ->send();
```

Use `success()`, `info()`, `warning()` or `danger()` to set the default icon and icon color, or pass the name to `status()`. `color()` sets the background separately.

## Keeping a notification open

Use `persistent()` to keep a message open until dismissed. Pass an ID to `make()` to replace an open popup with that ID. Otherwise each send generates a new ID.

## Configuring the panel

Notifications appear at the top end of the page for 6 seconds by default. Set the duration in milliseconds:

```php
use Filament\Alignment;
use Filament\Panel;
use Filament\VerticalAlignment;

Panel::make('admin')
    ->notificationDuration(8000)
    ->notificationsAlignment(Alignment::Start)
    ->notificationsVerticalAlignment(VerticalAlignment::End);
```

## Customizing action feedback

Pass a notification to `successNotification()` or `failureNotification()` without calling `send()`. The action supplies the success or danger status unless you set one. The last notification or title setting for each outcome wins. Forms take the same settings to [report their submission result](../forms/overview#customizing-submission-notifications).

<DynamicSetting language="php" methods="successNotification() failureNotification()" expressions="none" />

```php
use Filament\Actions\Action;
use Filament\Notifications\Notification;

Action::make('publish')
    ->successNotification(Notification::make()->title('Published')->body('Your post is live.'));
```
