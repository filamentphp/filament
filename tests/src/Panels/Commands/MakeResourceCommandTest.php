<?php

use Composer\Autoload\ClassLoader;
use Filament\Commands\MakeResourceCommand;
use Filament\Facades\Filament;
use Filament\PanelRegistry;
use Filament\Schemas\Schema;
use Filament\Support\Commands\FileGenerators\FileGenerationFlag;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;

use function Filament\Support\get_composer_vendor_directory;
use function PHPUnit\Framework\assertFileDoesNotExist;
use function PHPUnit\Framework\assertFileExists;

uses(TestCase::class)->group('serial');

beforeEach(function (): void {
    $this->withoutMockingConsoleOutput();

    MakeResourceCommand::$shouldCheckModelsForSoftDeletes = false;
});

it('generates executable resource infolists without guessing a title attribute', function (string $model, bool $isEmbedded, ?string $recordTitleAttribute): void {
    config()->set('filament.file_generation.flags', $isEmbedded ? [FileGenerationFlag::EMBEDDED_PANEL_RESOURCE_SCHEMAS] : []);

    expect($this->artisan('make:filament-resource', [
        'model' => $model,
        '--view' => true,
        '--panel' => 'admin',
        ...($recordTitleAttribute ? ['--record-title-attribute' => $recordTitleAttribute] : []),
        '--no-interaction' => true,
    ]))->toBe(0);

    $pluralModel = str($model)->plural();
    $relativeClass = $isEmbedded
        ? "Filament\\Resources\\{$pluralModel}\\{$model}Resource"
        : "Filament\\Resources\\{$pluralModel}\\Schemas\\{$model}Infolist";
    $path = app_path(str_replace('\\', '/', $relativeClass) . '.php');
    assertFileExists($path);

    if ($recordTitleAttribute) {
        expect(file_get_contents($path))->toContain("TextEntry::make('display_name')");
    } else {
        expect(file_get_contents($path))
            ->not->toContain('TextEntry')
            ->toContain("->components([\n                //\n            ])");
    }

    require $path;

    $class = app()->getNamespace() . $relativeClass;
    $schema = $isEmbedded ? $class::infolist(Schema::make()) : $class::configure(Schema::make());

    expect(collect($schema->getComponents())->map->getName()->all())->toBe($recordTitleAttribute ? ['display_name'] : []);
})->with([
    'embedded without a title' => ['UntitledEmbeddedRecord', true, null],
    'embedded with a custom title' => ['TitledEmbeddedRecord', true, 'display_name'],
    'separate schema without a title' => ['UntitledSchemaRecord', false, null],
]);

it('warns and continues when refreshing the application class index fails', function (): void {
    $this->mockConsoleOutput = true;

    $vendorDirectory = get_composer_vendor_directory();
    $originalClassLoader = ClassLoader::getRegisteredLoaders()[$vendorDirectory];
    $failingClassLoader = new class($vendorDirectory) extends ClassLoader
    {
        public function getPrefixesPsr4(): never
        {
            throw new RuntimeException('Unable to read PSR-4 prefixes.');
        }
    };

    foreach ($originalClassLoader->getPrefixesPsr4() as $namespace => $directories) {
        $failingClassLoader->addPsr4($namespace, $directories);
    }

    $failingClassLoader->addPsr4('', $originalClassLoader->getFallbackDirsPsr4());

    foreach ($originalClassLoader->getPrefixes() as $namespace => $directories) {
        $failingClassLoader->add($namespace, $directories);
    }

    $failingClassLoader->add('', $originalClassLoader->getFallbackDirs());
    $failingClassLoader->addClassMap($originalClassLoader->getClassMap());
    $failingClassLoader->register();

    try {
        $this->artisan('make:filament-resource', [
            '--panel' => 'admin',
            '--record-title-attribute' => 'name',
        ])
            ->expectsOutputToContain('Unable to refresh the application class index. Model suggestions may be incomplete.')
            ->expectsQuestion('What is the model?', User::class)
            ->expectsQuestion('Would you like to generate a read-only view page for the resource?', false)
            ->expectsQuestion('Should the configuration be generated from the current database columns?', false)
            ->expectsQuestion('Does the model use soft-deletes?', false)
            ->assertSuccessful();
    } finally {
        $this->mockConsoleOutput = false;
        $failingClassLoader->unregister();
        $originalClassLoader->register();
    }
});

it('can generate a resource class', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource class with a record title attribute', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--record-title-attribute' => 'title',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource form', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Schemas/PostForm.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource infolist', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Schemas/PostInfolist.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource table', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Tables/PostsTable.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource list page', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Pages/ListPosts.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource create page', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Pages/CreatePost.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource edit page', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Pages/EditPost.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource view page', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Pages/ViewPost.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource class with embedded form', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--embed-schemas' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource class with embedded infolist', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--embed-schemas' => true,
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource class with embedded table', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--embed-table' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate the resource form content', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--generate' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Schemas/PostForm.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate the resource infolist content', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--generate' => true,
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Schemas/PostInfolist.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate the resource table content', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--generate' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Tables/PostsTable.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate the form, infolist, and table content embedded in a resource class', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--embed-schemas' => true,
        '--embed-table' => true,
        '--generate' => true,
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('does not add binary columns to generated resource schemas', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--generate' => true,
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    // The `location` column is `binary`, which cannot be serialized to the browser, so it should be skipped.
    expect(file_get_contents(app_path('Filament/Resources/Posts/Schemas/PostForm.php')))
        ->not->toContain("'location'");
    expect(file_get_contents(app_path('Filament/Resources/Posts/Schemas/PostInfolist.php')))
        ->not->toContain("'location'");
    expect(file_get_contents(app_path('Filament/Resources/Posts/Tables/PostsTable.php')))
        ->not->toContain("'location'");
});

it('does not add `$hidden` columns to generated resource schemas', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'PostWithHiddenTitle',
        '--generate' => true,
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    expect(file_get_contents(app_path('Filament/Resources/PostWithHiddenTitles/Schemas/PostWithHiddenTitleForm.php')))
        ->toContain("TextInput::make('title2')")
        ->not->toContain("'title'");
    expect(file_get_contents(app_path('Filament/Resources/PostWithHiddenTitles/Schemas/PostWithHiddenTitleInfolist.php')))
        ->toContain("TextEntry::make('title2')")
        ->not->toContain("'title'");
    expect(file_get_contents(app_path('Filament/Resources/PostWithHiddenTitles/Tables/PostWithHiddenTitlesTable.php')))
        ->toContain("TextColumn::make('title2')")
        ->not->toContain("'title'");
});

it('adds a `$hidden` password field to the generated resource form only', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'User',
        '--generate' => true,
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    // The multi-factor authentication columns are `$hidden` by the traits that add them.
    expect(file_get_contents(app_path('Filament/Resources/Users/Schemas/UserForm.php')))
        ->toContain("TextInput::make('password')")
        ->not->toContain("'app_authentication_secret'")
        ->not->toContain("'app_authentication_recovery_codes'");
    expect(file_get_contents(app_path('Filament/Resources/Users/Schemas/UserInfolist.php')))
        ->toContain("TextEntry::make('email')")
        ->not->toContain("'password'")
        ->not->toContain("'app_authentication_secret'")
        ->not->toContain("'app_authentication_recovery_codes'");
});

it('can generate a resource class with soft-deletes', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--soft-deletes' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource table with soft-deletes', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--soft-deletes' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Tables/PostsTable.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource edit page with soft-deletes', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--soft-deletes' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Pages/EditPost.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a simple resource class', function (): void {
    foreach ([
        app_path('Filament/Resources/Posts/Schemas/PostForm.php'),
        app_path('Filament/Resources/Posts/Schemas/PostInfolist.php'),
        app_path('Filament/Resources/Posts/Tables/PostsTable.php'),
    ] as $path) {
        if (! file_exists($path)) {
            continue;
        }

        unlink($path);
    }

    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--simple' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }

    assertFileDoesNotExist(app_path('Filament/Resources/Posts/Schemas/PostForm.php'));
    assertFileDoesNotExist(app_path('Filament/Resources/Posts/Schemas/PostInfolist.php'));
    assertFileDoesNotExist(app_path('Filament/Resources/Posts/Tables/PostsTable.php'));
});

it('can generate a simple resource manage page', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--simple' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/Pages/ManagePosts.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a simple resource class without embedded schemas and table', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--not-embedded' => true,
        '--simple' => true,
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource class in a nested directory', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Blog/Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Blog/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource form in a nested directory', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Blog/Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Blog/Posts/Schemas/PostForm.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource infolist in a nested directory', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Blog/Post',
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Blog/Posts/Schemas/PostInfolist.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource table in a nested directory', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Blog/Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Blog/Posts/Tables/PostsTable.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource list page in a nested directory', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Blog/Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Blog/Posts/Pages/ListPosts.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource create page in a nested directory', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Blog/Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Blog/Posts/Pages/CreatePost.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource edit page in a nested directory', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Blog/Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Blog/Posts/Pages/EditPost.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a resource view page in a nested directory', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Blog/Post',
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Blog/Posts/Pages/ViewPost.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a simple resource manage page in a nested directory', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'Blog/Post',
        '--simple' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Blog/Posts/Pages/ManagePosts.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a nested resource class', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'User',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    require_once app_path('Filament/Resources/Users/UserResource.php');
    require_once app_path('Filament/Resources/Users/Pages/ListUsers.php');
    require_once app_path('Filament/Resources/Users/Pages/CreateUser.php');
    require_once app_path('Filament/Resources/Users/Pages/EditUser.php');

    Filament::getCurrentOrDefaultPanel()->resources([
        app()->getNamespace() . 'Filament\\Resources\\Users\\UserResource',
    ]);

    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--nested' => 'User',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Users/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a nested resource class with a plural parent resource name', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'User',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    require_once app_path('Filament/Resources/Users/UserResource.php');
    require_once app_path('Filament/Resources/Users/Pages/ListUsers.php');
    require_once app_path('Filament/Resources/Users/Pages/CreateUser.php');
    require_once app_path('Filament/Resources/Users/Pages/EditUser.php');

    Filament::getCurrentOrDefaultPanel()->resources([
        app()->getNamespace() . 'Filament\\Resources\\Users\\UserResource',
    ]);

    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--nested' => 'Users',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Users/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a nested resource class with a parent resource name with `Resource` at the end', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'User',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    require_once app_path('Filament/Resources/Users/UserResource.php');
    require_once app_path('Filament/Resources/Users/Pages/ListUsers.php');
    require_once app_path('Filament/Resources/Users/Pages/CreateUser.php');
    require_once app_path('Filament/Resources/Users/Pages/EditUser.php');

    Filament::getCurrentOrDefaultPanel()->resources([
        app()->getNamespace() . 'Filament\\Resources\\Users\\UserResource',
    ]);

    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--nested' => 'UserResource',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Users/Resources/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a nested resource form', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'User',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    require_once app_path('Filament/Resources/Users/UserResource.php');
    require_once app_path('Filament/Resources/Users/Pages/ListUsers.php');
    require_once app_path('Filament/Resources/Users/Pages/CreateUser.php');
    require_once app_path('Filament/Resources/Users/Pages/EditUser.php');

    Filament::getCurrentOrDefaultPanel()->resources([
        app()->getNamespace() . 'Filament\\Resources\\Users\\UserResource',
    ]);

    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--nested' => 'Users',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Users/Resources/Posts/Schemas/PostForm.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a nested resource infolist', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'User',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    require_once app_path('Filament/Resources/Users/UserResource.php');
    require_once app_path('Filament/Resources/Users/Pages/ListUsers.php');
    require_once app_path('Filament/Resources/Users/Pages/CreateUser.php');
    require_once app_path('Filament/Resources/Users/Pages/EditUser.php');

    Filament::getCurrentOrDefaultPanel()->resources([
        app()->getNamespace() . 'Filament\\Resources\\Users\\UserResource',
    ]);

    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--nested' => 'Users',
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Users/Resources/Posts/Schemas/PostInfolist.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a nested resource create page', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'User',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    require_once app_path('Filament/Resources/Users/UserResource.php');
    require_once app_path('Filament/Resources/Users/Pages/ListUsers.php');
    require_once app_path('Filament/Resources/Users/Pages/CreateUser.php');
    require_once app_path('Filament/Resources/Users/Pages/EditUser.php');

    Filament::getCurrentOrDefaultPanel()->resources([
        app()->getNamespace() . 'Filament\\Resources\\Users\\UserResource',
    ]);

    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--nested' => 'Users',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Users/Resources/Posts/Pages/CreatePost.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a nested resource edit page', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'User',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    require_once app_path('Filament/Resources/Users/UserResource.php');
    require_once app_path('Filament/Resources/Users/Pages/ListUsers.php');
    require_once app_path('Filament/Resources/Users/Pages/CreateUser.php');
    require_once app_path('Filament/Resources/Users/Pages/EditUser.php');

    Filament::getCurrentOrDefaultPanel()->resources([
        app()->getNamespace() . 'Filament\\Resources\\Users\\UserResource',
    ]);

    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--nested' => 'Users',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Users/Resources/Posts/Pages/EditPost.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a nested resource view page', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'User',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    require_once app_path('Filament/Resources/Users/UserResource.php');
    require_once app_path('Filament/Resources/Users/Pages/ListUsers.php');
    require_once app_path('Filament/Resources/Users/Pages/CreateUser.php');
    require_once app_path('Filament/Resources/Users/Pages/EditUser.php');

    Filament::getCurrentOrDefaultPanel()->resources([
        app()->getNamespace() . 'Filament\\Resources\\Users\\UserResource',
    ]);

    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--nested' => 'Users',
        '--view' => true,
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Users/Resources/Posts/Pages/ViewPost.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('can generate a nested resource class in a nested directory', function (): void {
    $this->artisan('make:filament-resource', [
        'model' => 'User',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    require_once app_path('Filament/Resources/Users/UserResource.php');
    require_once app_path('Filament/Resources/Users/Pages/ListUsers.php');
    require_once app_path('Filament/Resources/Users/Pages/CreateUser.php');
    require_once app_path('Filament/Resources/Users/Pages/EditUser.php');

    Filament::getCurrentOrDefaultPanel()->resources([
        app()->getNamespace() . 'Filament\\Resources\\Users\\UserResource',
    ]);

    $this->artisan('make:filament-resource', [
        'model' => 'Blog/Post',
        '--nested' => 'Users',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Resources/Users/Resources/Blog/Posts/PostResource.php'));
    expect(file_get_contents($path))->toBeString()->toStartWith('<?php');

    if (config('database.default') === 'testing') {
        expect(file_get_contents($path))
            ->toMatchSnapshot();
    }
});

it('fails when Filament has not been installed', function (): void {
    app(PanelRegistry::class)->panels = [];

    $this->mockConsoleOutput = true;

    $this->artisan('make:filament-resource', [
        'model' => 'Post',
        '--model-namespace' => 'Filament\Tests\Fixtures\Models',
        '--record-title-attribute' => 'title',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Filament has not been installed yet')
        ->assertFailed();
});
