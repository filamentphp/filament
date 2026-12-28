<?php

namespace Filament\Auth\MultiFactor\Pages;

use Filament\Auth\Pages\AuthPage;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\Components\MultiFactorAuthentication;
use Filament\Schemas\Components\Text;

class MultiFactorChallenge extends AuthPage
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::auth/pages/login.multi_factor.title');
    }

    public function getHeading(): string
    {
        return filled($this->heading) || $this->hasCustomTitle(self::class) ? parent::getHeading() : Localization::get('filament-panels::auth/pages/login.multi_factor.heading');
    }

    protected function getDefaultSubheadingSchema(): Schema
    {
        return Schema::center([
            Text::make(static fn (): string => Localization::get('filament-panels::auth/pages/login.multi_factor.subheading')),
            ...($this->panel->getLoginUrl() ? [$this->loginAction()->visible(static fn (): bool => ! request()->user())] : []),
        ]);
    }

    public function configureContent(Schema $schema): Schema
    {
        return $this->content !== [] ? $schema : $schema->components([$this->getCardComponent(MultiFactorAuthentication::make('challenge'))]);
    }
}
