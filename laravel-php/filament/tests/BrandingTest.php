<?php

use Filament\Panel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Inertia\Inertia;

it('sends each panel\'s brand name, logos and favicon', function (): void {
    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/branding.json'), true, flags: JSON_THROW_ON_ERROR) as $index => $case) {
        $configuration = $case['panel'];
        Panel::make("brand{$index}")
            ->brandName($configuration['brandName'])
            ->brandLogo($configuration['brandLogo'] ?? null)
            ->darkModeBrandLogo($configuration['darkModeBrandLogo'] ?? null)
            ->favicon($configuration['favicon'] ?? null)
            ->register();

        $panel = $this->get("/brand{$index}/dashboard", ['X-Inertia' => 'true'])->assertOk()->json('props.panel');

        expect(array_intersect_key($panel, array_flip(['brandName', 'brandLogo', 'darkModeBrandLogo', 'favicon'])))
            ->toBe($case['branding'], $case['name']);
    }
});

it('resolves branding callbacks during each request and keeps panels and application pages separate', function (): void {
    $brand = 'North';

    Panel::make('staff')
        ->brandName(static function () use (&$brand): string {
            return "{$brand} Staff";
        })
        ->brandLogo(static function () use (&$brand): string {
            return '/images/' . strtolower($brand) . '.svg';
        })
        ->favicon('/images/staff.png')
        ->register();
    Panel::make('customers')->brandName('Customers')->darkModeBrandLogo('/images/customers-dark.svg')->register();
    Route::get('/welcome', static fn () => Inertia::render('Welcome'));

    $this->get('/staff/dashboard', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.panel.brandName', 'North Staff')
        ->assertJsonPath('props.panel.brandLogo', '/images/north.svg')
        ->assertJsonPath('props.panel.favicon', '/images/staff.png');
    $this->get('/customers/dashboard', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.panel.brandName', 'Customers')
        ->assertJsonPath('props.panel.darkModeBrandLogo', '/images/customers-dark.svg')
        ->assertJsonMissingPath('props.panel.brandLogo')
        ->assertJsonMissingPath('props.panel.favicon');
    $this->get('/welcome', ['X-Inertia' => 'true'])->assertJsonMissingPath('props.panel');

    $brand = 'South';
    $this->get('/staff/dashboard', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.panel.brandName', 'South Staff')
        ->assertJsonPath('props.panel.brandLogo', '/images/south.svg');
});

it('falls back to the application name for a blank brand name', function (): void {
    config(['app.name' => 'Acme']);
    Panel::make('staff')->brandName(static fn (): string => '')->register();

    $this->get('/staff/dashboard', ['X-Inertia' => 'true'])->assertJsonPath('props.panel.brandName', 'Acme');
});

it('rejects a logo that isn\'t a URL', function (): void {
    Panel::make('staff')->brandLogo(static fn (): HtmlString => new HtmlString('<svg></svg>'))->register();

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/staff/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'The brand logo must be a URL.');
});
