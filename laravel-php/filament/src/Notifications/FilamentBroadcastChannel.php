<?php

namespace Filament\Notifications;

use Filament\AfterCommit;
use Filament\Realtime;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use LogicException;

class FilamentBroadcastChannel
{
    public function send(Model & Authenticatable $notifiable, BaseNotification $notification): void
    {
        if (
            ! method_exists($notification, 'toBroadcast') ||
            ! ($message = $notification->toBroadcast($notifiable)) instanceof BroadcastMessage ||
            ($message->data['format'] ?? null) !== 'filament' ||
            ! is_string($message->data['scope'] ?? null) ||
            ! is_array($message->data['content'] ?? null) ||
            ! isset($message->data['content']['title'])
        ) {
            throw new LogicException('Return a Filament broadcast message from `toBroadcast()`.');
        }

        self::publish($notifiable, $message->data['scope'], popup: array_filter($message->data['content'], is_string(...), ARRAY_FILTER_USE_KEY));
    }

    /**
     * @internal
     *
     * @param  array<string, mixed> | null  $popup
     */
    public static function publish(Model & Authenticatable $user, string $scope, ?Model $stored = null, ?array $popup = null): void
    {
        $channel = self::channel(DatabaseNotifications::tokenFor($scope, $user));

        AfterCommit::run($stored ?? $scope, static function () use ($channel, $popup): void {
            rescue(static function () use ($channel, $popup): void {
                $payload = [];

                if ($popup !== null) {
                    $id = (string) Str::uuid();
                    Cache::put("{$channel}:{$id}", $popup + ['id' => $id], 60);
                    $payload['popup'] = $id;
                }

                app(Broadcaster::class)->broadcast([$channel], 'filament.subject.changed', $payload);
            });
        });
    }

    /** @internal */
    public static function channel(string $token): string
    {
        return 'private-filament.notifications.' . $token;
    }

    /**
     * @internal
     *
     * @param  array{channel: string, scope: string}  $subscription
     * @param  array<string, mixed>  $arguments
     */
    public static function handle(array $subscription, string $method, array $arguments): mixed
    {
        abort_unless(($arguments['scope'] ?? null) === $subscription['scope'], 404);
        $channel = $subscription['channel'];

        if ($method === 'filament:authorizeRealtime') {
            return app(Realtime::class)->authorize($channel, $arguments['socketId'] ?? null);
        }

        $id = $arguments['id'] ?? null;

        if ($method !== 'getBroadcastNotification' || ! is_string($id) || ! Str::isUuid($id)) {
            abort(404);
        }

        // Each open tab may read the same popup until it expires.
        return Cache::get("{$channel}:{$id}");
    }
}
