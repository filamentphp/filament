<?php

use Filament\Laravel\Page;
use Filament\Laravel\Panel;
use Illuminate\Support\Facades\Vite;

it('renders the shared panel page and only loads its selected theme', function (): void {
    $response = $this->get('/admin/dashboard')->assertOk()
        ->assertViewHas('filament', [
            'theme' => 'node_modules/@filament-hq/ui/core/theme.css',
            'page' => 'node_modules/@filament-hq/ui/react/pages/page.tsx',
        ])
        ->assertSee(Vite::asset('node_modules/@filament-hq/ui/core/theme.css'), escape: false)
        ->assertDontSee(Vite::asset('resources/css/app.css'), escape: false);

    $this->get('/admin/settings', [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $response->viewData('page')['version'],
    ])
        ->assertOk()
        ->assertJsonPath('component', 'filament/Page')
        ->assertJsonPath('props.panel.navigation.1.active', true)
        ->assertJsonPath('props.page.schema.0.props.heading', 'Site settings');

    $this->get('/')->assertOk()
        ->assertSee(Vite::asset('resources/css/app.css'), escape: false)
        ->assertDontSee(Vite::asset('node_modules/@filament-hq/ui/core/theme.css'), escape: false);
});

it('loads an application theme when the panel selects it with `viteTheme()`', function (): void {
    Panel::make('branded')
        ->viteTheme('resources/css/app.css')
        ->pages([Page::make('dashboard')])
        ->register();

    $this->get('/branded/dashboard')->assertOk()
        ->assertViewHas('filament', [
            'theme' => 'resources/css/app.css',
            'page' => 'node_modules/@filament-hq/ui/react/pages/page.tsx',
        ])
        ->assertSee(Vite::asset('resources/css/app.css'), escape: false)
        ->assertDontSee(Vite::asset('node_modules/@filament-hq/ui/core/theme.css'), escape: false);
});
