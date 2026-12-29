<?php

namespace Filament\Auth\Pages;

use Filament\Actions\Action;
use Filament\Auth\Events\Registered;
use Filament\Auth\UserPersistence;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\Persistence\Operation;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

class Register extends AuthFormPage
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::auth/pages/register.title');
    }

    public function getHeading(): string
    {
        return filled($this->heading) || $this->hasCustomTitle(self::class) ? parent::getHeading() : Localization::get('filament-panels::auth/pages/register.heading');
    }

    public function getSubmitActionLabel(): string
    {
        return $this->hasCustomTitle(self::class) ? $this->getTitle() : Localization::get('filament-panels::auth/pages/register.form.actions.register.label');
    }

    public function loginAction(): Action
    {
        return parent::loginAction()->label(static fn (): string => Localization::get('filament-panels::auth/pages/register.actions.login.label'));
    }

    protected function getDefaultFormComponents(): array
    {
        return [
            $this->getNameFormComponent(),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
        ];
    }

    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->subject($this->getUserModel())
            ->persistence(
                UserPersistence::make()
                    ->authorizeUsing(static fn (Operation $operation): bool => $operation === Operation::Create && Auth::guest())
                    ->mutateDataBeforeCreateUsing(function (#[SensitiveParameter] array $data): array {
                        $this->submittedString($data, 'name');
                        $this->submittedString($data, 'email');
                        $data['password'] = Hash::make($this->getNewPassword($data));

                        return $data;
                    })
                    ->afterCreate(function (Model & Authenticatable $subject): void {
                        // @phpstan-ignore filament.directQuery (Check panel access against the newly persisted account before tenant selection.)
                        abort_unless($this->panel->allowsAccess($subject->refresh()), 403);
                    })
                    ->afterSave($this->completeRegistration(...)),
            );
    }

    protected function completeRegistration(Authenticatable $subject): void
    {
        event(app(Registered::class, ['user' => $subject]));

        if ($this->panel->hasEmailVerification() && $subject instanceof MustVerifyEmail && ! $subject->hasVerifiedEmail()) {
            $this->sendEmailVerificationNotification($subject);
        }

        Auth::login($subject);
    }

    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()
            ->maxLength(255)
            ->unique($this->getUserModel());
    }

    protected function getPasswordFormComponent(): TextInput
    {
        return parent::getPasswordFormComponent()
            ->attribute(app($this->getUserModel())->getAuthPasswordName());
    }
}
