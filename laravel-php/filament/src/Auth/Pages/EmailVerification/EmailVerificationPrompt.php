<?php

namespace Filament\Auth\Pages\EmailVerification;

use Filament\Auth\Pages\AuthPage;
use Filament\Schema;

class EmailVerificationPrompt extends AuthPage
{
    public function getTitle(): string
    {
        return 'Verify your email address';
    }

    public function getSubheadingSchema(): Schema
    {
        return Schema::center('Follow the link we sent to your email address to verify your account.');
    }

    public function getSubmitActionLabel(): string
    {
        return 'Resend verification email';
    }

    public function getForm(): Schema
    {
        return Schema::make();
    }
}
