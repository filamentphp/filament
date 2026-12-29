<?php

namespace Filament\Notifications;

use Filament\AfterCommit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification as BaseNotification;

class DatabaseNotification extends BaseNotification implements ShouldQueue
{
    use Queueable;

    private bool $isEventDispatched = false;

    /** @param array{scope: string, ...} $data */
    public function __construct(
        private readonly array $data,
    ) {}

    /** @return list<string> */
    public function via(): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(): array
    {
        return $this->data;
    }

    /** @internal */
    public function dispatchEvent(): static
    {
        AfterCommit::singleTransaction();
        $this->isEventDispatched = true;

        return $this->afterCommit();
    }

    /** @internal */
    public function afterSending(Model $notifiable, string $channel, Model $response): void
    {
        if ($this->isEventDispatched && $notifiable instanceof Authenticatable) {
            FilamentBroadcastChannel::publish($notifiable, $this->data['scope'], $response);
        }
    }
}
