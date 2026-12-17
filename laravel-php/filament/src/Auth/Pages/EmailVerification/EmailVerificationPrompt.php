<?php

namespace Filament\Auth\Pages\EmailVerification;

use Filament\Actions\Action;
use Filament\Auth\Pages\AuthPage;
use Filament\Schema;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;

class EmailVerificationPrompt extends AuthPage
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : 'Verify your email address';
    }

    protected function getDefaultSubheadingSchema(): Schema
    {
        return Schema::center('Follow the link we sent to your email address to verify your account.');
    }

    public function configureContent(Schema $schema): Schema
    {
        if ($this->content !== []) {
            return $schema;
        }

        return $schema->components([$this->getCardComponent($this->resendNotificationAction())]);
    }

    public function resendNotificationAction(): Action
    {
        return Action::make('resend')
            ->label('Resend verification email')
            ->extraAttributes(['class' => 'fi-simple-page-action'])
            ->action($this->resendNotification(...))
            ->successNotificationTitle('A new verification link has been sent.');
    }

    public function resendNotification(Request $request): void
    {
        /** @var MustVerifyEmail $user */
        $user = $request->user();
        $this->sendEmailVerificationNotification($user);
    }
}
