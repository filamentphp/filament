<?php

namespace Filament\Auth\Pages;

use Filament\Actions\Action;
use Filament\Auth\MultiFactor\Authentication;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\Components\Text;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class Login extends AuthFormPage
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::auth/pages/login.title');
    }

    public function getHeading(): string
    {
        return filled($this->heading) || $this->hasCustomTitle(self::class) ? parent::getHeading() : Localization::get('filament-panels::auth/pages/login.heading');
    }

    public function getSubmitActionLabel(): string
    {
        return $this->hasCustomTitle(self::class) ? $this->getTitle() : Localization::get('filament-panels::auth/pages/login.form.actions.authenticate.label');
    }

    protected function getDefaultSubheadingSchema(): Schema
    {
        return $this->panel->getRegistrationUrl() === null
            ? Schema::make()
            : Schema::center([Text::make(static fn (): string => Localization::get('filament-panels::auth/pages/login.actions.register.before')), $this->registerAction()]);
    }

    public function registerAction(): Action
    {
        return Action::make('register')
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/login.actions.register.label'))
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

        $remember = (bool) ($data['remember'] ?? false);
        $check = function (Authenticatable $user) use ($guard, $credentials, $remember): bool {
            if (! $this->panel->allowsAccess($user)) {
                return false;
            }

            $authentication = new Authentication($this->panel, request(), $user);

            try {
                $screen = $authentication->requiredScreen();
            } catch (AuthorizationException) {
                return false;
            }

            if ($screen === 'challenge') {
                // `attemptWhen()` normally rehashes after this callback, but the challenge defers login.
                if (config('hashing.rehash_on_login', true)) {
                    $guard->getProvider()->rehashPasswordIfRequired($user, $credentials);
                }

                $authentication->startChallenge($remember);

                throw new HttpResponseException(redirect($this->panel->authUrl('challenge')));
            }

            return true;
        };

        if (! $guard->attemptWhen($credentials, $check, $remember)) {
            throw ValidationException::withMessages(['email' => Localization::get('filament-panels::auth/pages/login.messages.failed')]);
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
        return parent::getEmailFormComponent()
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/login.form.email.label'))
            ->autofocus();
    }

    protected function getPasswordFormComponent(): TextInput
    {
        $password = $this->getPasswordInput()
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/login.form.password.label'))
            ->autocomplete('current-password');

        if ($url = $this->panel->getRequestPasswordResetUrl()) {
            $password->hintAction(Action::make('requestPasswordReset')
                ->label(static fn (): string => Localization::get('filament-panels::auth/pages/login.actions.request_password_reset.label'))
                ->link()
                ->url($url));
        }

        return $password;
    }

    protected function getRememberFormComponent(): Checkbox
    {
        return Checkbox::make('remember')->label(static fn (): string => Localization::get('filament-panels::auth/pages/login.form.remember.label'));
    }
}
