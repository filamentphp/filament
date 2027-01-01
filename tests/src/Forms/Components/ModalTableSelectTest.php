<?php

namespace Filament\Tests\Forms\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\ModalTableSelect;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\Company;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\PostWithStringKey;
use Filament\Tests\Fixtures\Models\Profile;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Models\UserWithEnumTeam;
use Filament\Tests\Fixtures\Models\UserWithStringKeyPosts;
use Filament\Tests\Fixtures\Tables\CompaniesTable;
use Filament\Tests\Fixtures\Tables\PostsTable;
use Filament\Tests\Fixtures\Tables\TeamsTable;
use Filament\Tests\Fixtures\Tables\UsersTable;
use Filament\Tests\TestCase;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use LogicException;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('multiple', function (): void {
    it('defaults `isMultiple()` to `false`', function (): void {
        $select = ModalTableSelect::make('team_id');

        expect($select->isMultiple())->toBeFalse();
    });

    it('can set `multiple()`', function (): void {
        $select = ModalTableSelect::make('teams')->multiple();

        expect($select->isMultiple())->toBeTrue();
    });

    it('can set `multiple()` with a `Closure`', function (): void {
        $select = ModalTableSelect::make('teams')
            ->multiple(static fn (): bool => true);

        expect($select->isMultiple())->toBeTrue();
    });
});

describe('badges', function (): void {
    it('defaults `hasBadges()` to `false` when not multiple', function (): void {
        $select = ModalTableSelect::make('team_id');

        expect($select->hasBadges())->toBeFalse();
    });

    it('defaults `hasBadges()` to `true` when multiple', function (): void {
        $select = ModalTableSelect::make('teams')->multiple();

        expect($select->hasBadges())->toBeTrue();
    });

    it('can set `badge()` explicitly', function (): void {
        $select = ModalTableSelect::make('team_id')->badge();

        expect($select->hasBadges())->toBeTrue();
    });

    it('can set `badge()` with a `Closure`', function (): void {
        $select = ModalTableSelect::make('team_id')
            ->badge(static fn (): bool => true);

        expect($select->hasBadges())->toBeTrue();
    });

    it('returns `null` for `getBadgeColor()` by default', function (): void {
        $select = ModalTableSelect::make('teams');

        expect($select->getBadgeColor())->toBeNull();
    });

    it('can set `badgeColor()`', function (): void {
        $select = ModalTableSelect::make('teams')
            ->badgeColor('success');

        expect($select->getBadgeColor())->toBe('success');
    });

    it('can set `badgeColor()` with a `Closure`', function (): void {
        $select = ModalTableSelect::make('teams')
            ->badgeColor(static fn (): string => 'danger');

        expect($select->getBadgeColor())->toBe('danger');
    });
});

describe('table configuration', function (): void {
    it('throws `LogicException` for `getTableConfiguration()` when not set', function (): void {
        $select = ModalTableSelect::make('team_id');

        $select->getTableConfiguration();
    })->throws(LogicException::class);

    it('can set `tableConfiguration()`', function (): void {
        $select = ModalTableSelect::make('team_id')
            ->tableConfiguration(TeamsTable::class);

        expect($select->getTableConfiguration())->toBe(TeamsTable::class);
    });

    it('can set `tableConfiguration()` with a `Closure`', function (): void {
        $select = ModalTableSelect::make('team_id')
            ->tableConfiguration(static fn (): string => TeamsTable::class);

        expect($select->getTableConfiguration())->toBe(TeamsTable::class);
    });
});

describe('table arguments', function (): void {
    it('returns empty array for `getTableArguments()` by default', function (): void {
        $select = ModalTableSelect::make('team_id');

        expect($select->getTableArguments())->toBe([]);
    });

    it('can set `tableArguments()`', function (): void {
        $select = ModalTableSelect::make('team_id')
            ->tableArguments(['showArchived' => true]);

        expect($select->getTableArguments())->toBe(['showArchived' => true]);
    });

    it('can set `tableArguments()` with a `Closure`', function (): void {
        $select = ModalTableSelect::make('team_id')
            ->tableArguments(static fn (): array => ['filter' => 'active']);

        expect($select->getTableArguments())->toBe(['filter' => 'active']);
    });
});

describe('relationship metadata', function (): void {
    it('returns `false` for `hasRelationship()` by default', function (): void {
        $select = ModalTableSelect::make('team_id');

        expect($select->hasRelationship())->toBeFalse();
    });

    it('returns `true` for `hasRelationship()` after `relationship()` is called', function (): void {
        $select = ModalTableSelect::make('team_id')
            ->relationship('team', 'name');

        expect($select->hasRelationship())->toBeTrue();
    });

    it('returns `null` for `getRelationshipName()` by default', function (): void {
        $select = ModalTableSelect::make('team_id');

        expect($select->getRelationshipName())->toBeNull();
    });

    it('uses field name when `relationship()` name is `null`', function (): void {
        $select = ModalTableSelect::make('teams')
            ->relationship(titleAttribute: 'name');

        expect($select->getRelationshipName())->toBe('teams');
    });

    it('returns `null` for `getRelationshipTitleAttribute()` by default', function (): void {
        $select = ModalTableSelect::make('team_id');

        expect($select->getRelationshipTitleAttribute())->toBeNull();
    });

    it('returns title attribute from `getRelationshipTitleAttribute()` when set', function (): void {
        $select = ModalTableSelect::make('team_id')
            ->relationship('team', 'name');

        expect($select->getRelationshipTitleAttribute())->toBe('name');
    });

    it('returns `false` for `hasOptionLabelFromRecordUsingCallback()` by default', function (): void {
        $select = ModalTableSelect::make('team_id');

        expect($select->hasOptionLabelFromRecordUsingCallback())->toBeFalse();
    });

    it('returns `true` for `hasOptionLabelFromRecordUsingCallback()` when set', function (): void {
        $select = ModalTableSelect::make('team_id')
            ->getOptionLabelFromRecordUsing(static fn (Team $record): string => $record->name);

        expect($select->hasOptionLabelFromRecordUsingCallback())->toBeTrue();
    });
});

describe('action modifier', function (): void {
    it('can modify select action via `selectAction()` callback', function (): void {
        $user = User::factory()->create();

        livewire(ModalTableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (ModalTableSelect $select): bool {
                $select->selectAction(static fn ($action) => $action->label('Choose'));

                $action = $select->getSelectAction();

                expect($action->getLabel())->toBe('Choose');

                return true;
            });
    });
});

describe('select action', function (): void {
    it('does not provide the `select` action while the field is disabled', function (bool $isSchemaDisabled, bool $isParentDisabled, bool $isFieldDisabled): void {
        $select = ModalTableSelect::make('team_id')
            ->tableConfiguration(TeamsTable::class)
            ->disabled($isFieldDisabled);

        Schema::make(Livewire::make())
            ->statePath('data')
            ->disabled($isSchemaDisabled)
            ->components([Group::make([$select])->disabled($isParentDisabled)])
            ->getFlatFields();

        expect($select->getAction('select'))->{($isSchemaDisabled || $isParentDisabled || $isFieldDisabled) ? 'toBeNull' : 'not'}->toBeNull();
    })->with([
        'enabled' => [false, false, false],
        'disabled schema' => [true, false, false],
        'disabled parent' => [false, true, false],
        'disabled field' => [false, false, true],
    ]);

    it('does not change the state of a disabled field through the `select` action', function (): void {
        $user = User::factory()->create();

        livewire(DisabledModalTableSelect::class)
            ->call('mountAction', 'select', [], ['schemaComponent' => 'form.author_id'])
            ->set('mountedActions.0.data.selection', $user->getKey())
            ->call('callMountedAction')
            ->assertSet('data.author_id', null);
    });

    it('renders after an action enables the field while its actions were provided disabled', function (): void {
        livewire(ModalTableSelectEnabledByAction::class)
            ->call('mountAction', 'unlock', [], ['schemaComponent' => 'form.author_id'])
            ->assertSet('data.is_locked', false)
            ->assertSuccessful();
    });
});

describe('eager loading', function (): void {
    it('can load state from a `BelongsToMany` relationship using eager loaded data without additional queries', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('teams'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(ModalTableSelectWithBelongsToManyRelationship::class, ['record' => $freshUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('teams');
        expect($eagerUser->relationLoaded('teams'))->toBeTrue();

        DB::flushQueryLog();

        livewire(ModalTableSelectWithBelongsToManyRelationship::class, ['record' => $eagerUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(2, "Expected to save 2 queries with eager loading, but saved {$queriesSaved}");
    });

    it('does not use eager loaded data when `modifyQueryUsing()` is set', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('teams'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(ModalTableSelectWithBelongsToManyRelationshipAndModifyQuery::class, ['record' => $freshUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('teams');
        expect($eagerUser->relationLoaded('teams'))->toBeTrue();

        DB::flushQueryLog();

        livewire(ModalTableSelectWithBelongsToManyRelationshipAndModifyQuery::class, ['record' => $eagerUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($queriesWithEagerLoading)->toBe($queriesWithoutEagerLoading);
    });

    it('can load state from a `BelongsTo` relationship using eager loaded data without additional queries', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('team'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(ModalTableSelectWithBelongsToRelationship::class, ['record' => $freshUser])
            ->assertSchemaStateSet([
                'team_id' => (string) $team->id,
            ]);

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('team');
        expect($eagerUser->relationLoaded('team'))->toBeTrue();

        DB::flushQueryLog();

        livewire(ModalTableSelectWithBelongsToRelationship::class, ['record' => $eagerUser])
            ->assertSchemaStateSet([
                'team_id' => (string) $team->id,
            ]);

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(2, "Expected to save 2 queries with eager loading, but saved {$queriesSaved}");
    });

    it('can load state from a `HasMany` relationship using eager loaded data without additional queries', function (): void {
        $user = User::factory()->create();
        $posts = Post::factory()->count(3)->create(['author_id' => $user->id]);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('posts'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(ModalTableSelectWithHasManyRelationship::class, ['record' => $freshUser])
            ->assertSchemaStateSet(function (array $state) use ($posts): array {
                expect(collect($state['posts'])->sort()->values()->all())
                    ->toBe($posts->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('posts');
        expect($eagerUser->relationLoaded('posts'))->toBeTrue();

        DB::flushQueryLog();

        livewire(ModalTableSelectWithHasManyRelationship::class, ['record' => $eagerUser])
            ->assertSchemaStateSet(function (array $state) use ($posts): array {
                expect(collect($state['posts'])->sort()->values()->all())
                    ->toBe($posts->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(2, "Expected to save 2 queries with eager loading, but saved {$queriesSaved}");
    });

    it('can load state from a `BelongsToMany` relationship inside a `Repeater` using eager loaded data without additional queries', function (): void {
        $undoRepeaterFake = Repeater::fake();

        $company = Company::factory()->create();
        $teams = Team::factory()->count(2)->create(['company_id' => $company->id]);
        $users = User::factory()->count(3)->create();

        foreach ($teams as $team) {
            $team->users()->attach($users);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(RepeaterWithModalTableSelectBelongsToManyRelationship::class, ['record' => $company->fresh()])
            ->assertSchemaStateSet(function (array $state) use ($users): array {
                expect($state['teams'])->toHaveCount(2);

                foreach ($state['teams'] as $teamState) {
                    expect(collect($teamState['users'])->sort()->values()->all())
                        ->toBe($users->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());
                }

                return [];
            });

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        DB::flushQueryLog();

        livewire(RepeaterWithModalTableSelectBelongsToManyRelationshipEagerLoaded::class, ['record' => $company->fresh()])
            ->assertSchemaStateSet(function (array $state) use ($users): array {
                expect($state['teams'])->toHaveCount(2);

                foreach ($state['teams'] as $teamState) {
                    expect(collect($teamState['users'])->sort()->values()->all())
                        ->toBe($users->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());
                }

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(3, "Expected to save 3 queries with eager loading, but saved {$queriesSaved}");

        $undoRepeaterFake();
    });
});

describe('scope enforcement', function (): void {
    it('rejects out-of-scope IDs in a multi `BelongsToMany` select when `modifyQueryUsing()` excludes them', function (): void {
        $user = User::factory()->create();
        $inScopeTeam = Team::factory()->create(['name' => 'Active Team']);
        $outOfScopeTeam = Team::factory()->create(['name' => 'Inactive Team']);

        livewire(ModalTableSelectWithFilteredBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => [(string) $inScopeTeam->id, (string) $outOfScopeTeam->id]])
            ->call('save')
            ->assertHasFormErrors();

        expect(DB::table('team_user')->where('user_id', $user->id)->where('team_id', $outOfScopeTeam->id)->exists())->toBeFalse();
        expect(DB::table('team_user')->where('user_id', $user->id)->where('team_id', $inScopeTeam->id)->exists())->toBeFalse();
    });

    it('rejects out-of-scope IDs in a single `BelongsTo` select when `modifyQueryUsing()` excludes them', function (): void {
        $inScopeTeam = Team::factory()->create(['name' => 'Active Team']);
        $outOfScopeTeam = Team::factory()->create(['name' => 'Inactive Team']);
        $user = User::factory()->create(['team_id' => $inScopeTeam->id]);

        livewire(ModalTableSelectWithFilteredBelongsToRelationship::class, ['record' => $user])
            ->fillForm(['team_id' => (string) $outOfScopeTeam->id])
            ->call('save')
            ->assertHasFormErrors(['team_id']);

        expect($user->fresh()->team_id)->toBe($inScopeTeam->id);
    });

    it('rejects a relationship record whose canonical key differs from the submitted state', function (string $modifier, bool $usesCustomLabel): void {
        $allowed = Team::factory()->create(['name' => 'Allowed']);
        $excluded = Team::factory()->create(['name' => 'Excluded']);

        Schema::make(Livewire::make())
            ->model(User::class)
            ->statePath('data')
            ->components([
                $select = ModalTableSelect::make('team_id')
                    ->relationship('team', 'name', modifyQueryUsing: match ($modifier) {
                        'orWhere' => static fn (Builder $query, ?string $search): Builder => $query->where('name', 'Missing')->orWhere('name', 'Allowed'),
                        'replacement' => static fn (): Builder => Team::query()->where('name', 'Allowed'),
                        'coercion' => null,
                    })
                    ->getOptionLabelFromRecordUsing($usesCustomLabel ? static fn (Team $record): string => "Team: {$record->name}" : null),
            ])
            ->fill(['team_id' => (string) $allowed->getKey()]);

        expect($select->getOptionLabel(withDefault: false))->toBe($usesCustomLabel ? 'Team: Allowed' : 'Allowed');
        expect(validator(['team_id' => $select->getState()], ['team_id' => $select->getValidationRules()])->passes())->toBeTrue();

        $select->state($modifier === 'coercion' ? "0{$allowed->getKey()}" : (string) $excluded->getKey());

        $validator = validator(['team_id' => $select->getState()], ['team_id' => $select->getValidationRules()]);
        expect($validator->fails())->toBeTrue()
            ->and($validator->failed())->toHaveKey('team_id.In');
        expect($select->getSelectedRecord())->toBeNull()
            ->and($select->getOptionLabel(withDefault: false))->toBeNull();
    })->with(['orWhere', 'replacement', 'coercion'])->with([false, true]);

    it('can resolve and validate a relationship option with an enum-cast related key', function (bool $isRelationshipLoaded): void {
        Team::factory()->create(['company_id' => 1, 'name' => 'News']);
        $model = $isRelationshipLoaded
            ? UserWithEnumTeam::findOrFail(User::factory()->create()->getKey())->fill(['team_id' => 1])->load('team')
            : UserWithEnumTeam::class;

        Schema::make(Livewire::make())
            ->model($model)
            ->statePath('data')
            ->components([
                $select = ModalTableSelect::make('team_id')->relationship('team', 'name'),
            ])
            ->fill(['team_id' => '1']);

        expect($select->getOptionLabel(withDefault: false))->toBe('News');
        expect(validator(['team_id' => $select->getState()], ['team_id' => $select->getValidationRules()])->passes())->toBeTrue();

        $select->state('01');

        $validator = validator(['team_id' => $select->getState()], ['team_id' => $select->getValidationRules()]);
        expect($validator->fails())->toBeTrue()
            ->and($validator->failed())->toHaveKey('team_id.In');
        expect($select->getOptionLabel(withDefault: false))->toBeNull();
    })->with([false, true]);

    it('revalidates a cached single relationship record after the state changes', function (): void {
        $inScopeTeam = Team::factory()->create(['name' => 'Active Team']);
        $outOfScopeTeam = Team::factory()->create(['name' => 'Inactive Team']);
        $user = User::factory()->create(['team_id' => $inScopeTeam->id]);

        livewire(ModalTableSelectWithFilteredBelongsToRelationship::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (ModalTableSelect $component) use ($inScopeTeam, $outOfScopeTeam): bool {
                expect($component->getSelectedRecord()?->is($inScopeTeam))->toBeTrue();

                $component->state((string) $outOfScopeTeam->id);

                expect($component->getInValidationRuleValues())->toBe([]);

                return true;
            });
    });

    it('revalidates a cached single relationship record after its query scope changes', function (): void {
        $team = Team::factory()->create(['name' => 'Active Team']);
        $user = User::factory()->create(['team_id' => $team->id]);

        livewire(ModalTableSelectWithFilteredBelongsToRelationship::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (ModalTableSelect $component) use ($team): bool {
                expect($component->getSelectedRecord()?->is($team))->toBeTrue();

                $team->update(['name' => 'Inactive Team']);

                expect($component->getInValidationRuleValues())->toBe([]);

                return true;
            });
    });

    it('reapplies global scopes to an eager-loaded `BelongsTo` relationship during validation', function (): void {
        $globalScopes = Team::getAllGlobalScopes();

        try {
            Team::addGlobalScope('name', static fn (Builder $query): Builder => $query->where('name', 'like', 'Alpha%'));

            $team = Team::factory()->create(['name' => 'Alpha Team']);
            $user = User::factory()->create(['team_id' => $team->getKey()])->load('team');

            livewire(ModalTableSelectWithBelongsToRelationship::class, ['record' => $user])
                ->assertFormComponentExists('team_id', function (ModalTableSelect $component) use ($team): bool {
                    expect($component->getSelectedRecord()?->is($team))->toBeTrue();

                    $team->update(['name' => 'Beta Team']);

                    expect($component->getInValidationRuleValues())->toBe([]);

                    return true;
                });
        } finally {
            Team::setAllGlobalScopes($globalScopes);
        }
    });

    it('reapplies global scopes to an eager-loaded `BelongsToMany` relationship during validation', function (): void {
        $globalScopes = Team::getAllGlobalScopes();

        try {
            Team::addGlobalScope('name', static fn (Builder $query): Builder => $query->where('name', 'like', 'Alpha%'));

            $team = Team::factory()->create(['name' => 'Alpha Team']);
            $user = User::factory()->create();
            $user->teams()->attach($team);
            $user->load('teams');

            livewire(ModalTableSelectWithBelongsToManyRelationship::class, ['record' => $user])
                ->assertFormComponentExists('teams', function (ModalTableSelect $component) use ($team): bool {
                    expect($component->getOptionLabels(withDefaults: false))->toHaveKey($team->getKey());

                    $team->update(['name' => 'Beta Team']);

                    expect($component->getInValidationRuleValues())->toBe([]);

                    return true;
                });
        } finally {
            Team::setAllGlobalScopes($globalScopes);
        }
    });

    it('rejects out-of-scope IDs in a `HasMany` select when `modifyQueryUsing()` excludes them', function (): void {
        $user = User::factory()->create();
        $inScopePost = Post::factory()->create(['author_id' => null, 'is_published' => true]);
        $outOfScopePost = Post::factory()->create(['author_id' => null, 'is_published' => false]);

        livewire(ModalTableSelectWithFilteredHasManyRelationship::class, ['record' => $user])
            ->fillForm(['posts' => [(string) $inScopePost->id, (string) $outOfScopePost->id]])
            ->call('save')
            ->assertHasFormErrors();

        expect($outOfScopePost->fresh()->author_id)->toBeNull();
        expect($inScopePost->fresh()->author_id)->toBeNull();
    });

    it('only loads records included by `modifyQueryUsing()` into the state of a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        $publishedPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => true]);
        Post::factory()->create(['author_id' => $user->id, 'is_published' => false]);

        livewire(ModalTableSelectWithFilteredHasManyRelationship::class, ['record' => $user])
            ->assertSchemaStateSet(['posts' => [(string) $publishedPost->id]])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('shows an error on the field when a selected record is invalid', function (): void {
        $user = User::factory()->create();
        $publishedPost = Post::factory()->create(['is_published' => true]);
        $draftPost = Post::factory()->create(['is_published' => false]);

        livewire(ModalTableSelectWithFilteredHasManyRelationship::class, ['record' => $user])
            ->fillForm(['posts' => [(string) $publishedPost->id, (string) $draftPost->id]])
            ->call('save')
            ->assertSee('The selected posts is invalid.');
    });

    it('rejects nonempty client state discarded before saving a single relationship', function (mixed $state): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        ModalTableSelect::configureUsing(
            static fn (ModalTableSelect $component) => $component->required(),
            during: fn () => livewire(ModalTableSelectWithBelongsToRelationship::class, ['record' => $user])
                ->set('data.team_id', $state)
                ->call('save')
                ->assertHasFormErrors(['team_id' => ['prohibited']])
                ->assertSet('record.team_id', $team->id),
        );
    })->with([
        'array' => [['invalid']],
        'false' => [false],
    ]);

    it('rejects discarded client state before detaching a multiple relationship', function (array $state): void {
        $team = Team::factory()->create();
        $user = User::factory()->create();
        $user->teams()->attach($team);

        livewire(ModalTableSelectWithBelongsToManyRelationship::class, ['record' => $user])
            ->set('data.teams', $state)
            ->call('save')
            ->assertHasFormErrors(['teams' => ['prohibited']]);

        expect($user->fresh()->teams->modelKeys())->toBe([$team->id]);
    })->with([
        'nested array' => [[['invalid']]],
        'blank string' => [['']],
        'whitespace string' => [['   ']],
    ]);

    it('rejects non-array client state before saving a multiple relationship', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create();
        $user->teams()->attach($team);

        foreach ([(string) $team->id, json_encode([(string) $team->id]), false, 0] as $state) {
            livewire(ModalTableSelectWithBelongsToManyRelationship::class, ['record' => $user])
                ->set('data.teams', $state)
                ->call('save')
                ->assertHasFormErrors(['teams' => ['array']]);

            expect($user->fresh()->teams->modelKeys())->toBe([$team->id]);
        }
    });
});

describe('option labels', function (): void {
    it('can get `getOptionLabel()` from `BelongsTo` relationship', function (): void {
        $team = Team::factory()->create(['name' => 'Test Team']);
        $user = User::factory()->create(['team_id' => $team->id]);

        livewire(ModalTableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (ModalTableSelect $select) use ($team): bool {
                expect($select->getOptionLabel())->toBe($team->name);

                return true;
            });
    });

    it('can get `getOptionLabels()` from `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();
        $user->teams()->attach($teams);

        livewire(ModalTableSelectWithBelongsToManyRelationship::class, ['record' => $user])
            ->assertFormComponentExists('teams', function (ModalTableSelect $select) use ($teams): bool {
                $labels = $select->getOptionLabels();

                expect($labels)->toHaveCount(2);
                expect(array_values($labels))->toContain($teams[0]->name);
                expect(array_values($labels))->toContain($teams[1]->name);

                return true;
            });
    });

    it('can get `getOptionLabels()` from `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        $posts = Post::factory()->count(2)->create(['author_id' => $user->id]);

        livewire(ModalTableSelectWithHasManyRelationship::class, ['record' => $user])
            ->assertFormComponentExists('posts', function (ModalTableSelect $select) use ($posts): bool {
                $labels = $select->getOptionLabels();

                expect($labels)->toHaveCount(2);
                expect(array_values($labels))->toContain($posts[0]->title);
                expect(array_values($labels))->toContain($posts[1]->title);

                return true;
            });
    });

    it('can use `getOptionLabelFromRecordUsing()` for custom `BelongsTo` labels', function (): void {
        $team = Team::factory()->create(['name' => 'Engineering']);
        $user = User::factory()->create(['team_id' => $team->id]);

        livewire(ModalTableSelectWithCustomBelongsToLabel::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (ModalTableSelect $select) use ($team): bool {
                expect($select->getOptionLabel())->toBe("Team: {$team->name}");

                return true;
            });
    });

    it('can use `getOptionLabelFromRecordUsing()` for custom `BelongsToMany` labels', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();
        $user->teams()->attach($teams);

        livewire(ModalTableSelectWithCustomBelongsToManyLabels::class, ['record' => $user])
            ->assertFormComponentExists('teams', function (ModalTableSelect $select) use ($teams): bool {
                $labels = $select->getOptionLabels();

                expect($labels)->toHaveCount(2);
                expect(array_values($labels))->toContain("Team: {$teams[0]->name}");
                expect(array_values($labels))->toContain("Team: {$teams[1]->name}");

                return true;
            });
    });

    it('can use `getOptionLabelFromRecordUsing()` for custom `HasMany` labels', function (): void {
        $user = User::factory()->create();
        $posts = Post::factory()->count(2)->create(['author_id' => $user->id]);

        livewire(ModalTableSelectWithCustomHasManyLabels::class, ['record' => $user])
            ->assertFormComponentExists('posts', function (ModalTableSelect $select) use ($posts): bool {
                $labels = $select->getOptionLabels();

                expect($labels)->toHaveCount(2);
                expect(array_values($labels))->toContain("Post: {$posts[0]->title}");
                expect(array_values($labels))->toContain("Post: {$posts[1]->title}");

                return true;
            });
    });

    it('returns `null` for `getOptionLabel()` when no record is selected', function (): void {
        $user = User::factory()->create(['team_id' => null]);

        livewire(ModalTableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (ModalTableSelect $select): bool {
                expect($select->getOptionLabel(withDefault: false))->toBeNull();

                return true;
            });
    });

    it('returns empty array for `getOptionLabels()` when no records are selected', function (): void {
        $user = User::factory()->create();

        livewire(ModalTableSelectWithBelongsToManyRelationship::class, ['record' => $user])
            ->assertFormComponentExists('teams', function (ModalTableSelect $select): bool {
                expect($select->getOptionLabels())->toBe([]);

                return true;
            });
    });
});

describe('`hasInValidationOnMultipleValues()` logic', function (): void {
    it('returns `false` when not multiple', function (): void {
        $select = ModalTableSelect::make('team_id');

        expect($select->hasInValidationOnMultipleValues())->toBeFalse();
    });

    it('returns `true` when multiple', function (): void {
        $select = ModalTableSelect::make('teams')->multiple();

        expect($select->hasInValidationOnMultipleValues())->toBeTrue();
    });
});

describe('saving `BelongsToMany` relationships', function (): void {
    it('can save selected options to a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();

        livewire(ModalTableSelectWithBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => $teams->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(3);
    });

    it('can detach removed options from a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        livewire(ModalTableSelectWithBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => $teams->take(1)->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(1);
    });

    it('can save with `pivotData()` using `syncWithPivotValues()`', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();

        livewire(ModalTableSelectWithBelongsToManyPivotData::class, ['record' => $user])
            ->fillForm(['teams' => $teams->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        $pivotRows = DB::table('team_user')->where('user_id', $user->id)->get();

        expect($pivotRows)->toHaveCount(2);
        expect($pivotRows->first()->role)->toBe('viewer');
        expect($pivotRows->last()->role)->toBe('viewer');
    });

    it('invalidates the cached `BelongsToMany` relationship after save so a subsequent reload does not re-attach detached rows', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();
        $user->teams()->attach($teams);

        $component = livewire(ModalTableSelectWithEagerLoadedBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => []])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(0)
            ->and($component->instance()->data['teams'])->toBe([]);

        $component->call('save');

        expect($user->fresh()->teams)->toHaveCount(0);
    });
});

describe('saving `BelongsTo` relationships', function (): void {
    it('dehydrates the selected `BelongsTo` ID for model save', function (): void {
        $user = User::factory()->create(['team_id' => null]);
        $team = Team::factory()->create();

        livewire(ModalTableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->fillForm(['team_id' => (string) $team->id])
            ->assertFormComponentExists('team_id', function (ModalTableSelect $select) use ($team): bool {
                expect($select->getContainer()->getState()['team_id'])->toBe($team->getKey());

                return true;
            });
    });
});

describe('saving `HasMany` relationships', function (): void {
    it('can save selected options to a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        $posts = Post::factory()->count(3)->create();

        livewire(ModalTableSelectWithHasManyRelationship::class, ['record' => $user])
            ->fillForm(['posts' => $posts->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        expect($user->fresh()->posts)->toHaveCount(3);
    });

    it('can detach removed options from a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        $posts = Post::factory()->count(3)->create(['author_id' => $user->id]);

        livewire(ModalTableSelectWithHasManyRelationship::class, ['record' => $user])
            ->fillForm(['posts' => $posts->take(1)->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        expect($user->fresh()->posts)->toHaveCount(1);
    });
});

describe('loading relationships', function (): void {
    afterEach(function (): void {
        ModalTableSelectWithBelongsToRelationshipAndModifyQuery::$onModify = null;
        ModalTableSelectWithBelongsToManyRelationshipAndModifyQueryThatCounts::$onModify = null;
    });

    it('returns early from `fillStateFromRelationship()` when state is already filled', function (): void {
        $teamA = Team::factory()->create();
        $teamB = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $teamA->id]);

        livewire(ModalTableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (ModalTableSelect $component) use ($teamB): bool {
                $component->state((string) $teamB->id);
                $component->fillStateFromRelationship();

                expect((string) $component->getState())->toBe((string) $teamB->id);

                return true;
            });
    });

    it('loads state from a `HasOne` relationship', function (): void {
        $user = User::factory()->create();
        $publishedPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => true]);

        livewire(ModalTableSelectWithHasOneRelationship::class, ['record' => $user])
            ->assertSchemaStateSet([
                'publishedPost' => (string) $publishedPost->id,
            ]);
    });

    it('loads state from a `BelongsToThrough` relationship', function (): void {
        $company = Company::factory()->create();
        $team = Team::factory()->create(['company_id' => $company->id]);
        $user = User::factory()->create(['team_id' => $team->id]);

        livewire(ModalTableSelectWithBelongsToThroughRelationship::class, ['record' => $user])
            ->assertSchemaStateSet([
                'company' => (string) $company->id,
            ]);
    });

    it('loads state from a `HasManyThrough` relationship', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $posts = Post::factory()->count(2)->create(['author_id' => $user->id]);

        livewire(ModalTableSelectWithHasManyThroughRelationship::class, ['record' => $team])
            ->assertSchemaStateSet(function (array $state) use ($posts): array {
                expect(collect($state['posts'])->sort()->values()->all())
                    ->toBe($posts->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });
    });

    it('loads state from a `HasOneThrough` relationship', function (bool $isMultiple): void {
        Team::factory()->count(2)->create();

        $team = Team::factory()->create();
        $author = User::factory()->create(['team_id' => $team->id]);
        $post = Post::factory()->create(['author_id' => $author->id]);

        Schema::make(Livewire::make())
            ->model($post)
            ->statePath('data')
            ->components([
                $select = ModalTableSelect::make('teamThroughAuthor')
                    ->relationship('teamThroughAuthor', 'name')
                    ->tableConfiguration(TeamsTable::class)
                    ->multiple($isMultiple),
            ])
            ->fill([]);

        expect($select->getState())->toEqual($isMultiple ? [$team->id] : $team->id);
    })->with(['single' => false, 'multiple' => true]);

    it('applies `modifyQueryUsing()` inside `getSelectedRecord()`', function (): void {
        $teams = Team::factory()->count(2)->create();
        $user = User::factory()->create(['team_id' => $teams->first()->id]);

        $modifyCallCount = 0;
        ModalTableSelectWithBelongsToRelationshipAndModifyQuery::$onModify = static function () use (&$modifyCallCount): void {
            $modifyCallCount++;
        };

        livewire(ModalTableSelectWithBelongsToRelationshipAndModifyQuery::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (ModalTableSelect $component) use ($teams): bool {
                $record = $component->getSelectedRecord();
                expect($record?->id)->toBe($teams->first()->id);

                return true;
            });

        expect($modifyCallCount)->toBeGreaterThan(0);
    });

    it('applies `modifyQueryUsing()` inside `getOptionLabels()`', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();
        $user->teams()->attach($teams);

        $modifyCallCount = 0;
        ModalTableSelectWithBelongsToManyRelationshipAndModifyQueryThatCounts::$onModify = static function () use (&$modifyCallCount): void {
            $modifyCallCount++;
        };

        livewire(ModalTableSelectWithBelongsToManyRelationshipAndModifyQueryThatCounts::class, ['record' => $user])
            ->assertFormComponentExists('teams', function (ModalTableSelect $component): bool {
                $component->getOptionLabels();

                return true;
            });

        expect($modifyCallCount)->toBeGreaterThan(0);
    });

});

describe('saving relationships', function (): void {
    afterEach(function (): void {
        ModalTableSelectWithHasManyRelationshipAndModifyQuery::$onModify = null;
    });

    it('only updates the selected and deselected records when saving a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        [$keptPost, $deselectedPost] = Post::factory()->count(2)->create(['author_id' => $user->id, 'updated_at' => '2025-01-01 00:00:00']);
        $otherAuthorPost = Post::factory()->create(['updated_at' => '2025-01-01 00:00:00']);

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $select = ModalTableSelect::make('posts')
                    ->relationship('posts', 'title')
                    ->tableConfiguration(PostsTable::class)
                    ->multiple(),
            ])
            ->fill([]);

        $select->state([(string) $keptPost->id, (string) $otherAuthorPost->id]);
        $select->saveStateToRelationship();

        expect($keptPost->fresh())
            ->author_id->toBe($user->id)
            ->updated_at->toDateString()->toBe('2025-01-01')
            ->and($deselectedPost->fresh()->author_id)->toBeNull()
            ->and($otherAuthorPost->fresh())
            ->author_id->toBe($user->id)
            ->updated_at->toDateString()->not->toBe('2025-01-01');
    });

    it('can save an unchanged `HasOne` relationship when its foreign key is required', function (): void {
        $profile = Profile::factory()->create();

        Schema::make(Livewire::make())
            ->model($profile->user)
            ->statePath('data')
            ->components([
                $select = ModalTableSelect::make('profile')
                    ->relationship('profile', 'bio'),
            ])
            ->fill([]);

        $select->saveStateToRelationship();

        expect($profile->fresh()->user)->toBeSameModel($profile->user);
    });

    it('loads and saves a `HasMany` relationship by the key of the related model', function (bool $isEagerLoaded): void {
        $user = UserWithStringKeyPosts::findOrFail(User::factory()->create()->getKey());
        $existingPost = Post::factory()->create(['author_id' => $user->id, 'title' => 'Existing post']);
        $orphanPost = Post::factory()->create(['author_id' => null, 'title' => 'Orphan post']);

        if ($isEagerLoaded) {
            $user->load('posts');
        }

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $select = ModalTableSelect::make('posts')
                    ->relationship('posts', 'title')
                    ->multiple(),
            ])
            ->fill([]);

        expect($select->getState())->toBe(['Existing post']);

        $select->state(['Orphan post']);
        $select->saveStateToRelationship();

        expect($existingPost->fresh()->author_id)->toBeNull()
            ->and($orphanPost->fresh()->author_id)->toBe($user->id);
    })->with(['lazy loaded' => false, 'eager loaded' => true]);

    it('loads and saves a `HasOne` relationship by the key of the related model', function (bool $isEagerLoaded): void {
        User::resolveRelationUsing('postWithStringKey', static fn (User $user): HasOne => $user->hasOne(PostWithStringKey::class, 'author_id'));

        $user = User::factory()->create();
        $existingPost = Post::factory()->create(['author_id' => $user->id, 'title' => 'Existing post']);
        $orphanPost = Post::factory()->create(['author_id' => null, 'title' => 'Orphan post']);

        if ($isEagerLoaded) {
            $user->load('postWithStringKey');
        }

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $select = ModalTableSelect::make('postWithStringKey')
                    ->relationship('postWithStringKey', 'title'),
            ])
            ->fill([]);

        expect($select->getState())->toBe('Existing post');

        $select->state('Orphan post');
        $select->saveStateToRelationship();

        expect($existingPost->fresh()->author_id)->toBeNull()
            ->and($orphanPost->fresh()->author_id)->toBe($user->id);
    })->with(['lazy loaded' => false, 'eager loaded' => true]);

    it('applies `modifyQueryUsing()` when saving a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        $modifyCallCount = 0;
        ModalTableSelectWithHasManyRelationshipAndModifyQuery::$onModify = static function () use (&$modifyCallCount): void {
            $modifyCallCount++;
        };

        livewire(ModalTableSelectWithHasManyRelationshipAndModifyQuery::class, ['record' => $user])
            ->assertFormComponentExists('posts', function (ModalTableSelect $component): bool {
                $component->state([]);
                $component->saveStateToRelationship();

                return true;
            });

        expect($modifyCallCount)->toBeGreaterThan(0);
    });

    it('keeps records excluded by a query returned from `modifyQueryUsing()` related when saving', function (): void {
        $user = User::factory()->create();
        $publishedPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => true]);
        $draftPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => false]);
        $includedTeam = Team::factory()->create(['name' => 'Alpha Team']);
        $excludedTeam = Team::factory()->create(['name' => 'Beta Team']);
        $user->teams()->attach([$includedTeam->id, $excludedTeam->id]);

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $postsSelect = ModalTableSelect::make('posts')
                    ->multiple()
                    ->relationship('posts', 'title', modifyQueryUsing: fn (Builder $query): Builder => $query->clone()->where('is_published', true))
                    ->tableConfiguration(PostsTable::class),
                $teamsSelect = ModalTableSelect::make('teams')
                    ->multiple()
                    ->relationship('teams', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->clone()->where('teams.name', 'like', 'Alpha%'))
                    ->tableConfiguration(TeamsTable::class),
            ])
            ->fill([]);

        expect($teamsSelect->getState())->toBe([$includedTeam->id]);

        $postsSelect->state([]);
        $postsSelect->saveStateToRelationship();

        $teamsSelect->state([]);
        $teamsSelect->saveStateToRelationship();

        expect($publishedPost->fresh()->author_id)->toBeNull()
            ->and($draftPost->fresh()->author_id)->toBe($user->id)
            ->and($user->teams()->pluck('teams.id')->all())->toBe([$excludedTeam->id]);
    });

    it('does not overwrite a `BelongsTo` foreign key on a recently created record', function (): void {
        $teamA = Team::factory()->create();
        $teamB = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $teamA->id]);

        livewire(ModalTableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (ModalTableSelect $component) use ($teamA, $teamB): bool {
                $component->getRecord()->wasRecentlyCreated = true;
                $component->getRecord()->team_id = $teamA->id;

                $component->state((string) $teamB->id);
                $component->saveStateToRelationship();

                expect($component->getRecord()->team_id)->toBe($teamA->id);

                return true;
            });
    });

    it('treats saving a `HasManyThrough` relationship as a no-op', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $posts = Post::factory()->count(2)->create(['author_id' => $user->id]);

        livewire(ModalTableSelectWithHasManyThroughRelationship::class, ['record' => $team])
            ->assertFormComponentExists('posts', function (ModalTableSelect $component) use ($posts): bool {
                $component->state([(string) $posts->first()->id]);
                $component->saveStateToRelationship();

                return true;
            });

        foreach ($posts as $post) {
            expect($post->fresh()->author_id)->toBe($user->id);
        }
    });

    it('treats saving a `BelongsToThrough` relationship as a no-op', function (): void {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        $team = Team::factory()->create(['company_id' => $companyA->id]);
        $user = User::factory()->create(['team_id' => $team->id]);

        livewire(ModalTableSelectWithBelongsToThroughRelationship::class, ['record' => $user])
            ->assertFormComponentExists('company', function (ModalTableSelect $component) use ($companyB): bool {
                $component->state((string) $companyB->id);
                $component->saveStateToRelationship();

                return true;
            });

        expect($user->fresh()->company?->id)->toBe($companyA->id);
    });
});

class ModalTableSelectWithFilteredBelongsToManyRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('teams')
                    ->relationship(
                        'teams',
                        'name',
                        modifyQueryUsing: fn ($query) => $query->where('name', 'like', 'Active%'),
                    )
                    ->tableConfiguration(TeamsTable::class)
                    ->multiple(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithFilteredBelongsToRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('team_id')
                    ->relationship(
                        'team',
                        'name',
                        modifyQueryUsing: fn ($query) => $query->where('name', 'like', 'Active%'),
                    )
                    ->tableConfiguration(TeamsTable::class),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithFilteredHasManyRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('posts')
                    ->relationship(
                        'posts',
                        'title',
                        modifyQueryUsing: fn ($query) => $query->where('is_published', true),
                    )
                    ->tableConfiguration(PostsTable::class)
                    ->multiple(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithBelongsToManyRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('teams')
                    ->relationship('teams', 'name')
                    ->tableConfiguration(TeamsTable::class)
                    ->multiple(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithEagerLoadedBelongsToManyRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->record->load('teams');
        $this->form->fill([]);
    }

    public function hydrate(): void
    {
        $this->record->load('teams');
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('teams')
                    ->relationship('teams', 'name')
                    ->tableConfiguration(TeamsTable::class)
                    ->multiple(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithBelongsToManyRelationshipAndModifyQuery extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('teams')
                    ->relationship(
                        'teams',
                        'name',
                        modifyQueryUsing: fn ($query) => $query->orderBy('name'),
                    )
                    ->tableConfiguration(TeamsTable::class)
                    ->multiple(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithBelongsToRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('team_id')
                    ->relationship('team', 'name')
                    ->tableConfiguration(TeamsTable::class),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithHasManyRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('posts')
                    ->relationship('posts', 'title')
                    ->tableConfiguration(PostsTable::class)
                    ->multiple(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RepeaterWithModalTableSelectBelongsToManyRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public Company $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Repeater::make('teams')
                    ->relationship('teams')
                    ->schema([
                        TextInput::make('name'),
                        ModalTableSelect::make('users')
                            ->relationship('users', 'name')
                            ->tableConfiguration(UsersTable::class)
                            ->multiple(),
                    ]),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RepeaterWithModalTableSelectBelongsToManyRelationshipEagerLoaded extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public Company $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Repeater::make('teams')
                    ->relationship(
                        'teams',
                        modifyQueryUsing: fn ($query) => $query->with('users'),
                    )
                    ->schema([
                        TextInput::make('name'),
                        ModalTableSelect::make('users')
                            ->relationship('users', 'name')
                            ->tableConfiguration(UsersTable::class)
                            ->multiple(),
                    ]),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithBelongsToManyPivotData extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('teams')
                    ->relationship('teams', 'name')
                    ->tableConfiguration(TeamsTable::class)
                    ->multiple()
                    ->pivotData(['role' => 'viewer']),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithCustomBelongsToLabel extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('team_id')
                    ->relationship('team', 'name')
                    ->tableConfiguration(TeamsTable::class)
                    ->getOptionLabelFromRecordUsing(fn (Team $record): string => "Team: {$record->name}"),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithCustomBelongsToManyLabels extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('teams')
                    ->relationship('teams', 'name')
                    ->tableConfiguration(TeamsTable::class)
                    ->multiple()
                    ->getOptionLabelFromRecordUsing(fn (Team $record): string => "Team: {$record->name}"),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithCustomHasManyLabels extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('posts')
                    ->relationship('posts', 'title')
                    ->tableConfiguration(PostsTable::class)
                    ->multiple()
                    ->getOptionLabelFromRecordUsing(fn (Post $record): string => "Post: {$record->title}"),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithHasOneRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('publishedPost')
                    ->relationship('publishedPost', 'title')
                    ->tableConfiguration(PostsTable::class),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithBelongsToThroughRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('company')
                    ->relationship('company', 'name')
                    ->tableConfiguration(CompaniesTable::class),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithHasManyThroughRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public Team $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('posts')
                    ->relationship('posts', 'title')
                    ->tableConfiguration(PostsTable::class)
                    ->multiple(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithBelongsToRelationshipAndModifyQuery extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public static ?Closure $onModify = null;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('team_id')
                    ->relationship(
                        'team',
                        'name',
                        modifyQueryUsing: function ($query) {
                            (static::$onModify)?->__invoke();

                            return $query;
                        },
                    )
                    ->tableConfiguration(TeamsTable::class),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithBelongsToManyRelationshipAndModifyQueryThatCounts extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public static ?Closure $onModify = null;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('teams')
                    ->relationship(
                        'teams',
                        'name',
                        modifyQueryUsing: function ($query) {
                            (static::$onModify)?->__invoke();

                            return $query;
                        },
                    )
                    ->tableConfiguration(TeamsTable::class)
                    ->multiple(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ModalTableSelectWithHasManyRelationshipAndModifyQuery extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public static ?Closure $onModify = null;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                ModalTableSelect::make('posts')
                    ->relationship(
                        'posts',
                        'title',
                        modifyQueryUsing: function ($query) {
                            (static::$onModify)?->__invoke();

                            return $query;
                        },
                    )
                    ->tableConfiguration(PostsTable::class)
                    ->multiple(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class DisabledModalTableSelect extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                ModalTableSelect::make('author_id')
                    ->relationship('author', 'name')
                    ->tableConfiguration(UsersTable::class)
                    ->disabled()
                    ->dehydrated(),
            ])
            ->model(Post::class)
            ->statePath('data');
    }
}

class ModalTableSelectEnabledByAction extends Livewire
{
    public function mount(): void
    {
        $this->form->fill(['is_locked' => true]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                ModalTableSelect::make('author_id')
                    ->relationship('author', 'name')
                    ->tableConfiguration(UsersTable::class)
                    ->disabled(static fn (Get $get): bool => (bool) $get('is_locked'))
                    ->registerActions([
                        Action::make('unlock')
                            ->action(static fn (Set $set) => $set('is_locked', false)),
                    ]),
            ])
            ->model(Post::class)
            ->statePath('data');
    }
}
