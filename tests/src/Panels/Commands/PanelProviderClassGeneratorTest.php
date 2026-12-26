<?php

use Filament\Commands\FileGenerators\PanelProviderClassGenerator;
use Filament\Http\Middleware\Authenticate;
use Filament\Tests\TestCase;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(TestCase::class);

it('generates panel middleware that verifies the CSRF token before authenticating', function (): void {
    $generator = app(PanelProviderClassGenerator::class, [
        'fqn' => 'App\\Providers\\Filament\\AdminPanelProvider',
        'id' => 'admin',
        'isDefault' => true,
    ]);

    $classes = collect($generator->getImports())
        ->keyBy(fn (string $class): string => class_basename($class));

    $generatedCode = $generator->generate();

    $middleware = collect(Str::matchAll('/(\w+)::class/', Str::between($generatedCode, '->middleware([', '])')))
        ->map(fn (string $basename): string => $classes[$basename])
        ->all();

    $route = Route::post('/generated-panel-middleware-test', fn (): string => 'ok')
        ->middleware([...$middleware, Authenticate::class]);

    $sortedMiddleware = app('router')->gatherRouteMiddleware($route);

    $csrfMiddleware = class_exists(PreventRequestForgery::class) ? PreventRequestForgery::class : VerifyCsrfToken::class;

    expect(array_search($csrfMiddleware, $sortedMiddleware, true))
        ->toBeLessThan(array_search(Authenticate::class, $sortedMiddleware, true));
});
