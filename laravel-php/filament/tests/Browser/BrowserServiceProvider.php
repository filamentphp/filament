<?php

namespace Filament\Tests\Browser;

use Filament\Panel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * Serves the pages of the shared browser tests in `conformance/browser/` to signed-in admins, through `server.php`.
 */
class BrowserServiceProvider extends ServiceProvider
{
    public function boot(Kernel $kernel, Router $router): void
    {
        View::addLocation(__DIR__);
        // The kernel replaces the router's middleware groups with its own, so add it there.
        assert($kernel instanceof HttpKernel);
        $kernel->appendMiddlewareToGroup('web', HandleInertiaRequests::class);
        $router->get('/up', static fn (): string => 'OK');

        Panel::make('admin')
            ->login()
            ->canAccessPanel(static fn (User $user): bool => (bool) $user->getAttribute('is_admin'))
            ->pages([Teams::make()])
            ->register();
    }
}
