<?php

namespace Filament\Auth\Pages\PasswordReset;

use Filament\Auth\Pages\AuthFormPage;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\Notifications\Notification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ResetPassword extends AuthFormPage
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::auth/pages/password-reset/reset-password.title');
    }

    public function getHeading(): string
    {
        return filled($this->heading) || $this->hasCustomTitle(self::class)
            ? parent::getHeading()
            : Localization::get('filament-panels::auth/pages/password-reset/reset-password.heading');
    }

    public function getSubmitActionLabel(): string
    {
        return Localization::get('filament-panels::auth/pages/password-reset/reset-password.form.actions.reset.label');
    }

    protected function getDefaultFormComponents(): array
    {
        return [
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            Hidden::make('token')
                ->label(static fn (): string => Localization::get('filament-panels::auth/pages/password-reset/reset-password.form.token.label'))
                ->default(static fn (Context $context): ?string => $context->request->isMethod('GET') ? $context->request->string('token')->toString() : null)
                ->required(),
        ];
    }

    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->submitUsing($this->resetPassword(...));
    }

    /** @param array<array-key, mixed> $data */
    public function resetPassword(array $data): void
    {
        $credentials = [
            'token' => $this->submittedString($data, 'token'),
            'email' => $this->submittedString($data, 'email'),
            'password' => $this->getNewPassword($data),
        ];

        $result = Password::reset($credentials, function (Model & Authenticatable $user, string $password): void {
            abort_unless($this->panel->allowsAccess($user), 403);

            $user->forceFill([$user->getAuthPasswordName() => Hash::make($password)]);
            $user->setRememberToken(Str::random(60));
            abort_unless($user->save(), 403);
            event(new PasswordReset($user));
        });

        if ($result !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => Localization::get('filament-panels::auth/pages/password-reset/reset-password.messages.invalid')]);
        }

        Notification::make()->title(Localization::get('filament-panels::auth/pages/password-reset/reset-password.notifications.reset.title'))->success()->send();
    }

    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/password-reset/reset-password.form.email.label'))
            ->default(static fn (Context $context): string => $context->request->string('email')->toString())
            ->readOnly(static fn (Context $context): bool => $context->request->filled('email'))
            ->autofocus(static fn (Context $context): bool => ! $context->request->filled('email'));
    }

    protected function getPasswordFormComponent(): TextInput
    {
        return parent::getPasswordFormComponent()
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/password-reset/reset-password.form.password.label'))
            ->autofocus(static fn (Context $context): bool => $context->request->filled('email'));
    }

    protected function getPasswordConfirmationFormComponent(): TextInput
    {
        return parent::getPasswordConfirmationFormComponent()
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/password-reset/reset-password.form.password_confirmation.label'));
    }
}
