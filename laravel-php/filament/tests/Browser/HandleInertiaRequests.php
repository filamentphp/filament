<?php

namespace Filament\Tests\Browser;

use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';
}
