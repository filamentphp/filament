<?php

namespace Filament\Http;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireApiUser
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // Laravel may prioritize `auth` ahead of the middleware that resolves the API user.
        abort_unless($request->user() instanceof Authenticatable, 401);

        return $next($request);
    }
}
