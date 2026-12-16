<?php

namespace Filament\Auth\Pages;

use Filament\Forms\Components\TextInput;
use Filament\Schema;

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

    protected function getNameFormComponent(): TextInput
    {
        return TextInput::make('name')->autocomplete('name')->required()->autofocus();
    }
}
