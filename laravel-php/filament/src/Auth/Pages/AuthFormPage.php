<?php

namespace Filament\Auth\Pages;

use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schema;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

abstract class AuthFormPage extends AuthPage
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([$this->getCardComponent($this->getFormContentComponent())]);
    }

    public function getFormContentComponent(): Form
    {
        return Form::make('form')
            ->submitDirectly()
            ->schema($this->getForm())
            ->submitActionLabel($this->getSubmitActionLabel());
    }

    public function getSubmitActionLabel(): string
    {
        return $this->getTitle();
    }

    abstract public function getForm(): Schema;

    /** @param array<array-key, mixed> $data */
    protected function submittedString(array $data, string $name): string
    {
        // A replacement schema can omit or transform fields the default operation needs.
        if (! is_string($data[$name] ?? null) || blank($data[$name])) {
            throw ValidationException::withMessages([$name => "The {$name} field is required."]);
        }

        return $data[$name];
    }

    /** @param array<array-key, mixed> $data */
    protected function getNewPassword(array $data): string
    {
        $password = $this->submittedString($data, 'password');

        // The broker and hasher need the same plain text the user confirmed before field transformations.
        if ($password !== request()->post('password')) {
            throw ValidationException::withMessages(['password' => 'The password must be submitted unchanged.']);
        }

        return $password;
    }

    protected function getEmailFormComponent(): TextInput
    {
        return TextInput::make('email')
            ->label('Email address')
            ->email()
            ->autocomplete('email')
            ->required();
    }

    protected function getPasswordInput(string $name = 'password'): TextInput
    {
        return TextInput::make($name)
            ->password()
            ->revealable($this->panel->arePasswordsRevealable(...))
            ->autocomplete('new-password')
            ->required();
    }

    protected function getPasswordFormComponent(): TextInput
    {
        return $this->getPasswordInput()
            ->rule(static fn (): Password => Password::default())
            ->confirmed();
    }

    protected function getPasswordConfirmationFormComponent(): TextInput
    {
        return $this->getPasswordInput('password_confirmation')
            ->label('Confirm password')
            ->submitted(false);
    }
}
