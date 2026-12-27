<?php

use Filament\Support\Facades\FilamentCli;
use Filament\Tests\TestCase;

use function PHPUnit\Framework\assertFileExists;

uses(TestCase::class)->group('serial');

beforeEach(function (): void {
    $this->withoutMockingConsoleOutput();
});

it('can generate a Livewire table component', function (): void {
    $this->artisan('make:filament-livewire-table', [
        'name' => 'ListBlogPosts',
        'model' => 'BlogPost',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Livewire/ListBlogPosts.php'));
    expect(file_get_contents($path));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }

    assertFileExists($viewPath = resource_path('views/livewire/list-blog-posts.blade.php'));
    expect(file_get_contents($viewPath));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($viewPath))
            ->toMatchSnapshot();
    }
});

it('can generate a Livewire table component in a custom namespace without a `Livewire` segment', function (): void {
    FilamentCli::registerLivewireComponentLocation(
        path: base_path('src/Components'),
        namespace: 'App\\Components',
        viewNamespace: '',
    );

    $this->mockConsoleOutput = true;

    $this->artisan('make:filament-livewire-table', [
        'name' => 'Admin/ListPosts',
        'model' => 'Post',
        '--model-namespace' => 'Filament\\Tests\\Fixtures\\Models',
    ])
        ->expectsQuestion('Should the table columns be generated from the current database columns?', false)
        ->expectsQuestion('Where would you like to create the table?', 'App\\Components');

    assertFileExists($path = base_path('src/Components/Admin/ListPosts.php'));
    expect(file_get_contents($path))
        ->toContain("return view('livewire.admin.list-posts');");

    assertFileExists(resource_path('views/livewire/admin/list-posts.blade.php'));
});

it('can generate a Livewire table component with a model', function (): void {
    $this->artisan('make:filament-livewire-table', [
        'name' => 'ListPosts',
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Livewire/ListPosts.php'));
    expect(file_get_contents($path));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }

    assertFileExists($viewPath = resource_path('views/livewire/list-posts.blade.php'));
    expect(file_get_contents($viewPath));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($viewPath))
            ->toMatchSnapshot();
    }
});

it('can generate a Livewire table component with generated columns', function (): void {
    $this->artisan('make:filament-livewire-table', [
        'name' => 'ListPostsWithColumns',
        'model' => 'Post',
        '--generate' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Livewire/ListPostsWithColumns.php'));
    expect(file_get_contents($path));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }

    assertFileExists($viewPath = resource_path('views/livewire/list-posts-with-columns.blade.php'));
    expect(file_get_contents($viewPath));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($viewPath))
            ->toMatchSnapshot();
    }
});

it('can generate a Livewire table component in a nested directory', function (): void {
    $this->artisan('make:filament-livewire-table', [
        'name' => 'Blog/ListPosts',
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Livewire/Blog/ListPosts.php'));
    expect(file_get_contents($path));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }

    assertFileExists($viewPath = resource_path('views/livewire/blog/list-posts.blade.php'));
    expect(file_get_contents($viewPath));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($viewPath))
            ->toMatchSnapshot();
    }
});

it('can generate a Livewire table component for a model in a nested directory', function (): void {
    $this->artisan('make:filament-livewire-table', [
        'name' => 'Blog/ListCategories',
        'model' => 'Blog/Category',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Livewire/Blog/ListCategories.php'));
    expect(file_get_contents($path));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }

    assertFileExists($viewPath = resource_path('views/livewire/blog/list-categories.blade.php'));
    expect(file_get_contents($viewPath));

    if (config('database.default') === 'testing') {
        expect(file_get_contents($viewPath))
            ->toMatchSnapshot();
    }
});
