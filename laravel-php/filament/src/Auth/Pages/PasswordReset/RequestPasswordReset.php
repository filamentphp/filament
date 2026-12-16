<?php

namespace Filament\Auth\Pages\PasswordReset;

use Filament\Auth\Pages\AuthPage;
use Filament\Forms\Components\TextInput;
use Filament\Schema;

class RequestPasswordReset extends AuthPage
{
    public function getTitle(): string
    {
        return 'Forgot password?';
    }

    public function getSubmitActionLabel(): string
    {
        return 'Send email';
    }

    public function getForm(): Schema
    {
        return Schema::make()->components([$this->getEmailFormComponent()]);
    }

    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()->autofocus();
    }
}
