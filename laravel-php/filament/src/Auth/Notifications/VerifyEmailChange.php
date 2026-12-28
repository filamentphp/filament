<?php

namespace Filament\Auth\Notifications;

use Filament\Localization;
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
            ->subject(Localization::get('filament-panels::auth/notifications/verify-email-change.subject'))
            ->line(Localization::get('filament-panels::auth/notifications/verify-email-change.lines.0'))
            ->action(Localization::get('filament-panels::auth/notifications/verify-email-change.action'), $this->url)
            ->line(Localization::get('filament-panels::auth/notifications/verify-email-change.lines.1'));
    }
}
