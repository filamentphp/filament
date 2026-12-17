<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\EmailVerification\EmailVerificationPrompt as BaseEmailVerificationPrompt;
use Filament\Schema;
use Filament\Schemas\Components\Center;
use Filament\Schemas\Components\Section;
use Filament\Width;

class EmailVerificationPrompt extends BaseEmailVerificationPrompt
{
    public function getContent(): Schema
    {
        return Schema::make()->components([
            Center::make()
                ->maxWidth(Width::Medium)
                ->schema([
                    $this->getHeaderComponent(),
                    Section::make()->schema([
                        $this->resendNotificationAction(),
                        $this->getStatusComponent(),
                    ]),
                ]),
        ]);
    }
}
