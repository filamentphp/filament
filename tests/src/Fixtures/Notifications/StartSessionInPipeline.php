<?php

namespace Filament\Tests\Fixtures\Notifications;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Pipeline;
use Illuminate\Session\Middleware\StartSession;

class StartSessionInPipeline
{
    public function handle(Request $request, Closure $next): mixed
    {
        return (new Pipeline(app()))
            ->send($request)
            ->through([StartSession::class])
            ->then(static fn (Request $request): mixed => $next($request));
    }
}
