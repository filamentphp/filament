<?php

namespace Filament\Http\Middleware;

use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession as Middleware;

class AuthenticateSession extends Middleware
{
    /**
     * @param  Request  $request
     */
    protected function redirectTo($request): ?string
    {
        return Filament::getLoginUrl();
    }
}
