<?php

namespace Filament\Http\Middleware;

use Filament\Facades\Filament;
use Filament\Http\Middleware\Concerns\CanDiscardForeignReferer;
use Illuminate\Session\Middleware\AuthenticateSession as Middleware;

class AuthenticateSession extends Middleware
{
    use CanDiscardForeignReferer;

    protected function logout($request)
    {
        $this->discardForeignReferer($request);

        parent::logout($request);
    }

    protected function redirectTo($request): ?string
    {
        return Filament::getLoginUrl();
    }
}
