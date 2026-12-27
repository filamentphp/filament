<?php

namespace Filament\Auth\Pages\EmailVerification;

use Filament\Actions\Action;
use Filament\Auth\Pages\AuthPage;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\Components\Text;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;

class EmailVerificationPrompt extends AuthPage
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::auth/pages/email-verification/email-verification-prompt.title');
    }

    public function getHeading(): string
    {
        return filled($this->heading) || $this->hasCustomTitle(self::class)
            ? parent::getHeading()
            : Localization::get('filament-panels::auth/pages/email-verification/email-verification-prompt.heading');
    }

    protected function getDefaultSubheadingSchema(): Schema
    {
        return Schema::center(Text::make(static fn (): string => Localization::get('filament-panels::auth/pages/email-verification/email-verification-prompt.messages.notification_sent')));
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
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/email-verification/email-verification-prompt.actions.resend_notification.label'))
            ->extraAttributes(['class' => 'fi-simple-page-action'])
            ->action($this->resendNotification(...))
            ->successNotificationTitle(static fn (): string => Localization::get('filament-panels::auth/pages/email-verification/email-verification-prompt.notifications.notification_resent.title'));
    }

    public function resendNotification(Request $request): void
    {
        /** @var MustVerifyEmail $user */
        $user = $request->user();
        $this->sendEmailVerificationNotification($user);
    }
}
