<?php

namespace Filament\Http;

use Closure;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IdentifyTenant
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof Authenticatable) {
            abort(401);
        }

        $panel = Panel::fromRequest($request);
        $tenant = $panel->identifyTenant($request);

        if ($tenant === null) {
            abort_unless($panel->getTenantRegistrationPage()?->canView() ?? false, 404);

            return redirect($panel->getTenantRegistrationUrl() ?? abort(404));
        }

        if ($request->route('filamentPage') !== null || $request->route('filamentSchema') !== null) {
            $request->attributes->set('filament.pageUrl', PageContinuation::url($request, $tenant));
        }

        $request->attributes->set('filament.tenant', $tenant);
        $request->route()?->setParameter('tenant', $tenant);

        try {
            return $next($request);
        } finally {
            $request->attributes->remove('filament.tenant');
        }
    }
}
