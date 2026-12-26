<?php

namespace Filament\Tests;

use Filament\FilamentServiceProvider;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\ServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use PHPUnit\Framework\Assert;

abstract class TestCase extends OrchestraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Consumes the popups queued for the next panel page, so each assertion sees only its own request's.
        TestResponse::macro('assertNotified', function (string $title, string $status): TestResponse {
            /** @var list<array<string, mixed>> $notifications */
            $notifications = session()->pull('filament.notifications', []);
            Assert::assertSame([[$title, $status]], array_map(static fn (array $notification): array => [$notification['title'] ?? null, $notification['status'] ?? null], $notifications));

            return $this;
        });
    }

    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class, FilamentServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        $router->get('/filament-smoke', static fn () => Inertia::render('Smoke', ['ready' => true]));
    }
}
