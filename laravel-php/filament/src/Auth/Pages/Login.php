<?php

namespace Filament\Auth\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schema;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class Login extends AuthPage
{
    public function getTitle(): string
    {
        return 'Sign in';
    }

    public function getSubheadingSchema(): Schema
    {
        return $this->panel->getRegistrationUrl() === null
            ? Schema::make()
            : Schema::center(['Or', $this->registerAction()]);
    }

    public function registerAction(): Action
    {
        return Action::make('register')
            ->label('sign up for an account')
            ->link()
            ->url($this->panel->getRegistrationUrl());
    }

    public function getForm(): Schema
    {
        return Schema::make()->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getRememberFormComponent(),
        ]);
    }

    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->submitUsing($this->authenticate(...));
    }

    /** @param array<array-key, mixed> $data */
    public function authenticate(array $data): void
    {
        $credentials = Validator::make($data, ['email' => ['required', 'string', 'email'], 'password' => ['required', 'string']])->validate();

        /** @var SessionGuard $guard */
        $guard = Auth::guard();

        if (! $guard->attemptWhen($credentials, $this->panel->allowsAccess(...), (bool) ($data['remember'] ?? false))) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }
    }

    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()->autofocus();
    }

    protected function getPasswordFormComponent(): TextInput
    {
        $password = parent::getPasswordFormComponent()->autocomplete('current-password');

        if ($url = $this->panel->getRequestPasswordResetUrl()) {
            $password->hintAction(Action::make('requestPasswordReset')->label('Forgot password?')->link()->url($url));
        }

        return $password;
    }

    protected function getRememberFormComponent(): Checkbox
    {
        return Checkbox::make('remember')->label('Remember me');
    }
}
