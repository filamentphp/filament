<?php

use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->assets = storage_path('filament-vite-tests');
    File::ensureDirectoryExists($this->assets);
    app(Vite::class)->useHotFile($this->assets . '/hot');
});

afterEach(function (): void {
    File::deleteDirectory($this->assets);
});

it('renders isolated panel and application entries with one refresh preamble and request nonce', function (): void {
    File::put($this->assets . '/hot', 'http://localhost:5173');
    app(Vite::class)->useCspNonce('asset-nonce');

    $template = "@filamentVite('resources/js/console.tsx', appStyles: ['resources/css/app.css', 'resources/css/app.css'])";

    foreach ([
        ['theme' => 'node_modules/@filament-hq/ui/core/theme.css', 'page' => 'node_modules/@filament-hq/ui/react/pages/page.tsx'],
        ['theme' => 'resources/css/admin.css', 'page' => 'node_modules/@filament-hq/ui/react/pages/page.tsx'],
        null,
    ] as $filament) {
        $html = Blade::render($template, $filament === null ? [] : compact('filament'));
        $entries = $filament === null
            ? ['resources/css/app.css', 'resources/js/console.tsx']
            : [$filament['theme'], 'resources/js/console.tsx', $filament['page']];

        expect(substr_count($html, '/@react-refresh'))->toBe(1)
            ->and(substr_count($html, '/@vite/client'))->toBe(1)
            ->and(substr_count($html, 'nonce="asset-nonce"'))->toBe(count($entries) + 2);

        $position = strpos($html, '/@react-refresh');

        foreach ($entries as $entry) {
            expect(substr_count($html, 'http://localhost:5173/' . $entry))->toBe(1);
            $nextPosition = strpos($html, 'http://localhost:5173/' . $entry);
            expect($nextPosition)->toBeGreaterThan($position);
            $position = $nextPosition;
        }

        if ($filament !== null) {
            expect($html)->not->toContain('resources/css/app.css');
        } else {
            expect($html)->not->toContain('@filament-hq', 'resources/css/admin.css');
        }
    }
});

it('uses the native production manifest and integrity without refresh scripts', function (): void {
    File::ensureDirectoryExists($this->assets . '/build');
    File::put($this->assets . '/build/manifest.json', json_encode([
        'resources/css/admin.css' => ['src' => 'resources/css/admin.css', 'file' => 'assets/admin.css', 'isEntry' => true, 'integrity' => 'sha384-theme'],
        'resources/js/console.tsx' => ['src' => 'resources/js/console.tsx', 'file' => 'assets/app.js', 'isEntry' => true, 'integrity' => 'sha384-app'],
        'node_modules/@filament-hq/ui/react/pages/page.tsx' => ['src' => 'node_modules/@filament-hq/ui/react/pages/page.tsx', 'file' => 'assets/page.js', 'isEntry' => true],
    ], JSON_THROW_ON_ERROR));
    app()->usePublicPath($this->assets);

    $html = Blade::render("@filamentVite('resources/js/console.tsx')", [
        'filament' => ['theme' => 'resources/css/admin.css', 'page' => 'node_modules/@filament-hq/ui/react/pages/page.tsx'],
    ]);

    expect($html)->toContain('/build/assets/admin.css', '/build/assets/app.js', '/build/assets/page.js', 'integrity="sha384-theme"', 'integrity="sha384-app"')
        ->not->toContain('@react-refresh', '@vite/client', 'resources/css/app.css');
});
