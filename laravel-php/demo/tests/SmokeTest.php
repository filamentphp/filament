<?php

use Filament\Laravel\FilamentServiceProvider;
use Illuminate\Support\Facades\DB;

it('discovers the local Filament package and renders the development page', function (): void {
    expect(app()->getProvider(FilamentServiceProvider::class))->not->toBeNull();

    $response = $this->get('/')->assertOk();

    $this->get('/', [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $response->viewData('page')['version'],
    ])
        ->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', 'Development');
});

it('has a healthy Laravel application and a working SQLite connection', function (): void {
    $this->get('/up')->assertOk();

    expect(DB::selectOne('select 41 + 1 as answer')->answer)->toBe(42);
});
