---
title: Broadcast notifications
---

## Sending broadcast notifications

Use `broadcast()` to show a pop-up on a user's open panel pages, even from a background job. You can pass one user or a collection of users:

```php
use App\Models\User;
use Filament\Notifications\Notification;

function projectAssigned(User $user): void
{
    Notification::make()
        ->title('Project assigned')
        ->info()
        ->broadcast($user);
}
```

Filament uses the current panel and tenant. Outside a panel request, pass the panel ID and, for a tenant panel, the tenant model: `broadcast($user, panel: 'app', tenant: $team)`.

Delivery is best effort. A pop-up may arrive late, appear more than once or never appear. Filament doesn't replay missed pop-ups after reconnecting. [Store a copy](database-notifications#receiving-database-notifications) if the recipient needs to read it later.

## Setting up WebSockets in a panel

Configure [panel access](../02-panels/authentication) and [real-time updates](../03-schemas/realtime). Use the same application key and shared cache store across web servers and queue workers.

Run a queue worker if your queue connection is asynchronous. You don't need a notifications table for pop-ups.

After commit, Filament signals a private channel for the user, panel and tenant. Filament checks access when each tab joins and again when it fetches a pop-up, which expires after one minute.

If you have open transactions on multiple database connections, send the notification after they commit.

Authenticated users receive live notifications on regular panel pages by default. To stop a panel receiving live notifications, use `broadcasting(false)`. This leaves real-time updates for records enabled.

<DynamicSetting language="php" methods="broadcasting()" expressions="none" />

## Using Laravel's notification system

If your user model uses Laravel's `Notifiable` trait, you can pass `toBroadcast()` to the user's `notify()` method. Specify the panel when sending outside a panel request, including from a queue worker:

```php
use App\Models\User;
use Filament\Notifications\Notification;

function notifyOwner(User $user): void
{
    $user->notify(
        Notification::make()
            ->title('Project assigned')
            ->toBroadcast(panel: 'admin'),
    );
}
```

In your own Laravel notification, use `FilamentBroadcastChannel::class` in `via()` and return `getBroadcastMessage()` from `toBroadcast()`:

```php
use App\Models\User;
use Filament\Notifications\FilamentBroadcastChannel;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification as LaravelNotification;

class ProjectAssigned extends LaravelNotification
{
    public function via(User $notifiable): array
    {
        return [FilamentBroadcastChannel::class];
    }

    public function toBroadcast(User $notifiable): BroadcastMessage
    {
        return Notification::make()
            ->title('Project assigned')
            ->getBroadcastMessage(panel: 'admin');
    }
}
```

If you queue your own notification, implement Laravel's `ShouldQueueAfterCommit` so a worker can't send it before the transaction commits.
