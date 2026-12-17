<?php

namespace Filament\Auth\Pages;

use Filament\Auth\Events\Registered;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class Register extends AuthFormPage
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : 'Sign up';
    }

    protected function getDefaultFormComponents(): array
    {
        return [
            $this->getNameFormComponent(),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
        ];
    }

    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->submitUsing($this->register(...));
    }

    /** @param array<array-key, mixed> $data */
    public function register(array $data): void
    {
        $user = app($this->getUserModel());
        $name = $this->submittedString($data, 'name');
        $email = $this->submittedString($data, 'email');
        $password = $this->getNewPassword($data);

        try {
            $user->getConnection()->transaction(function () use ($user, $name, $email, $password): void {
                $user->forceFill([
                    'name' => $name,
                    'email' => $email,
                    $user->getAuthPasswordName() => Hash::make($password),
                ]);
                abort_unless($user->save(), 403);
                abort_unless($this->panel->allowsAccess($user->refresh()), 403);
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Another registration may have claimed the email since validation.
            if ($user->newQueryWithoutScopes()->where('email', $email)->exists()) {
                throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
            }

            throw $exception;
        }

        event(app(Registered::class, ['user' => $user]));

        if ($this->panel->hasEmailVerification() && $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            $this->sendEmailVerificationNotification($user);
        }

        Auth::login($user);
    }

    /** @return class-string<Model&Authenticatable> */
    protected function getUserModel(): string
    {
        $provider = config()->string('auth.guards.' . Auth::getDefaultDriver() . '.provider');
        /** @var class-string<Model&Authenticatable> $model */
        $model = config()->string("auth.providers.{$provider}.model");

        return $model;
    }

    protected function getNameFormComponent(): TextInput
    {
        return TextInput::make('name')->autocomplete('name')->required()->maxLength(255)->autofocus();
    }

    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()
            ->maxLength(255)
            ->unique($this->getUserModel());
    }
}
