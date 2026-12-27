<?php

namespace Filament\Auth\Pages\PasswordReset;

use Filament\Auth\Notifications\ResetPassword;
use Filament\Auth\Pages\AuthFormPage;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;

class RequestPasswordReset extends AuthFormPage
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : 'Forgot password?';
    }

    public function getSubmitActionLabel(): string
    {
        return 'Send email';
    }

    protected function getDefaultFormComponents(): array
    {
        return [$this->getEmailFormComponent()];
    }

    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->submitUsing($this->request(...));
    }

    /** @param array<array-key, mixed> $data */
    public function request(array $data): void
    {
        $credentials = ['email' => $this->submittedString($data, 'email')];

        app(Timebox::class)->call(function () use ($credentials): void {
            // A denied request must not replace a reset token issued by another panel.
            $user = Password::getUser($credentials);

            if (! $user instanceof Authenticatable || ! $this->panel->allowsAccess($user)) {
                return;
            }

            Password::sendResetLink($credentials, function (Authenticatable & CanResetPassword $user, string $token): void {
                if ($this->panel->allowsAccess($user)) {
                    Notification::send($user, app(ResetPassword::class, ['token' => $token, 'panel' => $this->panel->getId()]));
                    event(new PasswordResetLinkSent($user));
                }
            });
        }, config()->integer('auth.timebox_duration', 200_000));

        FilamentNotification::make()
            ->title('We have emailed your password reset link.')
            ->body("If your account doesn't exist, you will not receive the email.")
            ->success()
            ->send();
    }

    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()->autofocus();
    }
}
