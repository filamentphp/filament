<?php

declare(strict_types=1);

namespace Filament\Http\Middleware\Concerns;

use Illuminate\Http\Request;

trait CanDiscardForeignReferer
{
    /**
     * When an unauthenticated request is not a `GET` request, Laravel stores its `Referer`
     * as the URL to redirect to after login. Panel middleware can run before CSRF
     * verification, so only a `Referer` from the host of the request is kept.
     */
    protected function discardForeignReferer(Request $request): void
    {
        $referer = $request->headers->get('referer');

        if (blank($referer)) {
            return;
        }

        if (parse_url($referer, PHP_URL_HOST) === $request->getHost()) {
            return;
        }

        $request->headers->remove('referer');
    }
}
