<?php

namespace Filament\Http;

use Closure;
use Filament\Auth\MultiFactor\Authentication;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePanel
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $panel = Panel::fromRequest($request);
        $id = $panel->getId();
        $user = $request->user();
        $verification = $request->routeIs("filament.{$id}.auth.verify");
        $prompt = $request->routeIs("filament.{$id}.auth.verifyEmail*");
        $setup = $request->routeIs("filament.{$id}.auth.setup*");
        $visit = ($mode !== 'api') && $request->isMethod('GET') && ! $request->expectsJson();

        if (! $user instanceof Authenticatable) {
            $login = $panel->getLoginUrl();

            if (! $visit || ! $login) {
                abort(401);
            }

            if (! $prompt && ! $setup) {
                $key = $verification ? 'verification' : 'intended';
                $request->session()->put("filament.{$id}.{$key}", '/' . ltrim($request->getRequestUri(), '/\\'));
            }

            return redirect($login);
        }

        abort_unless($panel->allowsAccess($user), 403);

        if ($panel->hasEmailVerification()) {
            if (! $user instanceof MustVerifyEmail) {
                abort(403);
            }

            if (! $verification && ! $prompt && ! $user->hasVerifiedEmail() && $panel->isEmailVerificationRequired()) {
                abort_unless($visit, 403);

                if (! $setup) {
                    $request->session()->put("filament.{$id}.intended", '/' . ltrim($request->getRequestUri(), '/\\'));
                }

                return redirect($panel->authUrl('verifyEmail'));
            }
        }

        if ($mode !== 'api') {
            Inertia::encryptHistory();

            if (! $verification && ! $prompt) {
                $screen = (new Authentication($panel, $request, $user))->requiredScreen();

                if ($setup) {
                    abort_unless($screen === 'setup', 403);
                } elseif ($screen !== null) {
                    abort_unless($visit, 403);
                    $request->session()->put("filament.{$id}.intended", '/' . ltrim($request->getRequestUri(), '/\\'));

                    return redirect($panel->authUrl($screen));
                }
            }
        }

        return $next($request);
    }
}
