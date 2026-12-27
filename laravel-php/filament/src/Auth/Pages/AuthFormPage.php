<?php

namespace Filament\Auth\Pages;

use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

abstract class AuthFormPage extends AuthPage
{
    protected ?Schema $form = null;

    public function configureContent(Schema $schema): Schema
    {
        if ($this->content !== []) {
            return $schema;
        }

        return $schema->components([$this->getCardComponent($this->getFormContentComponent())]);
    }

    public function getFormContentComponent(): Form
    {
        return Form::make('form')
            ->submitDirectly()
            ->schema($this->getForm())
            ->submitActionLabel($this->getSubmitActionLabel(...));
    }

    public function getSubmitActionLabel(): string
    {
        return $this->getTitle();
    }

    /** @param list<Component | string | Htmlable> | Schema | null $components */
    public function form(array | Schema | null $components): static
    {
        $this->form = $components === null ? null : Schema::from($components);

        return $this;
    }

    public function getForm(): Schema
    {
        return $this->configureForm($this->form === null
            ? Schema::make()->components($this->getDefaultFormComponents())
            : Schema::forConfiguration($this->form));
    }

    public function configureForm(Schema $schema): Schema
    {
        return $schema;
    }

    /** @return list<Component> */
    abstract protected function getDefaultFormComponents(): array;

    /** @param array<array-key, mixed> $data */
    protected function submittedString(array $data, string $name): string
    {
        // A replacement schema can omit or transform fields the default operation needs.
        if (! is_string($data[$name] ?? null) || blank($data[$name])) {
            $attribute = match ($name) {
                'name' => Localization::get('filament-panels::auth/validation.attributes.name'),
                'email' => Localization::get('filament-panels::auth/validation.attributes.email'),
                'password' => Localization::get('filament-panels::auth/validation.attributes.password'),
                'token' => Localization::get('filament-panels::auth/validation.attributes.token'),
                default => $name,
            };

            throw ValidationException::withMessages([$name => __('validation.required', ['attribute' => $attribute])]);
        }

        return $data[$name];
    }

    /** @param array<array-key, mixed> $data */
    protected function getNewPassword(array $data): string
    {
        $password = $this->submittedString($data, 'password');

        // The broker and hasher need the same plain text the user confirmed before field transformations.
        if ($password !== request()->post('password')) {
            throw ValidationException::withMessages(['password' => Localization::get('filament-panels::auth/validation.password_unchanged')]);
        }

        return $password;
    }

    /** @return class-string<Model&Authenticatable> */
    protected function getUserModel(): string
    {
        $provider = config()->string('auth.guards.' . Auth::getDefaultDriver() . '.provider');
        /** @var class-string<Model&Authenticatable> $model */
        $model = config()->string("auth.providers.{$provider}.model");

        return $model;
    }

    protected function getNameFormComponent(): TextInput
    {
        return TextInput::make('name')
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/register.form.name.label'))
            ->autocomplete('name')
            ->required()
            ->maxLength(255)
            ->autofocus();
    }

    protected function getEmailFormComponent(): TextInput
    {
        return TextInput::make('email')
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/register.form.email.label'))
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
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/register.form.password.label'))
            ->rule(static fn (): Password => Password::default())
            ->confirmed();
    }

    protected function getPasswordConfirmationFormComponent(): TextInput
    {
        return $this->getPasswordInput('password_confirmation')
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/register.form.password_confirmation.label'))
            ->submitted(false);
    }
}
