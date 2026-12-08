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

it('runs live hooks, displays native validation errors and reloads session-backed settings', function (): void {
    $this->postJson('/admin/settings/methods', [
        'component' => 'settings', 'method' => 'afterStateUpdated', 'updated' => ['site_name'],
        'old' => ['site_name' => 'Acme Studio'],
        'state' => ['site_name' => 'North Studio', 'slug' => 'acme-studio', 'support_email' => 'hello@example.com'],
    ])->assertOk()->assertJsonPath('state.slug', 'north-studio')->assertJsonPath('schema.3.props.content', 'Preview: North Studio');

    $this->postJson('/admin/settings/methods', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'admin', 'slug' => 'admin', 'support_email' => 'hello@example.com'],
    ])->assertOk()->assertJsonStructure(['errors' => ['site_name']])->assertSessionMissing('site-settings');

    $this->postJson('/admin/settings/methods', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'North Studio', 'slug' => 'North Studio', 'support_email' => 'hello@example.com'],
    ])->assertOk()->assertJsonPath('errors.slug', 'Use lowercase letters, numbers and single dashes.')->assertSessionMissing('site-settings');

    $this->postJson('/admin/settings/methods', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'North Studio', 'slug' => 'north-studio', 'support_email' => 'team@example.com'],
    ])->assertOk()->assertJsonPath('submitted.state.site_name', 'North Studio')->assertSessionHas('site-settings', [
        'site_name' => 'North Studio', 'slug' => 'north-studio', 'support_email' => 'team@example.com',
    ]);

    $this->postJson('/admin/settings/methods', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'North Studio', 'slug' => 'north-studio', 'support_email' => '', 'support_phone' => ''],
    ])->assertOk()->assertJsonStructure(['errors' => ['support_phone']]);

    $this->postJson('/admin/settings/methods', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'North Studio', 'slug' => 'north-studio', 'support_email' => '', 'support_phone' => '+44 20 7946 0000'],
    ])->assertOk()->assertJsonPath('submitted.state.support_phone', '+44 20 7946 0000')
        ->assertSessionHas('site-settings.support_phone', '+44 20 7946 0000');
});
