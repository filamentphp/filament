<?php

use Filament\Forms\Commands\FileGenerators\FormSchemaClassGenerator;
use Filament\Tests\Fixtures\Models\GeneratorItem;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\PostWithHiddenLocation;
use Filament\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use function PHPUnit\Framework\assertFileExists;

uses(TestCase::class)->group('serial');

beforeEach(function (): void {
    $this->withoutMockingConsoleOutput();
});

it('reports binary columns that cannot be generated as schema components', function (): void {
    $generator = app(FormSchemaClassGenerator::class, [
        'fqn' => 'App\\Filament\\Schemas\\PostForm',
        'modelFqn' => Post::class,
    ]);

    expect($generator->generate())
        ->not->toContain("'location'");

    expect($generator->getSkippedColumns())
        ->toHaveKey('location');
});

it('does not report binary columns that are already `$hidden` on the model', function (): void {
    $generator = app(FormSchemaClassGenerator::class, [
        'fqn' => 'App\\Filament\\Schemas\\PostForm',
        'modelFqn' => PostWithHiddenLocation::class,
    ]);

    expect($generator->generate())
        ->not->toContain("'location'");

    expect($generator->getSkippedColumns())
        ->toBeEmpty();
});

it('limits text fields to the length of their columns', function (): void {
    // Laravel migrations do not set the length of string columns on SQLite. SQL Server reports `nvarchar` lengths in bytes.
    // PostgreSQL has no `nvarchar` type.
    $nvarchar = (DB::getDriverName() === 'pgsql') ? 'varchar' : 'nvarchar';

    DB::statement("create table generator_items (id integer primary key, code {$nvarchar}(20) not null, reference varchar(30) not null, notes text not null)");

    try {
        $generator = app(FormSchemaClassGenerator::class, [
            'fqn' => 'App\\Filament\\Schemas\\GeneratorItemForm',
            'modelFqn' => GeneratorItem::class,
        ]);

        expect(preg_replace('/\s+/', '', $generator->generate()))
            ->toContain("TextInput::make('code')->required()->maxLength(20),")
            ->toContain("TextInput::make('reference')->required()->maxLength(30),")
            ->toContain("Textarea::make('notes')->required()->columnSpanFull(),");
    } finally {
        Schema::dropIfExists('generator_items');
    }
});

it('can generate a form schema class', function (): void {
    $this->artisan('make:filament-form', [
        'name' => 'BlogPostForm',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Schemas/BlogPostForm.php'));
    expect(file_get_contents($path))
        ->toMatchSnapshot();
});

it('can generate a form schema class for a model', function (): void {
    $this->artisan('make:filament-form', [
        'name' => 'PostForm',
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Schemas/PostForm.php'));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a form schema class in a nested directory', function (): void {
    $this->artisan('make:filament-form', [
        'name' => 'Blog/PostForm',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Schemas/Blog/PostForm.php'));
    expect(file_get_contents($path))
        ->toMatchSnapshot();
});

it('can generate a form schema class for a model in a nested directory', function (): void {
    $this->artisan('make:filament-form', [
        'name' => 'Blog/CategoryForm',
        'model' => 'Blog/Category',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Schemas/Blog/CategoryForm.php'));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});
