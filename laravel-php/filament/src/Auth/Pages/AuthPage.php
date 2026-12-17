<?php

namespace Filament\Auth\Pages;

use Filament\Actions\Action;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Center;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\SimpleHeader;
use Filament\SimplePage;
use Filament\Width;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

abstract class AuthPage extends SimplePage
{
    public function __construct(protected Panel $panel)
    {
        parent::__construct();

        $this->submitFormDirectly();
    }

    public function getContent(): Schema
    {
        return Schema::make()->components([
            Center::make()
                ->maxWidth(Width::Medium)
                ->schema([
                    Section::make()->schema([
                        $this->getHeaderComponent(),
                        $this->getFormContentComponent(),
                    ]),
                ]),
        ]);
    }

    public function getHeaderComponent(): SimpleHeader
    {
        return SimpleHeader::make($this->getHeading())
            ->logo($this->panel->getBrandName())
            ->schema($this->getSubheadingSchema());
    }

    public function getSubheadingSchema(): Schema
    {
        return Schema::center($this->loginAction());
    }

    public function loginAction(): Action
    {
        return Action::make('login')
            ->label('Back to login')
            ->link()
            ->url($this->panel->getLoginUrl());
    }

    public function getFormContentComponent(): Form
    {
        return Form::make('form')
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

    protected function sendEmailVerificationNotification(MustVerifyEmail $user): void
    {
        Notification::send($user, app(VerifyEmail::class, ['panel' => $this->panel->getId()]));
    }

    protected function flashStatus(string $message): void
    {
        session()->flash("filament.{$this->panel->getId()}.status", $message);
    }

    public function getProps(Context $context, string $url): array
    {
        $status = $context->request->session()->get("filament.{$this->panel->getId()}.status");

        return [
            ...parent::getProps($context, $url),
            ...is_string($status) ? ['status' => $status] : [],
        ];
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
