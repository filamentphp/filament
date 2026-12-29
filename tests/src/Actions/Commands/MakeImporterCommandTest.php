<?php

use Filament\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

it('limits text columns to the length of their database columns in a generated importer', function (): void {
    // Laravel migrations do not set the length of string columns on SQLite. SQL Server reports `nchar` and `nvarchar` lengths in bytes.
    // PostgreSQL has no `nvarchar` type.
    $nvarchar = (DB::getDriverName() === 'pgsql') ? 'varchar' : 'nvarchar';

    DB::statement("create table generator_items (id integer primary key, code {$nvarchar}(20) not null, country nchar(2) not null, reference varchar(30) not null)");

    try {
        $this->artisan('make:filament-importer', [
            'model' => 'GeneratorItem',
            '--model-namespace' => 'Filament\Tests\Fixtures\Models',
            '--generate' => true,
            '--no-interaction' => true,
        ]);

        expect(preg_replace('/\s+/', '', file_get_contents(app_path('Filament/Imports/GeneratorItemImporter.php'))))
            ->toContain("ImportColumn::make('code')->requiredMapping()->rules(['required','max:20']),")
            ->toContain("ImportColumn::make('country')->requiredMapping()->rules(['required','max:2']),")
            ->toContain("ImportColumn::make('reference')->requiredMapping()->rules(['required','max:30']),");
    } finally {
        Schema::dropIfExists('generator_items');
    }
});
