<?php

namespace Filament\SpatieLaravelMediaLibraryPlugin\Tests;

use Composer\InstalledVersions;
use Filament\FilamentServiceProvider;
use Inertia\ServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class, FilamentServiceProvider::class, MediaLibraryServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        // Resource create and edit actions keep receipts in Filament's table.
        $this->loadMigrationsFrom(InstalledVersions::getInstallPath('filament/laravel') . '/database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php');
        $this->loadMigrationsFrom(__DIR__ . '/database/migrations');
    }
}
