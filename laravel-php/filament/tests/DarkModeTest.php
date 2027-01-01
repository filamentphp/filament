<?php

use Filament\Panel;
use Filament\ThemeMode;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Inertia\Inertia;

beforeEach(function (): void {
    $this->views = storage_path('filament-dark-mode-tests');
    File::ensureDirectoryExists($this->views);
    File::put($this->views . '/hot', 'http://localhost:5173');
    File::put($this->views . '/app.blade.php', "<head>@filamentVite('resources/js/app.tsx')</head>");
    app(Vite::class)->useHotFile($this->views . '/hot');
    View::addLocation($this->views);

    Schema::create('appearance_members', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password')->nullable();
    });
    config(['auth.providers.users.model' => AppearanceMember::class]);
    $this->actingAs(AppearanceMember::forceCreate(['name' => 'Asha', 'email' => 'asha@example.com']));

    // The configuration the inline `<head>` script applies before the first paint.
    $this->themeMode = function (string $path): ?array {
        preg_match('/\}\)\((\{.*?\})\)\s*<\/script>/s', $this->get($path)->assertOk()->getContent(), $matches);

        return isset($matches[1]) ? json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR) : null;
    };
});

afterEach(function (): void {
    File::deleteDirectory($this->views);
});

it('applies each panel appearance before the first paint and offers the switcher only for a choice', function (): void {
    $panel = Panel::make('staff')->canAccessPanel(true);
    $panel->register();

    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/theme-mode.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        $configuration = $case['panel'];
        $panel->darkMode($configuration['darkMode'] ?? true, isForced: $configuration['darkModeForced'] ?? false)
            ->themeSwitcher($configuration['themeSwitcher'] ?? true)
            ->userMenu($configuration['userMenu'] ?? true)
            ->defaultThemeMode(ThemeMode::from($configuration['defaultThemeMode'] ?? 'system'));

        expect(($this->themeMode)('/staff/dashboard'))->toBe(['panel' => 'staff', ...$case['themeMode']], $case['name'])
            ->and($this->get('/staff/dashboard', ['X-Inertia' => 'true'])->json('props.panel.userMenu')['themeSwitcher'] ?? null)
            ->toBe($case['themeMode']['switcher'] ? ['defaultThemeMode' => $case['themeMode']['mode']] : null, $case['name']);
    }
});

it('keeps each panel separate, resolves the default during the request and leaves application pages alone', function (): void {
    Panel::make('staff')->canAccessPanel(true)->darkMode(isForced: true)->register();
    Panel::make('customers')->canAccessPanel(true)
        ->themeSwitcher(false)
        ->defaultThemeMode(static fn (#[CurrentUser] AppearanceMember $member): ThemeMode => $member->email === 'asha@example.com' ? ThemeMode::Light : ThemeMode::Dark)
        ->register();
    Route::get('/welcome', static fn () => Inertia::render('Welcome'));

    expect(($this->themeMode)('/staff/dashboard'))->toBe(['panel' => 'staff', 'mode' => 'dark', 'switcher' => false])
        ->and(($this->themeMode)('/customers/dashboard'))->toBe(['panel' => 'customers', 'mode' => 'light', 'switcher' => false])
        ->and(($this->themeMode)('/welcome'))->toBeNull();

    $this->actingAs(AppearanceMember::forceCreate(['name' => 'Ben', 'email' => 'ben@example.com']));
    expect(($this->themeMode)('/customers/dashboard'))->toBe(['panel' => 'customers', 'mode' => 'dark', 'switcher' => false]);
});

it('carries the request nonce on the appearance script', function (): void {
    app(Vite::class)->useCspNonce('asset-nonce');
    Panel::make('staff')->canAccessPanel(true)->register();

    expect($this->get('/staff/dashboard')->getContent())
        ->toContain('<script nonce="asset-nonce">', '({"panel":"staff","mode":"system","switcher":true})');
});

class AppearanceMember extends User
{
    protected $table = 'appearance_members';

    public $timestamps = false;
}
