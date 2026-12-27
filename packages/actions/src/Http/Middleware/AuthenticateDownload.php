<?php

namespace Filament\Actions\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
class AuthenticateDownload implements AuthenticatesRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $guardName = (
            $request->hasValidSignature(absolute: false)
                ? $request->query('authGuard')
                : null
        ) ?? auth()->getDefaultDriver();

        $guard = auth()->guard($guardName);

        abort_unless($guard->check(), 401);

        if (! $guard instanceof StatefulGuard) {
            return $next($request);
        }

        // These routes are registered outside of any panel, so the panel's `AuthenticateSession`
        // middleware does not run for them. Run Laravel's, which logs out sessions authenticated
        // before the user's password changed. It checks the default guard, so use the selected one.
        $previousDefaultGuardName = auth()->getDefaultDriver();
        $previousUserResolver = auth()->userResolver();
        auth()->shouldUse($guardName);

        try {
            // The download responds with `401` instead of redirecting, so no redirect URL is needed.
            return (new class(auth()) extends AuthenticateSession
            {
                /**
                 * @param  Request  $request
                 */
                protected function redirectTo($request): ?string
                {
                    return null;
                }
            })->handle($request, $next);
        } catch (AuthenticationException) {
            abort(401);
        } finally {
            auth()->setDefaultDriver($previousDefaultGuardName);
            auth()->resolveUsersUsing($previousUserResolver);
        }
    }
}
