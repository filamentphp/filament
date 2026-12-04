<?php

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Tests\Fixtures\Models\ConfiguredTenantScopedUser;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Resources\Tenancy\ConfiguredTenantScopedUsers\ConfiguredTenantScopedUserResource;
use Filament\Tests\Fixtures\Resources\Tenancy\HasOneThroughOwnedPosts\HasOneThroughOwnedPostResource;
use Filament\Tests\Fixtures\Resources\Tenancy\NonTenantScopedUsers\NonTenantScopedUserResource;
use Filament\Tests\Fixtures\Resources\Tenancy\TenantScopedUsers\TenantScopedUserResource;
use Filament\Tests\Panels\Pages\TestCase;
use Illuminate\Database\Eloquent\Builder;

uses(TestCase::class);

beforeEach(function (): void {
    $panel = Filament::getPanel('tenancy');
    Filament::setCurrentPanel($panel);
});

it('can query a non-scoped resource when another resource registers a tenant scope on the same model', function (): void {
    $team = Team::factory()->create();

    $userInTenant = User::factory()->create();
    $userInTenant->teams()->attach($team);

    $userNotInTenant = User::factory()->create();

    $this->actingAs($userInTenant);
    Filament::setTenant($team);

    $panel = Filament::getCurrentOrDefaultPanel();
    TenantScopedUserResource::registerTenancyModelGlobalScope($panel);

    $results = NonTenantScopedUserResource::getEloquentQuery()->get();

    expect($results->pluck('id')->toArray())
        ->toContain($userInTenant->id)
        ->toContain($userNotInTenant->id);
});

it('can scope a resource to the current tenant', function (): void {
    $team = Team::factory()->create();

    $userInTenant = User::factory()->create();
    $userInTenant->teams()->attach($team);

    $userNotInTenant = User::factory()->create();

    $this->actingAs($userInTenant);
    Filament::setTenant($team);

    $panel = Filament::getCurrentOrDefaultPanel();
    TenantScopedUserResource::registerTenancyModelGlobalScope($panel);

    $results = TenantScopedUserResource::getEloquentQuery()->get();

    expect($results->pluck('id')->toArray())
        ->toContain($userInTenant->id)
        ->not->toContain($userNotInTenant->id);
});

it('scopes each resource sharing a model through its own tenant ownership relationship', function (bool $shouldRegisterLooserRelationshipFirst, string $panelId): void {
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();

    $owner = User::factory()->create();
    $owner->teams()->attach($team, ['role' => 'owner']);

    $member = User::factory()->create();
    $member->teams()->attach($team, ['role' => 'member']);
    $member->teams()->attach($otherTeam, ['role' => 'owner']);

    $otherOwner = User::factory()->create();
    $otherOwner->teams()->attach($otherTeam, ['role' => 'owner']);

    $resources = $shouldRegisterLooserRelationshipFirst
        ? [TenantScopedUserResource::class, OwnedTeamScopedUserResource::class]
        : [OwnedTeamScopedUserResource::class, TenantScopedUserResource::class];

    $panel = Panel::make()
        ->id($panelId)
        ->tenant(Team::class)
        ->resources($resources);

    Filament::setCurrentPanel($panel);
    Filament::setTenant($team);
    $panel->bootTenancy();

    $ownedUsersQuery = OwnedTeamScopedUserResource::getEloquentQuery();
    $usersQuery = TenantScopedUserResource::getEloquentQuery();

    expect($ownedUsersQuery->pluck('id')->all())->toBe([$owner->id])
        ->and($usersQuery->orderBy('id')->pluck('id')->all())->toBe([$owner->id, $member->id])
        ->and(OwnedTeamScopedUserResource::resolveRecordRouteBinding($owner->id))->toBeSameModel($owner)
        ->and(OwnedTeamScopedUserResource::resolveRecordRouteBinding($member->id))->toBeNull()
        ->and(OwnedTeamScopedUserResource::resolveRecordRouteBinding($otherOwner->id))->toBeNull()
        ->and(TenantScopedUserResource::resolveRecordRouteBinding($member->id))->toBeSameModel($member)
        ->and(TenantScopedUserResource::resolveRecordRouteBinding($otherOwner->id))->toBeNull();

    // Model queries retain the first registered resource's scope.
    expect(User::query()->orderBy('id')->pluck('id')->all())
        ->toBe($shouldRegisterLooserRelationshipFirst ? [$owner->id, $member->id] : [$owner->id]);

    Filament::setTenant($otherTeam);

    expect($ownedUsersQuery->orderBy('id')->pluck('id')->all())->toBe([$member->id, $otherOwner->id])
        ->and($usersQuery->pluck('id')->all())->toBe([$member->id, $otherOwner->id]);
})->with([
    'looser relationship first' => true,
    'stricter relationship first' => false,
])->with([
    'panel ID' => 'shared-model-tenancy',
    'panel ID containing a dot' => 'shared-model.tenancy',
]);

it('allows a resource override to remove the named tenant scope after calling `parent::getEloquentQuery()`', function (): void {
    $team = Team::factory()->create();
    $userNotInTenant = User::factory()->create();

    Filament::setTenant($team);
    TenantScopedUserResource::registerTenancyModelGlobalScope(Filament::getCurrentOrDefaultPanel());

    expect(OwnedTeamScopedUserResource::getEloquentQuery()->find($userNotInTenant->id))->toBeNull()
        ->and(UnscopedOwnedTeamUserResource::getEloquentQuery()->find($userNotInTenant->id))->toBeSameModel($userNotInTenant);
});

it('can register tenancy for a configured resource', function (): void {
    $panel = Panel::make()
        ->id('configured-resource-tenancy')
        ->tenant(Team::class)
        ->resources([
            ConfiguredTenantScopedUserResource::make(),
        ]);

    Filament::setCurrentPanel($panel);

    $team = Team::factory()->create();

    $userInTenant = ConfiguredTenantScopedUser::create([
        'name' => 'User in tenant',
        'email' => 'user-in-tenant@example.com',
        'password' => bcrypt('password'),
    ]);
    $userInTenant->teams()->attach($team);

    $userNotInTenant = ConfiguredTenantScopedUser::create([
        'name' => 'User not in tenant',
        'email' => 'user-not-in-tenant@example.com',
        'password' => bcrypt('password'),
    ]);

    Filament::setTenant($team);
    $panel->boot();

    $results = ConfiguredTenantScopedUserResource::getEloquentQuery()->get();

    expect($results->pluck('id')->toArray())
        ->toContain($userInTenant->id)
        ->not->toContain($userNotInTenant->id);

    $newUser = ConfiguredTenantScopedUser::create([
        'name' => 'New user',
        'email' => 'new-user@example.com',
        'password' => bcrypt('password'),
    ]);

    expect($team->users()->where('user_id', $newUser->id)->exists())->toBeTrue();
});

it('can create a model when multiple resources observe tenancy model creation on the same model', function (): void {
    $adminUser = User::factory()->create();
    $team = Team::factory()->create();

    $this->actingAs($adminUser);
    Filament::setTenant($team);

    $panel = Filament::getCurrentOrDefaultPanel();
    TenantScopedUserResource::observeTenancyModelCreation($panel);
    TenantScopedUserResource::observeTenancyModelCreation($panel);

    $newUser = User::create([
        'name' => 'Test User',
        'email' => 'test-' . uniqid() . '@example.com',
        'password' => bcrypt('password'),
    ]);

    $pivotCount = $team->users()->where('user_id', $newUser->id)->count();

    expect($pivotCount)->toBe(1);
});

it('can create a record whose tenant ownership relationship is a `HasOneThrough`', function (): void {
    $team = Team::factory()->create();
    $author = User::factory()->create(['team_id' => $team->getKey()]);

    $this->actingAs($author);
    Filament::setTenant($team);

    HasOneThroughOwnedPostResource::observeTenancyModelCreation(Filament::getCurrentOrDefaultPanel());

    $post = Post::factory()->create(['author_id' => $author->getKey()]);

    expect($post->teamThroughAuthor)->toBeSameModel($team);
});

it('can scope a resource to the current tenant through a `HasOneThrough` ownership relationship', function (): void {
    $team = Team::factory()->create();
    $authorInTenant = User::factory()->create(['team_id' => $team->getKey()]);
    $authorNotInTenant = User::factory()->create(['team_id' => Team::factory()->create()->getKey()]);

    $postInTenant = Post::factory()->create(['author_id' => $authorInTenant->getKey()]);
    $postNotInTenant = Post::factory()->create(['author_id' => $authorNotInTenant->getKey()]);

    $this->actingAs($authorInTenant);
    Filament::setTenant($team);

    HasOneThroughOwnedPostResource::registerTenancyModelGlobalScope(Filament::getCurrentOrDefaultPanel());

    $results = HasOneThroughOwnedPostResource::getEloquentQuery()->get();

    expect($results->pluck('id')->toArray())
        ->toContain($postInTenant->getKey())
        ->not->toContain($postNotInTenant->getKey());
});

class OwnedTeamScopedUserResource extends TenantScopedUserResource
{
    protected static ?string $tenantOwnershipRelationshipName = 'ownedTeams';
}

class UnscopedOwnedTeamUserResource extends OwnedTeamScopedUserResource
{
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScope(Filament::getCurrentOrDefaultPanel()->getTenancyScopeName());
    }
}
