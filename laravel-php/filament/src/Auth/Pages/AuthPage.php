<?php

namespace Filament\Auth\Pages;

use Filament\Actions\Action;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Context;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Center;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\SimpleHeader;
use Filament\Schemas\Components\Text;
use Filament\SimplePage;
use Filament\Width;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Notification;

abstract class AuthPage extends SimplePage
{
    public function __construct(protected Panel $panel)
    {
        parent::__construct();
    }

    protected function getCardSchema(Component $body): Schema
    {
        return Schema::make()->components([
            Center::make()
                ->maxWidth(Width::Medium)
                ->schema([
                    Section::make()
                        ->extraAttributes(['class' => 'fi-simple-page-card'])
                        ->schema([
                            $this->getHeaderComponent(),
                            $body,
                            $this->getStatusComponent(),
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

    protected function sendEmailVerificationNotification(MustVerifyEmail $user): void
    {
        Notification::send($user, app(VerifyEmail::class, ['panel' => $this->panel->getId()]));
    }

    protected function flashStatus(string $message): void
    {
        session()->flash("filament.{$this->panel->getId()}.status", $message);
    }

    public function getStatusComponent(): Text
    {
        $status = fn (Context $context): mixed => $context->request->session()->get("filament.{$this->panel->getId()}.status");

        return Text::make($status)
            ->visible(static fn (Context $context): bool => filled($status($context)))
            ->extraAttributes(['role' => 'status']);
    }
}
