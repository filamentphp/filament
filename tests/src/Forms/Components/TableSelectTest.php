<?php

namespace Filament\Tests\Forms\Components;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TableSelect;
use Filament\Forms\Components\TextInput;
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
use Filament\Tests\Fixtures\Models\UserWithStringKeyPosts;
use Filament\Tests\Fixtures\Tables\CompaniesTable;
use Filament\Tests\Fixtures\Tables\PostsTable;
use Filament\Tests\Fixtures\Tables\TeamsTable;
use Filament\Tests\Fixtures\Tables\UsersTable;
use Filament\Tests\TestCase;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use LogicException;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('eager loading', function (): void {
    it('can load state from a `BelongsToMany` relationship using eager loaded data without additional queries', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('teams'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(TableSelectWithBelongsToManyRelationship::class, ['record' => $freshUser])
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

        livewire(TableSelectWithBelongsToManyRelationship::class, ['record' => $eagerUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(1, "Expected to save 1 query with eager loading, but saved {$queriesSaved}");
    });

    it('can load state from a `BelongsTo` relationship using eager loaded data without additional queries', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('team'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(TableSelectWithBelongsToRelationship::class, ['record' => $freshUser])
            ->assertSchemaStateSet([
                'team_id' => (string) $team->id,
            ]);

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('team');
        expect($eagerUser->relationLoaded('team'))->toBeTrue();

        DB::flushQueryLog();

        livewire(TableSelectWithBelongsToRelationship::class, ['record' => $eagerUser])
            ->assertSchemaStateSet([
                'team_id' => (string) $team->id,
            ]);

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(1, "Expected to save 1 query with eager loading, but saved {$queriesSaved}");
    });

    it('can load state from a `HasMany` relationship using eager loaded data without additional queries', function (): void {
        $user = User::factory()->create();
        $posts = Post::factory()->count(3)->create(['author_id' => $user->id]);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('posts'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(TableSelectWithHasManyRelationship::class, ['record' => $freshUser])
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

        livewire(TableSelectWithHasManyRelationship::class, ['record' => $eagerUser])
            ->assertSchemaStateSet(function (array $state) use ($posts): array {
                expect(collect($state['posts'])->sort()->values()->all())
                    ->toBe($posts->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(1, "Expected to save 1 query with eager loading, but saved {$queriesSaved}");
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

        livewire(RepeaterWithTableSelectBelongsToManyRelationship::class, ['record' => $company->fresh()])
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

        livewire(RepeaterWithTableSelectBelongsToManyRelationshipEagerLoaded::class, ['record' => $company->fresh()])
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
        expect($queriesSaved)->toBe(1, "Expected to save 1 query with eager loading, but saved {$queriesSaved}");

        $undoRepeaterFake();
    });

});

describe('loading relationships', function (): void {
    it('returns early from `fillStateFromRelationship()` when state is already filled', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $otherTeam = Team::factory()->create();

        livewire(TableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (TableSelect $component) use ($otherTeam): bool {
                $component->state((string) $otherTeam->id);
                $component->fillStateFromRelationship();

                expect((string) $component->getState())->toBe((string) $otherTeam->id);

                return true;
            });
    });

    it('loads state from a `HasOne` relationship', function (): void {
        $user = User::factory()->create();
        $publishedPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => true]);

        livewire(TableSelectWithHasOneRelationship::class, ['record' => $user])
            ->assertSchemaStateSet([
                'publishedPost' => (string) $publishedPost->id,
            ]);
    });

    it('loads state from a `HasManyThrough` relationship', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $posts = Post::factory()->count(2)->create(['author_id' => $user->id]);

        livewire(TableSelectWithHasManyThroughRelationship::class, ['record' => $team])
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
                $select = TableSelect::make('teamThroughAuthor')
                    ->relationship('teamThroughAuthor')
                    ->tableConfiguration(TeamsTable::class)
                    ->multiple($isMultiple),
            ])
            ->fill([]);

        expect($select->getState())->toEqual($isMultiple ? [$team->id] : $team->id);
    })->with(['single' => false, 'multiple' => true]);

    it('loads state from a `BelongsToThrough` relationship', function (): void {
        $company = Company::factory()->create();
        $team = Team::factory()->create(['company_id' => $company->id]);
        $user = User::factory()->create(['team_id' => $team->id]);

        livewire(TableSelectWithBelongsToThroughRelationship::class, ['record' => $user])
            ->assertSchemaStateSet([
                'company' => (string) $company->id,
            ]);
    });
});

describe('saving relationships', function (): void {
    it('can save selected options to a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();

        livewire(TableSelectWithBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => $teams->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(3);
    });

    it('can detach removed options from a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        livewire(TableSelectWithBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => $teams->take(2)->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(2);
    });

    it('can save with `pivotData()` using `syncWithPivotValues()`', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();

        livewire(TableSelectWithBelongsToManyRelationshipAndPivotData::class, ['record' => $user])
            ->fillForm(['teams' => $teams->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        $pivotRows = DB::table('team_user')
            ->where('user_id', $user->id)
            ->get();

        expect($pivotRows)->toHaveCount(2);
        expect($pivotRows->first()->role)->toBe('member');
    });

    it('associates a `BelongsTo` model when saving', function (): void {
        $user = User::factory()->create();
        $team = Team::factory()->create();

        livewire(TableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->fillForm(['team_id' => (string) $team->id])
            ->assertFormComponentExists('team_id', function (TableSelect $component) use ($team): bool {
                $component->saveStateToRelationship();

                expect($component->getRecord()->team_id)->toBe($team->id);

                return true;
            });
    });

    it('does not overwrite a `BelongsTo` foreign key that was already set on a recently created record', function (): void {
        $teamA = Team::factory()->create();
        $teamB = Team::factory()->create();

        $user = User::factory()->create(['team_id' => $teamA->id]);

        livewire(TableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (TableSelect $component) use ($teamA, $teamB): bool {
                $component->getRecord()->wasRecentlyCreated = true;
                $component->getRecord()->team_id = $teamA->id;

                $component->state((string) $teamB->id);
                $component->saveStateToRelationship();

                expect($component->getRecord()->team_id)->toBe($teamA->id);

                return true;
            });

        expect($user->fresh()->team_id)->toBe($teamA->id);
    });

    it('nulls and re-associates foreign keys when saving a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        $orphanPosts = Post::factory()->count(2)->create(['author_id' => null]);
        $existingPost = Post::factory()->create(['author_id' => $user->id]);

        livewire(TableSelectWithHasManyRelationship::class, ['record' => $user])
            ->fillForm(['posts' => $orphanPosts->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        expect($existingPost->fresh()->author_id)->toBeNull();

        foreach ($orphanPosts as $post) {
            expect($post->fresh()->author_id)->toBe($user->id);
        }
    });

    it('nulls and re-associates a foreign key when saving a `HasOne` relationship', function (): void {
        $user = User::factory()->create();
        $existingPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => true]);
        $orphanPost = Post::factory()->create(['author_id' => null, 'is_published' => true]);

        livewire(TableSelectWithHasOneRelationship::class, ['record' => $user])
            ->fillForm(['publishedPost' => (string) $orphanPost->id])
            ->call('save');

        expect($existingPost->fresh()->author_id)->toBeNull();
        expect($orphanPost->fresh()->author_id)->toBe($user->id);
    });

    it('only updates the selected and deselected records when saving a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        [$keptPost, $deselectedPost] = Post::factory()->count(2)->create(['author_id' => $user->id, 'updated_at' => '2025-01-01 00:00:00']);
        $otherAuthorPost = Post::factory()->create(['updated_at' => '2025-01-01 00:00:00']);

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $select = TableSelect::make('posts')
                    ->relationship('posts')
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
                $select = TableSelect::make('profile')
                    ->relationship('profile'),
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
                $select = TableSelect::make('posts')
                    ->relationship('posts')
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
                $select = TableSelect::make('postWithStringKey')
                    ->relationship('postWithStringKey'),
            ])
            ->fill([]);

        expect($select->getState())->toBe('Existing post');

        $select->state('Orphan post');
        $select->saveStateToRelationship();

        expect($existingPost->fresh()->author_id)->toBeNull()
            ->and($orphanPost->fresh()->author_id)->toBe($user->id);
    })->with(['lazy loaded' => false, 'eager loaded' => true]);

    it('treats saving a `HasManyThrough` relationship as a no-op', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $posts = Post::factory()->count(2)->create(['author_id' => $user->id]);

        $loadedPostIds = $team->posts()->pluck('posts.id')->all();
        expect($loadedPostIds)->toHaveCount(2);

        livewire(TableSelectWithHasManyThroughRelationship::class, ['record' => $team])
            ->assertFormComponentExists('posts', function (TableSelect $component) use ($posts): bool {
                $component->state([$posts->first()->id]);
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

        expect($user->company?->id)->toBe($companyA->id);

        livewire(TableSelectWithBelongsToThroughRelationship::class, ['record' => $user])
            ->assertFormComponentExists('company', function (TableSelect $component) use ($companyB): bool {
                $component->state((string) $companyB->id);
                $component->saveStateToRelationship();

                return true;
            });

        expect($user->fresh()->company?->id)->toBe($companyA->id);
    });

    it('invalidates the cached `BelongsToMany` relationship after save so a subsequent reload does not re-attach detached rows', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();
        $user->teams()->attach($teams);

        $component = livewire(TableSelectWithEagerLoadedBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => []])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(0)
            ->and($component->instance()->data['teams'])->toBe([]);

        $component->call('save');

        expect($user->fresh()->teams)->toHaveCount(0);
    });
});

describe('scope enforcement', function (): void {
    it('rejects an out-of-relationship ID when saving a `BelongsTo` relationship', function (): void {
        $allowedTeam = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $allowedTeam->id]);
        $nonExistentTeamId = (string) (Team::max('id') + 1000);

        livewire(TableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->fillForm(['team_id' => $nonExistentTeamId])
            ->call('save')
            ->assertHasFormErrors(['team_id']);

        expect($user->fresh()->team_id)->toBe($allowedTeam->id);
    });

    it("rejects a value that only matches a record's key in the database", function (): void {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        $component = livewire(TableSelectWithBelongsToRelationship::class, ['record' => $user])
            ->fillForm(['team_id' => "0{$otherTeam->id}"])
            ->call('save')
            ->assertHasFormErrors(['team_id' => ['in']]);

        expect($component->instance()->record->team_id)->toBe($team->id);
    });

    it('validates a `BelongsTo` relationship by the owner key that it saves', function (): void {
        $activeAuthor = User::factory()->create(['status' => 'active', 'score' => 200]);
        $inactiveAuthor = User::factory()->create(['status' => 'inactive', 'score' => $activeAuthor->id]);
        $post = Post::factory()->create(['rating' => 0]);

        $component = livewire(TableSelectWithCustomOwnerKeyBelongsToRelationship::class, ['record' => $post])
            ->fillForm(['rating' => (string) $activeAuthor->id])
            ->call('save')
            ->assertHasFormErrors(['rating']);

        expect($component->instance()->record->rating)->toBe(0);

        $component = livewire(TableSelectWithCustomOwnerKeyBelongsToRelationship::class, ['record' => $post])
            ->fillForm(['rating' => '200'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($component->instance()->record->rating)->toBe(200);
    });

    it('rejects out-of-relationship IDs when saving a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $availableTeams = Team::factory()->count(2)->create();
        $nonExistentTeamId = (string) (Team::max('id') + 1000);

        livewire(TableSelectWithBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => [...$availableTeams->pluck('id')->map(fn ($id): string => (string) $id)->all(), $nonExistentTeamId]])
            ->call('save')
            ->assertHasFormErrors();

        expect(DB::table('team_user')->where('user_id', $user->id)->where('team_id', $nonExistentTeamId)->exists())->toBeFalse();
        expect(DB::table('team_user')->where('user_id', $user->id)->where('team_id', $availableTeams->first()->id)->exists())->toBeFalse();
    });

    it('rejects out-of-relationship IDs when saving a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        $orphanPost = Post::factory()->create(['author_id' => null]);
        $nonExistentPostId = (string) (Post::max('id') + 1000);

        livewire(TableSelectWithHasManyRelationship::class, ['record' => $user])
            ->fillForm(['posts' => [(string) $orphanPost->id, $nonExistentPostId]])
            ->call('save')
            ->assertHasFormErrors();

        expect($orphanPost->fresh()->author_id)->toBeNull();
    });

    it('rejects nonempty client state discarded before saving a single relationship', function (mixed $state): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        TableSelect::configureUsing(
            static fn (TableSelect $component) => $component->required(),
            during: fn () => livewire(TableSelectWithBelongsToRelationship::class, ['record' => $user])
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

        livewire(TableSelectWithBelongsToManyRelationship::class, ['record' => $user])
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
            livewire(TableSelectWithBelongsToManyRelationship::class, ['record' => $user])
                ->set('data.teams', $state)
                ->call('save')
                ->assertHasFormErrors(['teams' => ['array']]);

            expect($user->fresh()->teams->modelKeys())->toBe([$team->id]);
        }
    });
});

describe('properties', function (): void {
    it('defaults `isMultiple()` to `false`', function (): void {
        $select = TableSelect::make('team');

        expect($select->isMultiple())->toBeFalse();
    });

    it('can set `multiple()`', function (): void {
        $select = TableSelect::make('teams')->multiple();

        expect($select->isMultiple())->toBeTrue();
    });

    it('can set `multiple()` with a `Closure`', function (): void {
        $select = TableSelect::make('teams')
            ->multiple(static fn (): bool => true);

        expect($select->isMultiple())->toBeTrue();
    });

    it('throws `LogicException` for `getTableConfiguration()` when not set', function (): void {
        $select = TableSelect::make('team');

        $select->getTableConfiguration();
    })->throws(LogicException::class);

    it('can set `tableConfiguration()`', function (): void {
        $select = TableSelect::make('team')
            ->tableConfiguration(TeamsTable::class);

        expect($select->getTableConfiguration())->toBe(TeamsTable::class);
    });

    it('can set `tableConfiguration()` with a `Closure`', function (): void {
        $select = TableSelect::make('team')
            ->tableConfiguration(static fn (): string => TeamsTable::class);

        expect($select->getTableConfiguration())->toBe(TeamsTable::class);
    });

    it('returns empty array for `getTableArguments()` by default', function (): void {
        $select = TableSelect::make('team');

        expect($select->getTableArguments())->toBe([]);
    });

    it('can set `tableArguments()`', function (): void {
        $select = TableSelect::make('team')
            ->tableArguments(['filter' => 'active']);

        expect($select->getTableArguments())->toBe(['filter' => 'active']);
    });

    it('defaults `shouldIgnoreRelatedRecords()` to `false`', function (): void {
        $select = TableSelect::make('team');

        expect($select->shouldIgnoreRelatedRecords())->toBeFalse();
    });

    it('can set `ignoreRelatedRecords()`', function (): void {
        $select = TableSelect::make('team')->ignoreRelatedRecords();

        expect($select->shouldIgnoreRelatedRecords())->toBeTrue();
    });

    it('can set `ignoreRelatedRecords()` with a `Closure`', function (): void {
        $select = TableSelect::make('team')
            ->ignoreRelatedRecords(static fn (): bool => true);

        expect($select->shouldIgnoreRelatedRecords())->toBeTrue();
    });

    it('returns `false` for `hasRelationship()` by default', function (): void {
        $select = TableSelect::make('team');

        expect($select->hasRelationship())->toBeFalse();
    });

    it('returns `true` for `hasRelationship()` after `relationship()` is called', function (): void {
        $select = TableSelect::make('teams')
            ->relationship('teams');

        expect($select->hasRelationship())->toBeTrue();
    });
});

class TableSelectWithBelongsToManyRelationship extends Component implements HasActions, HasSchemas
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
                TableSelect::make('teams')
                    ->relationship('teams')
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

class TableSelectWithEagerLoadedBelongsToManyRelationship extends Component implements HasActions, HasSchemas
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
                TableSelect::make('teams')
                    ->relationship('teams')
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

class TableSelectWithBelongsToManyRelationshipAndPivotData extends Component implements HasActions, HasSchemas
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
                TableSelect::make('teams')
                    ->relationship('teams')
                    ->tableConfiguration(TeamsTable::class)
                    ->pivotData(['role' => 'member'])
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

class TableSelectWithBelongsToRelationship extends Component implements HasActions, HasSchemas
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
                TableSelect::make('team_id')
                    ->relationship('team')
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

class TableSelectWithCustomOwnerKeyBelongsToRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public Post $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TableSelect::make('rating')
                    ->relationship('activeAuthorByScore')
                    ->tableConfiguration(UsersTable::class),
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

class TableSelectWithHasManyRelationship extends Component implements HasActions, HasSchemas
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
                TableSelect::make('posts')
                    ->relationship('posts')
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

class TableSelectWithHasOneRelationship extends Component implements HasActions, HasSchemas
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
                TableSelect::make('publishedPost')
                    ->relationship('publishedPost')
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

class TableSelectWithHasManyThroughRelationship extends Component implements HasActions, HasSchemas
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
                TableSelect::make('posts')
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

class TableSelectWithBelongsToThroughRelationship extends Component implements HasActions, HasSchemas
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
                TableSelect::make('company')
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

class RepeaterWithTableSelectBelongsToManyRelationship extends Component implements HasActions, HasSchemas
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
                        TableSelect::make('users')
                            ->relationship('users')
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

class RepeaterWithTableSelectBelongsToManyRelationshipEagerLoaded extends Component implements HasActions, HasSchemas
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
                        TableSelect::make('users')
                            ->relationship('users')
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
