<?php

use Filament\Tests\TestCase;

uses(TestCase::class)->group('serial');

beforeEach(function (): void {
    $this->withoutMockingConsoleOutput();
});

it('does not add `$hidden` columns to a generated exporter', function (): void {
    $this->artisan('make:filament-exporter', [
        'model' => 'User',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--generate' => true,
        '--no-interaction' => true,
    ]);

    expect(file_get_contents(app_path('Filament/Exports/UserExporter.php')))
        ->toContain("ExportColumn::make('email')")
        ->not->toContain("'password'")
        ->not->toContain("'app_authentication_secret'")
        ->not->toContain("'app_authentication_recovery_codes'");
});
