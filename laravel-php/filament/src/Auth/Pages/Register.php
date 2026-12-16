<?php

namespace Filament\Auth\Pages;

use Filament\Auth\Events\Registered;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class Register extends AuthPage
{
    public function getTitle(): string
    {
        return 'Sign up';
    }

    public function getForm(): Schema
    {
        return Schema::make()->components([
            $this->getNameFormComponent(),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
        ]);
    }

    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->submitUsing($this->register(...));
    }

    /** @param array<array-key, mixed> $data */
    public function register(array $data): void
    {
        $provider = config()->string('auth.guards.' . Auth::getDefaultDriver() . '.provider');
        /** @var class-string<Model&Authenticatable> $model */
        $model = config()->string("auth.providers.{$provider}.model");
        /** @var array{name: string, email: string, password: string} $data */
        $data = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique($model)],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ])->validate();

        $user = app($model);

        try {
            $user->getConnection()->transaction(function () use ($user, $data): void {
                $user->forceFill([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    $user->getAuthPasswordName() => Hash::make($data['password']),
                ]);
                abort_unless($user->save(), 403);
                abort_unless($this->panel->allowsAccess($user->refresh()), 403);
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Another registration may have claimed the email since validation.
            Validator::make($data, ['email' => [Rule::unique($model)]])->validate();

            throw $exception;
        }

        event(app(Registered::class, ['user' => $user]));

        if ($this->panel->hasEmailVerification() && $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            $this->sendEmailVerificationNotification($user);
        }

        Auth::login($user);
    }

    protected function getNameFormComponent(): TextInput
    {
        return TextInput::make('name')->autocomplete('name')->required()->autofocus();
    }
}
