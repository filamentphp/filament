<?php

namespace Filament\Auth\Pages\PasswordReset;

use Filament\Auth\Pages\AuthPage;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schema;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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

    public function getProps(Context $context, string $url): array
    {
        return [
            ...parent::getProps($context, $url),
            'submitData' => ['token' => $context->request->string('token')->toString()],
        ];
    }

    public function getForm(): Schema
    {
        return Schema::make()->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
        ]);
    }

    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->submitUsing($this->resetPassword(...));
    }

    /** @param array<array-key, mixed> $data */
    public function resetPassword(array $data, Request $request): void
    {
        $credentials = [
            'token' => $this->submittedString($request->request->all(), 'token'),
            'email' => $this->submittedString($data, 'email'),
            'password' => $this->getNewPassword($data),
        ];

        $result = Password::reset($credentials, function (Model & Authenticatable $user, string $password): void {
            abort_unless($this->panel->allowsAccess($user), 403);

            $user->forceFill([$user->getAuthPasswordName() => Hash::make($password)]);
            $user->setRememberToken(Str::random(60));
            abort_unless($user->save(), 403);
            event(new PasswordReset($user));
        });

        if ($result !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This password reset link is invalid or has expired.']);
        }

        $this->flashStatus('Your password has been reset.');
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
