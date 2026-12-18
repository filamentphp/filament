<?php

namespace Filament\Auth\Notifications;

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
        $email = strtr(e($this->newEmail), ['\\' => '&#92;', "\r" => '&#13;', "\n" => '&#10;']);

        return (new MailMessage)
            ->subject('Your email address is being changed')
            ->line(new HtmlString("<p>We received a request to change your email address to {$email}.</p>"))
            ->line('If you did not request this change, block it before the new address is verified and contact us immediately.')
            ->action('Block email change', $this->blockVerificationUrl);
    }
}
