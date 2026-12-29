<?php

namespace Filament\Notifications;

use Filament\AfterCommit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification as BaseNotification;

class BroadcastNotification extends BaseNotification implements ShouldQueue
{
    use Queueable;

    /** @param array<string, mixed> $data */
    public function __construct(
        public array $data,
    ) {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(): array
    {
        AfterCommit::singleTransaction();

        return [FilamentBroadcastChannel::class];
    }

    public function toBroadcast(): BroadcastMessage
    {
        return (new BroadcastMessage($this->data))
            ->onConnection($this->connection)
            ->onQueue($this->queue);
    }
}
