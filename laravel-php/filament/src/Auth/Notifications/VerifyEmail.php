<?php

namespace Filament\Auth\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail as LaravelVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

class VerifyEmail extends LaravelVerifyEmail
{
    public function __construct(
        protected string $panel,
    ) {}

    /** @param Model&MustVerifyEmail $notifiable */
    protected function verificationUrl($notifiable): string
    {
        return URL::temporarySignedRoute(
            "filament.{$this->panel}.auth.verify",
            now()->addMinutes(config()->integer('auth.verification.expire', 60)),
            ['id' => $notifiable->getKey(), 'hash' => sha1($notifiable->getEmailForVerification())],
        );
    }
}
