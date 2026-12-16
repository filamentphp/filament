<?php

namespace Filament\Auth\Pages\PasswordReset;

use Filament\Auth\Pages\AuthPage;
use Filament\Context;
use Filament\Forms\Components\TextInput;
use Filament\Schema;

class ResetPassword extends AuthPage
{
    public function getTitle(): string
    {
        return 'Reset your password';
    }

    public function getSubmitActionLabel(): string
    {
        return 'Reset password';
    }

    public function getForm(): Schema
    {
        return Schema::make()->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
        ]);
    }

    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()
            ->default(static fn (Context $context): string => $context->request->string('email')->toString())
            ->readOnly(static fn (Context $context): bool => $context->request->filled('email'))
            ->autofocus(static fn (Context $context): bool => ! $context->request->filled('email'));
    }

    protected function getPasswordFormComponent(): TextInput
    {
        return parent::getPasswordFormComponent()
            ->autofocus(static fn (Context $context): bool => $context->request->filled('email'));
    }
}
