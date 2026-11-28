<?php

namespace Filament\Notifications\Auth\Concerns;

/**
 * @internal Do not use this trait outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
 */
trait HasIntendedMailRecipient
{
    // `null` retains the delivery behavior of notifications queued before recipient binding was added.
    protected ?string $intendedMailRecipientHash = null;

    protected function captureIntendedMailRecipient(object $notifiable): void
    {
        $this->intendedMailRecipientHash = $this->getMailRecipientHash($notifiable);
    }

    /**
     * @return bool
     */
    public function shouldSend(object $notifiable, string $channel)
    {
        if (($channel !== 'mail') || ($this->intendedMailRecipientHash === null)) {
            return true;
        }

        return hash_equals($this->intendedMailRecipientHash, $this->getMailRecipientHash($notifiable));
    }

    protected function getMailRecipientHash(object $notifiable): string
    {
        $recipients = $notifiable->routeNotificationFor('mail', $this) ?: [];

        if (is_string($recipients)) {
            $recipients = [$recipients];
        }

        $recipients = collect($recipients)
            ->map(static function ($recipient, $email): string {
                if (! is_numeric($email)) {
                    return (string) $email;
                }

                return is_string($recipient) ? $recipient : (string) $recipient->email;
            })
            ->sort()
            ->values()
            ->all();

        return hash('sha256', serialize($recipients));
    }
}
