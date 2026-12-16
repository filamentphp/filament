<?php

namespace Filament\Auth\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Schema;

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
