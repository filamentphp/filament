<?php

namespace Filament\Auth\Notifications;

use Illuminate\Auth\Notifications\ResetPassword as LaravelResetPassword;
use Illuminate\Contracts\Auth\CanResetPassword;

class ResetPassword extends LaravelResetPassword
{
    public function __construct(
        string $token,
        protected string $panel,
    ) {
        parent::__construct($token);
    }

    /** @param CanResetPassword $notifiable */
    protected function resetUrl($notifiable): string
    {
        return route("filament.{$this->panel}.auth.resetPassword", [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);
    }
}
