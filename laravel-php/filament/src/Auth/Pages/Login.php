<?php

namespace Filament\Auth\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schema;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class Login extends AuthFormPage
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : 'Sign in';
    }

    protected function getDefaultSubheadingSchema(): Schema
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

    protected function getDefaultFormComponents(): array
    {
        return [
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getRememberFormComponent(),
        ];
    }

    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->submitUsing($this->authenticate(...));
    }

    /** @param array<array-key, mixed> $data */
    public function authenticate(array $data): void
    {
        $credentials = $this->getCredentialsFromFormData($data);

        /** @var SessionGuard $guard */
        $guard = Auth::guard();

        if (! $guard->attemptWhen($credentials, $this->panel->allowsAccess(...), (bool) ($data['remember'] ?? false))) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(array $data): array
    {
        return [
            'email' => $this->submittedString($data, 'email'),
            'password' => $this->submittedString($data, 'password'),
        ];
    }

    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()->autofocus();
    }

    protected function getPasswordFormComponent(): TextInput
    {
        $password = $this->getPasswordInput()->autocomplete('current-password');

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
