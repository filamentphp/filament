<?php

namespace Filament\Auth\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VerifyEmailChange extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $url,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Verify your new email address')
            ->line('Confirm that you want to use this email address for your account.')
            ->action('Verify email address', $this->url)
            ->line('If you did not request this change, no further action is required.');
    }
}
