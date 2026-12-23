<?php

namespace Filament\Tests\TenantPages;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasCurrentTenantLabel;
use Filament\Models\Contracts\HasName;
use Filament\Models\Contracts\HasTenants;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Pages\Tenancy\RegisterTenant;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use stdClass;

class Team extends Model implements HasAvatar, HasCurrentTenantLabel, HasName
{
    public $timestamps = false;

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->slug === 'north' ? '/north.png' : null;
    }

    public function getCurrentTenantLabel(): string
    {
        return 'Active team';
    }

    public function getFilamentName(): string
    {
        return "Team {$this->name}";
    }
}

class Member extends User implements HasTenants
{
    public bool $allowed = true;

    public function getTenants(Panel $panel): array
    {
        return Team::query()->where('owner', $this->id)->get()->all();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $this->allowed && $tenant->owner === $this->id;
    }
}

class RegisterTeam extends RegisterTenant
{
    public function getLabel(): string
    {
        return 'Add team';
    }

    public function configureForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required(),
            TextInput::make('slug')->required()->unique(),
        ]);
    }

    protected function handleRegistration(array $data): Model
    {
        $tenant = parent::handleRegistration($data);
        $tenant->owner = request()->user()->id;
        $tenant->save();

        return $tenant;
    }
}

class TeamAccess
{
    public function create(Member $user): Response
    {
        return $user->allowed ? Response::allow() : Response::denyWithStatus(409, 'Team limit reached.');
    }

    public function update(Member $user, Team $team): Response
    {
        return $team->name === 'Locked' ? Response::denyAsNotFound() : Response::allow();
    }
}

beforeEach(function (): void {
    DB::statement('create table teams (id integer primary key, name text, slug text unique, owner integer)');
    DB::statement('create table members (id integer primary key, name text, email text)');
    DB::table('members')->insert(['id' => 7, 'name' => 'Asha', 'email' => 'asha@example.com']);
    $this->member = Member::findOrFail(7);
    $this->actingAs($this->member);
    $this->panel = Panel::make('app')->tenant(Team::class, 'slug')
        ->tenantRegistration(RegisterTeam::class)
        ->tenantProfile(EditTenantProfile::make()->label('Team profile'));
});

it('customizes the built-in links without changing access to their pages', function (): void {
    DB::table('teams')->insert([
        ['name' => 'North', 'slug' => 'north', 'owner' => 7],
        ['name' => 'South', 'slug' => 'south', 'owner' => 7],
    ]);
    $this->panel->tenantMenuItems([
        'profile' => static fn (Action $action): Action => $action->hidden(),
        'register' => static fn (Action $action): Action => $action->label('New team')->sort(-1),
    ])->register();

    $this->get('/app/north/profile', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.tenantMenu.current', ['name' => 'Team North', 'avatarUrl' => '/north.png', 'label' => 'Active team'])
        ->assertJsonPath('props.panel.tenantMenu.tenants', [['name' => 'Team South', 'url' => '/app/south']])
        ->assertJsonCount(1, 'props.panel.tenantMenu.before')
        ->assertJsonPath('props.panel.tenantMenu.before.0.props.label', 'New team')
        ->assertJsonPath('props.panel.tenantMenu.before.0.props.url', '/app/new')
        ->assertJsonPath('props.panel.tenantMenu.groups', []);
});

it('registers the first tenant and binds its profile separately from the personal profile on cached routes', function (): void {
    $this->panel->canAccessPanel(true)->profile()->tenantRoutePrefix('teams')->register();
    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }

    Route::setCompiledRoutes($routes->compile());
    $this->get('/app')->assertRedirect('/app/new');
    $this->get('/app/teams/missing/profile')->assertNotFound();
    $url = $this->get('/app/new', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.simple', true)
        ->assertJsonPath('props.page.title', 'Add team')
        ->assertJsonMissingPath('props.page.schema.0.schema.0.schema.0.props.logo')
        ->json('props.page.methodsUrl');
    $this->postJson($url, ['name' => 'North'])->assertJsonValidationErrors('slug');
    $this->postJson($url, ['name' => 'North', 'slug' => 'north', 'owner' => 99])->assertRedirect('/app/teams/north');
    $this->assertDatabaseHas('teams', ['name' => 'North', 'owner' => 7]);
    $this->get('/app')->assertRedirect('/app/teams/north/dashboard');
    $this->get('/app/profile', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.title', 'Profile');
    $path = '/app/teams/north/profile?tab=details';
    $url = $this->get($path, ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.title', 'Team profile')
        ->assertJsonMissingPath('props.page.simple')
        ->assertJsonPath('props.page.schema.0.schema.0.props.state.name', 'North')
        ->json('props.page.methodsUrl');
    $this->postJson($url, ['name' => 'New name', 'owner' => 99])->assertRedirect($path)->assertSessionHas('filament.app.status', 'Saved');
    $this->assertDatabaseHas('teams', ['name' => 'New name', 'owner' => 7]);
    $this->member->allowed = false;
    $this->get('/app')->assertNotFound();
    $this->postJson($url, ['name' => 'Changed'])->assertNotFound();
});

it('keeps automatic policy denials ahead of custom checks and rechecks stale requests', function (): void {
    Gate::policy(Team::class, TeamAccess::class);
    $this->panel->tenantRegistration(RegisterTeam::make()->authorizeUsing(static fn (): bool => true))
        ->tenantProfile(EditTenantProfile::make()->authorizeUsing(static fn (Team $tenant): bool => $tenant->slug !== 'south'))
        ->register();
    $registration = $this->get('/app/new', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->member->allowed = false;
    $this->get('/app')->assertNotFound();
    $this->getJson('/app/new')->assertStatus(409);
    $this->postJson($registration, ['name' => 'West', 'slug' => 'west'])->assertStatus(409)->assertJsonPath('message', 'Team limit reached.');
    $this->assertDatabaseCount('teams', 0);

    $this->member->allowed = true;
    DB::table('teams')->insert([
        ['name' => 'North', 'slug' => 'north', 'owner' => 7],
        ['name' => 'South', 'slug' => 'south', 'owner' => 7],
    ]);
    $this->getJson('/app/south/profile')->assertForbidden();
    $profile = $this->get('/app/north/profile', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    DB::table('teams')->where('slug', 'north')->update(['name' => 'Locked']);
    $this->getJson('/app/north/profile')->assertNotFound();
    $this->postJson($profile, ['name' => 'Changed'])->assertNotFound();
    $this->postJson($profile, ['component' => 'form', 'method' => 'submit'])->assertNotFound();
    $this->assertDatabaseHas('teams', ['name' => 'Locked']);
});

it('rolls back registration without membership and honors gate denials for a missing policy method', function (): void {
    Gate::policy(Team::class, stdClass::class);
    $this->panel->tenantRegistration(RegisterTenant::class)->register();
    $url = $this->get('/app/new', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['name' => 'Private'])->assertForbidden();
    $this->assertDatabaseCount('teams', 0);
    Gate::before(static fn (): Response => Response::denyAsNotFound());
    $this->getJson('/app/new')->assertNotFound();
});

it('runs application hooks before checking membership and redirecting with the saved tenant', function (): void {
    $registration = new class extends RegisterTenant
    {
        public function configurePersistence(ModelPersistence $persistence): ModelPersistence
        {
            return $persistence->value('slug', 'north')->afterCreate(static function (Team $subject): void {
                $subject->owner = request()->user()->id;
                $subject->save();
            });
        }
    };
    $this->panel->tenantRegistration($registration->redirectUrl(static fn (Team $tenant): string => "/app/{$tenant->slug}/projects"))
        ->tenantProfile(EditTenantProfile::make('settings'))
        ->register();
    $url = $this->get('/app/new', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['name' => 'North'])->assertRedirect('/app/north/projects');
    $profile = $this->get('/app/north/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    Team::updating(static fn (): bool => false);
    $this->postJson($profile, ['name' => 'Changed'])->assertForbidden()->assertSessionMissing('filament.app.status');
    $this->assertDatabaseHas('teams', ['name' => 'North', 'owner' => 7]);
});

it('redirects to the saved profile slug with the original query', function (): void {
    DB::table('teams')->insert(['name' => 'North', 'slug' => 'north', 'owner' => 7]);
    $this->panel->tenantProfile(EditTenantProfile::make()->form([TextInput::make('slug')->required()]))->register();
    $url = $this->get('/app/north/profile?tab=details', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['slug' => 'west'])->assertRedirect('/app/west/profile?tab=details');
});

it('redirects to a new domain and rejects profile submissions after a slug changes hands', function (): void {
    $this->panel->tenantDomain('{tenant:slug}.example.com')->register();
    $url = $this->get('/app/new', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['name' => 'North', 'slug' => 'north'], ['X-Inertia' => 'true'])
        ->assertConflict()->assertHeader('X-Inertia-Location', 'http://north.example.com/app');
    $profile = $this->panel->getTenantProfileUrl(['tenant' => Team::firstOrFail()]);
    expect($profile)->toBe('http://north.example.com/app/profile');
    $url = $this->get($profile, ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    DB::table('teams')->update(['slug' => 'old']);
    DB::table('teams')->insert(['name' => 'Replacement', 'slug' => 'north', 'owner' => 7]);
    $this->postJson('http://north.example.com' . $url, ['name' => 'Changed'])->assertNotFound();
    $this->assertDatabaseHas('teams', ['name' => 'Replacement']);
});
