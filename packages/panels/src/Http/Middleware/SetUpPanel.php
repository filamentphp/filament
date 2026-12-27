<?php

namespace Filament\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Concerns\CanDiscardForeignReferer;
use Illuminate\Http\Request;

class SetUpPanel
{
    use CanDiscardForeignReferer;

    public function handle(Request $request, Closure $next, string $panel): mixed
    {
        // Runs before the panel's own middleware, so this applies whichever
        // `Authenticate` class the panel uses and in whichever order.
        if (! $request->isMethod('GET')) {
            $this->discardForeignReferer($request);
        }

        $panel = Filament::getPanel($panel);

        Filament::setCurrentPanel($panel);
        Filament::setCurrentDomain(null);
        Filament::setCurrentPageConfigurationKey(null);
        Filament::setCurrentResourceConfigurationKey(null);
        Filament::setTenant(null, isQuiet: true);

        Filament::bootCurrentPanel();

        return $next($request);
    }
}
