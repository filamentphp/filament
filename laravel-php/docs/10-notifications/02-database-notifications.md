---
title: Database notifications
---

## Setting up the notifications table

Use Laravel's `Notifiable` trait on your user model. If you don't already have a `notifications` table, create a migration:

```bash
php artisan make:notifications-table
```

On PostgreSQL, use `json()` for the `data` column. If your user model uses UUIDs or ULIDs, replace `morphs()` with `uuidMorphs()` or `ulidMorphs()` before migrating.

Run `php artisan migrate` to create the table.

## Enabling database notifications

Enable `databaseNotifications()` on your [authenticated panel](../02-panels/authentication) to show a bell with the signed-in user's unread count:

```php
use Filament\Panel;

Panel::make('admin')
    ->databaseNotifications();
```

<DynamicSetting language="php" methods="databaseNotifications()" expressions="none" />

Opening the list loads the latest notifications without marking them as read. Users can mark one notification as read or unread, mark all as read, or clear one or all notifications.

The bell appears in the topbar by default. In a custom layout, you can [place the trigger elsewhere](../../../ui/docs/pages-and-schemas#placing-the-database-notifications-trigger).

## Sending database notifications

Use `sendToDatabase()` to notify a user or a collection of users. Laravel queues these notifications, so run a queue worker if your queue connection is asynchronous.

```php
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;

function importFinished(User $user): void
{
    Notification::make()
        ->title('Import finished')
        ->success()
        ->body(new HtmlString('<a href="/admin/imports">View imports</a>'))
        ->sendToDatabase($user);
}
```

Filament uses the current panel and tenant. Authorize access on the destination page even when only the recipient can see the link.

To also show a pop-up in the current browser, chain `send()` without a recipient:

```php
use App\Models\User;
use Filament\Notifications\Notification;

function notifyImporter(User $user): void
{
    Notification::make()
        ->title('Import finished')
        ->success()
        ->sendToDatabase($user)
        ->send();
}
```

## Receiving database notifications

After [setting up WebSockets](broadcast-notifications#setting-up-websockets-in-a-panel), pass `isEventDispatched: true` to refresh the recipient's unread count and open list when the notification is stored. Chain `broadcast()` to show a pop-up too:

```php
use App\Models\User;
use Filament\Notifications\Notification;

function assignProject(User $user): void
{
    Notification::make()
        ->title('Project assigned')
        ->info()
        ->sendToDatabase($user, isEventDispatched: true)
        ->broadcast($user);
}
```

By default, `sendToDatabase()` stores the notification without signaling open pages. The list and unread count refresh on reconnect, so recipients can still read notifications they missed while offline or with the page closed.

## Marking notifications as read from actions

Use `markAsRead()` on a notification [action](overview#adding-actions-to-notifications) to mark the notification as read after its action is used from the list, or `markAsUnread()` to mark it as unread:

```php
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

function notifyImported(User $user): void
{
    Notification::make()
        ->title('Import finished')
        ->actions([
            Action::make('view')
                ->url('/admin/imports/12')
                ->markAsRead(),
        ])
        ->sendToDatabase($user);
}
```

Stored actions keep the URLs and page actions they were sent with. The destination page or action checks the recipient's access again when the action is used.

## Sending notifications from a background job

Outside a panel request, pass the panel ID and, for a tenant panel, the tenant model. Use `send()` with a recipient to show a pop-up on their next full visit to a regular page in that panel and tenant, or chain both methods to keep a copy:

```php
use App\Models\Organization;
use App\Models\User;
use Filament\Notifications\Notification;

function reportReady(User $user, Organization $team): void
{
    Notification::make()
        ->title('Report ready')
        ->success()
        ->sendToDatabase($user, panel: 'app', tenant: $team)
        ->send($user, panel: 'app', tenant: $team);
}
```

Dismissing the pop-up leaves the stored copy unread.

## Using Laravel's notification system

Pass `toDatabase()` to the user's `notify()` method:

```php
use App\Models\User;
use Filament\Notifications\Notification;

function notifyOwner(User $user): void
{
    $user->notify(
        Notification::make()
            ->title('Import finished')
            ->toDatabase(panel: 'admin'),
    );
}
```

In your own Laravel notification's `toDatabase()` method, return `getDatabaseMessage(panel: 'admin')` instead. Pass `tenant: $team` for a tenant panel.
