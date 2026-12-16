<?php

namespace Filament\Auth\Pages\EmailVerification;

use Filament\Auth\Pages\AuthPage;
use Filament\Forms\Components\Form;
use Filament\Schema;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;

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

    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->submitUsing($this->resendNotification(...));
    }

    public function resendNotification(Request $request): void
    {
        /** @var MustVerifyEmail $user */
        $user = $request->user();
        $this->sendEmailVerificationNotification($user);
        $this->flashStatus('A new verification link has been sent.');
    }
}
