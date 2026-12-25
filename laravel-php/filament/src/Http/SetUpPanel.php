<?php

namespace Filament\Http;

use Closure;
use Filament\Panel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** @internal Boots the plugins of the panel that handles the request. */
class SetUpPanel
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        Panel::fromRequest($request)->bootPlugins();

        return $next($request);
    }
}
