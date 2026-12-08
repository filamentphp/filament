<?php

namespace Filament\Laravel\Tests;

use Filament\Laravel\FilamentServiceProvider;
use Inertia\Inertia;
use Inertia\ServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class, FilamentServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        $router->get('/filament-smoke', static fn () => Inertia::render('Smoke', ['ready' => true]));
    }
}
