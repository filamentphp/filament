<?php

use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Pages\Tenancy\RegisterTeam;
use Filament\Tests\Panels\Pages\TestCase;
use Illuminate\Database\Eloquent\Builder;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('tenancy'));
});

it('preserves native restoration for a tenant registration page model', function (): void {
    $tenant = Team::factory()->create();
    $component = livewire(RegisterTeam::class, ['tenant' => $tenant])->assertSuccessful();
    $globalScopes = Team::getAllGlobalScopes();

    try {
        Team::addGlobalScope(
            'exclude-registered-tenant',
            static fn (Builder $query): Builder => $query->whereKeyNot($tenant->getKey()),
        );

        $component->call('$refresh')->assertSuccessful();

        expect($component->instance()->tenant->is($tenant))->toBeTrue();
    } finally {
        Team::setAllGlobalScopes($globalScopes);
    }
});

it('still checks `canView()` on subsequent tenant registration requests', function (): void {
    AuthorizableRegisterTeam::$isAllowed = true;
    $component = livewire(AuthorizableRegisterTeam::class)->assertSuccessful();

    try {
        AuthorizableRegisterTeam::$isAllowed = false;

        $component->call('$refresh')->assertNotFound();
    } finally {
        AuthorizableRegisterTeam::$isAllowed = true;
    }
});

it('registers one tenant when `register()` is called twice in the same request', function (): void {
    $name = 'Registered team';

    livewire(UniqueNameRegisterTeam::class)
        ->fillForm(['name' => $name])
        ->update(calls: [
            ['method' => 'register', 'params' => [], 'path' => ''],
            ['method' => 'register', 'params' => [], 'path' => ''],
        ])
        ->assertHasNoFormErrors();

    expect(Team::query()->where('name', $name)->count())->toBe(1);
});

class UniqueNameRegisterTeam extends RegisterTeam
{
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->unique(Team::class),
            ]);
    }
}

class AuthorizableRegisterTeam extends RegisterTeam
{
    public static bool $isAllowed = true;

    public static function canView(): bool
    {
        return static::$isAllowed;
    }
}
