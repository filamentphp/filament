<?php

namespace Filament\Tests\Panels\Pages\Tenancy;

use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Panels\Pages\TestCase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('allows the user access to the tenant profile page if the user is authorized', function (): void {
    Filament::setTenant(Team::factory()->create());

    Gate::policy(Team::class, TeamPolicyWithAccess::class);

    livewire(EditTeamProfile::class)
        ->assertSuccessful();
});

it('restores the current tenant on Livewire updates', function (): void {
    $tenant = Team::factory()->create();
    Filament::setTenant(Team::query()->findOrFail($tenant->getKey()));
    Gate::policy(Team::class, TeamPolicyWithAccess::class);

    livewire(EditTeamProfile::class)
        ->set('data.name', 'Updated team')
        ->assertSuccessful();
});

it('preserves `hydrate()` overrides that call `parent::hydrate()`', function (): void {
    Filament::setTenant(Team::factory()->create());
    Gate::policy(Team::class, TeamPolicyWithAccess::class);

    livewire(EditTeamProfileWithHydrateHook::class)
        ->set('data.name', 'Updated team')
        ->assertSet('hasHydrated', true)
        ->assertSuccessful();
});

it('does not keep attributes on the tenant that were not saved', function (Closure $rejectUpdate): void {
    Filament::setTenant($tenant = Team::factory()->create(['name' => 'Original name']));
    Gate::policy(Team::class, TeamPolicyWithAccess::class);

    Team::updating($rejectUpdate);

    livewire(EditTeamProfileWithNameField::class)
        ->fillForm([
            'name' => 'Rejected name',
        ])
        ->call('save');

    expect(Filament::getTenant())
        ->name->toBe('Original name')
        ->isDirty()->toBeFalse()
        ->and($tenant->fresh()->name)->toBe('Original name');
})->with([
    'model event throws a validation exception' => static fn (): never => throw ValidationException::withMessages(['data.name' => 'Rejected.']),
    'model event cancels the update' => static fn (): bool => false,
]);

it('does not save relationships when saving is halted', function (?string $haltIn): void {
    Filament::setTenant($tenant = Team::factory()->create(['name' => 'Original name']));
    Gate::policy(Team::class, TeamPolicyWithAccess::class);
    $user = User::factory()->create();

    livewire(EditTeamProfileWithHaltingSave::class)
        ->set('haltIn', $haltIn)
        ->fillForm([
            'name' => 'Changed name',
            'users' => [(string) $user->getKey()],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($tenant->fresh()->name)->toBe(filled($haltIn) ? 'Original name' : 'Changed name')
        ->and($tenant->users()->whereKey($user->getKey())->exists())->toBe(blank($haltIn));
})->with([
    'not halted' => [null],
    'halted in `afterValidate()`' => ['afterValidate'],
    'halted in `mutateFormDataBeforeSave()`' => ['mutateFormDataBeforeSave'],
    'halted in `beforeSave()`' => ['beforeSave'],
]);

it('denies the user access to the tenant profile page if the user is unauthorized', function (): void {
    Filament::setTenant(Team::factory()->create());

    Gate::policy(Team::class, TeamPolicyWithoutAccess::class);

    livewire(EditTeamProfile::class)
        ->assertNotFound();
});

it('re-authorizes the tenant profile page on Livewire updates after the initial mount', function (): void {
    Filament::setTenant(Team::factory()->create());

    Gate::policy(Team::class, TeamPolicyWithAccess::class);

    $component = livewire(EditTeamProfile::class);

    Gate::policy(Team::class, TeamPolicyWithoutAccess::class);

    $component
        ->set('data.name', 'foo')
        ->assertStatus(404);
});

it('uses the current tenant when the tenant changes between requests', function (): void {
    $originalTenant = Team::factory()->create();
    $currentTenant = Team::factory()->create();
    Filament::setTenant($originalTenant);
    Gate::policy(Team::class, TeamPolicyWithAccess::class);
    $component = livewire(EditTeamProfile::class)
        ->assertSuccessful();

    Filament::setTenant($currentTenant);

    $component
        ->set('data.name', 'Updated current tenant')
        ->assertSuccessful();

    expect($component->instance()->tenant->is($currentTenant))->toBeTrue();
});

it('uses the current tenant before `boot()` on Livewire updates', function (): void {
    $originalTenant = Team::factory()->create();
    $currentTenant = Team::factory()->create();
    Filament::setTenant($originalTenant);
    Gate::policy(Team::class, TeamPolicyWithAccess::class);
    $component = livewire(EditTeamProfileWithBootHook::class)
        ->assertSuccessful();

    EditTeamProfileWithBootHook::$bootedTenantKey = null;
    Filament::setTenant($currentTenant);

    $component
        ->set('data.name', 'Updated current tenant')
        ->assertSuccessful();

    expect(EditTeamProfileWithBootHook::$bootedTenantKey)->toBe($currentTenant->getKey());
});

class EditTeamProfile extends EditTenantProfile
{
    public static function getLabel(): string
    {
        return 'Edit team';
    }
}

class EditTeamProfileWithHydrateHook extends EditTeamProfile
{
    public bool $hasHydrated = false;

    public function hydrate(): void
    {
        parent::hydrate();

        $this->hasHydrated = true;
    }
}

class EditTeamProfileWithNameField extends EditTeamProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name'),
        ]);
    }
}

class EditTeamProfileWithHaltingSave extends EditTeamProfile
{
    public ?string $haltIn = null;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name'),
            Select::make('users')
                ->relationship('users', 'name')
                ->multiple(),
        ]);
    }

    protected function afterValidate(): void
    {
        $this->haltWhen('afterValidate');
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->haltWhen('mutateFormDataBeforeSave');

        return $data;
    }

    protected function beforeSave(): void
    {
        $this->haltWhen('beforeSave');
    }

    protected function haltWhen(string $hook): void
    {
        if ($this->haltIn === $hook) {
            $this->halt();
        }
    }
}

class EditTeamProfileWithBootHook extends EditTeamProfile
{
    public static int | string | null $bootedTenantKey = null;

    public function boot(): void
    {
        static::$bootedTenantKey = $this->tenant?->getKey();
    }
}

class TeamPolicyWithAccess
{
    public function update(User $user, Team $team): bool
    {
        return true;
    }
}

class TeamPolicyWithoutAccess
{
    public function update(User $user, Team $team): bool
    {
        return false;
    }
}
