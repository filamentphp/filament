<?php

namespace Filament\Auth\Notifications;

use Filament\Localization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

class NoticeOfEmailChangeRequest extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $newEmail,
        public string $blockVerificationUrl,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Keep the address literal when Laravel renders the notification as Markdown.
        $line = Localization::get('filament-panels::auth/notifications/notice-of-email-change-request.lines.0', ['email' => $this->newEmail]);
        $line = strtr(e($line), ['\\' => '&#92;', "\r" => '&#13;', "\n" => '&#10;']);

        return (new MailMessage)
            ->subject(Localization::get('filament-panels::auth/notifications/notice-of-email-change-request.subject'))
            ->line(new HtmlString("<p>{$line}</p>"))
            ->line(Localization::get('filament-panels::auth/notifications/notice-of-email-change-request.lines.1'))
            ->action(Localization::get('filament-panels::auth/notifications/notice-of-email-change-request.action'), $this->blockVerificationUrl);
    }
}
