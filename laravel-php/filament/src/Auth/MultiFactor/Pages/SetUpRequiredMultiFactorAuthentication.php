<?php

namespace Filament\Auth\MultiFactor\Pages;

use Filament\Auth\Pages\AuthPage;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\Components\MultiFactorAuthentication;
use Filament\Schemas\Components\Text;

class SetUpRequiredMultiFactorAuthentication extends AuthPage
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::auth/multi-factor/pages/set-up-required-multi-factor-authentication.title');
    }

    public function getHeading(): string
    {
        return filled($this->heading) || $this->hasCustomTitle(self::class) ? parent::getHeading() : Localization::get('filament-panels::auth/multi-factor/pages/set-up-required-multi-factor-authentication.heading');
    }

    protected function getDefaultSubheadingSchema(): Schema
    {
        return Schema::center(Text::make(static fn (): string => Localization::get('filament-panels::auth/multi-factor/pages/set-up-required-multi-factor-authentication.subheading')));
    }

    public function configureContent(Schema $schema): Schema
    {
        return $this->content !== [] ? $schema : $schema->components([$this->getCardComponent(MultiFactorAuthentication::make('setup'))]);
    }
}
