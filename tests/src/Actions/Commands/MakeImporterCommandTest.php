<?php

use Filament\Tests\TestCase;

uses(TestCase::class)->group('serial');

beforeEach(function (): void {
    $this->withoutMockingConsoleOutput();
});

it('does not add `$hidden` columns other than a password to a generated importer', function (): void {
    $this->artisan('make:filament-importer', [
        'model' => 'User',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--generate' => true,
        '--no-interaction' => true,
    ]);

    expect(file_get_contents(app_path('Filament/Imports/UserImporter.php')))
        ->toContain("ImportColumn::make('email')")
        ->toContain("ImportColumn::make('password')")
        ->not->toContain("'app_authentication_secret'")
        ->not->toContain("'app_authentication_recovery_codes'");
});
