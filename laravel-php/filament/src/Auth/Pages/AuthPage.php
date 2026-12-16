<?php

namespace Filament\Auth\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\SimpleHeader;

abstract class AuthPage
{
    public function __construct(protected Panel $panel) {}

    abstract public function getTitle(): string;

    public function getHeading(): string
    {
        return $this->getTitle();
    }

    public function getContent(): Schema
    {
        return Schema::make()->components([
            Section::make()->schema([
                $this->getHeaderComponent(),
                $this->getFormContentComponent(),
            ]),
        ]);
    }

    public function getHeaderComponent(): SimpleHeader
    {
        return SimpleHeader::make($this->getHeading())
            ->logo($this->panel->getBrandName())
            ->schema($this->getSubheading());
    }

    public function getSubheading(): Schema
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

    protected function getEmailFormComponent(): TextInput
    {
        return TextInput::make('email')
            ->label('Email address')
            ->email()
            ->autocomplete('email')
            ->required();
    }

    protected function getPasswordFormComponent(): TextInput
    {
        return TextInput::make('password')
            ->password()
            ->revealable()
            ->autocomplete('new-password')
            ->required();
    }

    protected function getPasswordConfirmationFormComponent(): TextInput
    {
        return TextInput::make('password_confirmation')
            ->label('Confirm password')
            ->password()
            ->revealable()
            ->autocomplete('new-password')
            ->required();
    }
}
