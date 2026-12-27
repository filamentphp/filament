<?php

use Filament\Support\Services\RelationshipJoiner;
use Filament\Tests\Fixtures\Models\Company;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;

uses(TestCase::class);

it('can prepare query for no constraints for a BelongsToMany relationship', function (): void {
    $user = User::factory()->create();

    expect($user->teams()->toBase())
        ->distinct->toBeFalse()
        ->getColumns()->toBe([])
        ->orders->toBeNull();

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($user->teams());

    expect($preparedQuery->toBase())
        ->distinct->toBeTrue()
        ->getColumns()->toBe(['teams.*'])
        ->orders->toBeNull();

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints(
        $user
            ->teams()
            ->orderBy('id')
            ->orderBy((new Team)->qualifyColumn('name'))
            ->orderBy('team_user.role'),
    );

    expect($preparedQuery->toBase())
        ->distinct->toBeTrue()
        ->getColumns()->toBe([
            'id', // Select without a qualified table also included just to be sure...
            // Select for `team.name` not included as that is already included in the `team.*`...
            'team_user.role', // Select for a qualitified other table included...
            (new Team)->qualifyColumn('*'), // Default select, last so that its columns are hydrated...
        ])
        ->orders->toBe([
            [
                'column' => 'id',
                'direction' => 'asc',
            ],
            [
                'column' => 'teams.name',
                'direction' => 'asc',
            ],
            [
                'column' => 'team_user.role',
                'direction' => 'asc',
            ],
        ]);

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints(
        $user->teams()->orderByRaw("CASE WHEN role = 'admin' THEN 1 ELSE 2 END"),
    );

    expect($preparedQuery->toBase())
        ->distinct->toBeTrue()
        ->getColumns()->toBe([
            "CASE WHEN role = 'admin' THEN 1 ELSE 2 END", // Select added from `orderByRaw`...
            (new Team)->qualifyColumn('*'),
        ])
        ->orders->toBe([
            [
                'type' => 'Raw',
                'sql' => "CASE WHEN role = 'admin' THEN 1 ELSE 2 END",
            ],
        ]);

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints(
        $user->teams()->orderBy(new Expression("CASE WHEN role = 'some_other_role' THEN 1 ELSE 2 END")),
    );

    expect($preparedQuery->toBase())
        ->distinct->toBeTrue()
        ->getColumns()->toBe([
            "CASE WHEN role = 'some_other_role' THEN 1 ELSE 2 END", // Select added from `orderByRaw`...
            (new Team)->qualifyColumn('*'),
        ])
        ->orders->toHaveCount(1)
        ->and($preparedQuery->toBase()->orders[0])
        ->column->getValue($user->teams()->getGrammar())->toBe("CASE WHEN role = 'some_other_role' THEN 1 ELSE 2 END")
        ->direction->toBe('asc');

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints(
        $user->teams()->orderByRaw('role DESC'),
    );

    expect($preparedQuery->toBase())
        ->distinct->toBeTrue()
        ->getColumns()->not->toContain([
            'role DESC',
        ])
        ->orders->toHaveCount(1)
        ->and($preparedQuery->toBase()->orders[0])
        ->type->toBe('Raw')
        ->sql->toBe('role DESC');
});

it('does not modify a `BelongsToMany` query without a pivot join', function (): void {
    $user = User::factory()->create();

    $relationship = new class(Team::query()->where('name', 'Test')->orderBy('name'), $user, 'team_user', 'user_id', 'team_id', 'id', 'id', 'teams') extends BelongsToMany
    {
        public function addConstraints(): void {}
    };

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

    expect($preparedQuery)
        ->toBe($relationship->getQuery())
        ->and($preparedQuery->toBase())
        ->joins->toBeNull()
        ->distinct->toBeFalse()
        ->getColumns()->toBe([])
        ->orders->toBe([
            [
                'column' => 'name',
                'direction' => 'asc',
            ],
        ]);
});

it('removes only the pivot join from a `BelongsToMany` query', function (): void {
    $user = User::factory()->create();
    $relationship = $user->teams();
    $query = $relationship->getQuery()->join('companies', 'companies.id', '=', 'teams.company_id');

    app(RelationshipJoiner::class)->removeJoinForRelationship($query, $relationship);

    expect($query->toBase()->joins)
        ->toHaveCount(1)
        ->and($query->toBase()->joins[0]->table)->toBe('companies');
});

it('preserves other join and base bindings when preparing and removing a non-first pivot join', function (): void {
    $user = User::factory()->create();
    $company = Company::factory()->create(['name' => 'Included company']);
    $includedTeam = Team::factory()->for($company)->create(['name' => 'Included']);
    $unattachedTeam = Team::factory()->for($company)->create(['name' => 'Unattached']);
    Team::factory()->for($company)->create(['name' => 'Excluded']);
    Team::factory()->for(Company::factory()->create(['name' => 'Other company']))->create();
    $user->teams()->attach($includedTeam, ['role' => 'member']);

    $query = Team::query()->join('companies', static fn (JoinClause $join): JoinClause => $join
        ->on('companies.id', '=', 'teams.company_id')
        ->where('companies.name', 'Included company'));
    $relationship = Relation::noConstraints(fn (): BelongsToMany => new BelongsToMany($query, $user, 'team_user', 'user_id', 'team_id', 'id', 'id', 'teams'))
        ->wherePivot('role', 'member')
        ->where('teams.name', '!=', 'Excluded');
    $joiner = app(RelationshipJoiner::class);
    $preparedQuery = $joiner->prepareQueryForNoConstraints($relationship)->orderBy('teams.id');

    expect($preparedQuery->getRawBindings()['join'])->toBe(['Included company', 'member'])
        ->and($preparedQuery->getRawBindings()['where'])->toBe(['Excluded'])
        ->and($preparedQuery->get()->modelKeys())->toBe([$includedTeam->getKey(), $unattachedTeam->getKey()]);

    $joiner->removeJoinForRelationship($preparedQuery, $relationship);

    expect($preparedQuery->getRawBindings()['join'])->toBe(['Included company'])
        ->and($preparedQuery->getRawBindings()['where'])->toBe(['Excluded'])
        ->and($preparedQuery->get()->modelKeys())->toBe([$includedTeam->getKey(), $unattachedTeam->getKey()]);
});

describe('`getUnattachedQuery()`', function (): void {
    it('uses `newUnattachedQuery()` provided by an unsupported `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        Team::factory()->create(['name' => 'Attached']);
        $unattachedTeam = Team::factory()->create(['name' => 'Unattached']);
        $databaseConnection = Mockery::mock(Connection::class);
        $databaseConnection->shouldReceive('getDriverName')->andReturn('mongodb');

        $relationship = new class(Team::query(), $user, 'team_user', 'user_id', 'team_id', 'id', 'id', 'teams') extends BelongsToMany
        {
            public bool $createdUnattachedQuery = false;

            public Connection $databaseConnection;

            public function getConnection(): Connection
            {
                return $this->databaseConnection;
            }

            public function newUnattachedQuery(): EloquentBuilder
            {
                $this->createdUnattachedQuery = true;

                return $this->getRelated()->newQuery()->where('name', 'Unattached');
            }
        };
        $relationship->databaseConnection = $databaseConnection;

        expect(app(RelationshipJoiner::class)->getUnattachedQuery($relationship)->get())
            ->modelKeys()->toBe([$unattachedTeam->getKey()])
            ->and($relationship->createdUnattachedQuery)->toBeTrue();
    });

    it('uses a pivot subquery for a supported driver when the `BelongsToMany` relationship provides `newUnattachedQuery()`', function (): void {
        $user = User::factory()->create();
        $attachedTeam = Team::factory()->create();
        $unattachedTeam = Team::factory()->create();
        $user->teams()->attach($attachedTeam);

        $relationship = new class(Team::query(), $user, 'team_user', 'user_id', 'team_id', 'id', 'id', 'teams') extends BelongsToMany
        {
            public bool $createdUnattachedQuery = false;

            public function newUnattachedQuery(): EloquentBuilder
            {
                $this->createdUnattachedQuery = true;

                return $this->getRelated()->newQuery();
            }
        };

        expect(app(RelationshipJoiner::class)->getUnattachedQuery($relationship)->get())
            ->modelKeys()->toBe([$unattachedTeam->getKey()])
            ->and($relationship->createdUnattachedQuery)->toBeFalse();
    });
});

it('preserves related and pivot binding associations in either declaration order', function (string $pivotConstraint, bool $pivotFirst): void {
    $user = User::factory()->create();
    $excludedTeam = Team::factory()->create(['name' => 'Excluded']);
    $includedTeam = Team::factory()->create(['name' => 'Included']);
    $unattachedTeam = Team::factory()->create(['name' => 'Unattached']);
    $user->teams()->attach([$excludedTeam->getKey(), $includedTeam->getKey()], ['role' => 'member']);

    $isList = in_array($pivotConstraint, ['wherePivotIn', 'wherePivotNotIn'], true);
    $constrainRelated = static fn (BelongsToMany $relationship): BelongsToMany => $isList
        ? $relationship->whereNotIn('teams.name', ['Excluded', 'Also excluded'])
        : $relationship->where('teams.name', '!=', 'Excluded');
    $constrainPivot = static fn (BelongsToMany $relationship): BelongsToMany => match ($pivotConstraint) {
        'withPivotValue' => $relationship->withPivotValue('role', 'member'),
        'wherePivot' => $relationship->wherePivot('role', 'member'),
        'wherePivotIn' => $relationship->wherePivotIn('role', ['member', 'owner']),
        'wherePivotNotIn' => $relationship->wherePivotNotIn('role', ['blocked', 'banned']),
    };
    $constrain = static fn (BelongsToMany $relationship): BelongsToMany => $pivotFirst
        ? $constrainRelated($constrainPivot($relationship))
        : $constrainPivot($constrainRelated($relationship));

    expect($constrain($user->teams())->get()->modelKeys())->toBe([$includedTeam->getKey()]);

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints(
        $constrain(Relation::noConstraints(fn (): BelongsToMany => $user->teams())),
    );
    $pivotBindings = match ($pivotConstraint) {
        'wherePivotIn' => ['member', 'owner'],
        'wherePivotNotIn' => ['blocked', 'banned'],
        default => ['member'],
    };
    $relatedBindings = $isList ? ['Excluded', 'Also excluded'] : ['Excluded'];

    expect($preparedQuery->getRawBindings()['join'])->toBe($pivotBindings)
        ->and($preparedQuery->getRawBindings()['where'])->toBe($relatedBindings)
        ->and($preparedQuery->getQuery()->joins[0]->getBindings())->toBe($pivotBindings)
        ->and($preparedQuery->orderBy('teams.id')->get()->modelKeys())->toBe([$includedTeam->getKey(), $unattachedTeam->getKey()]);
})->with(['withPivotValue', 'wherePivot', 'wherePivotIn', 'wherePivotNotIn'])->with([false, true]);

it('preserves ranges, nested groups, scalar types and binding-free clauses in either order', function (bool $pivotFirst): void {
    $user = User::factory()->create();
    $includedTeam = Team::factory()->create(['name' => 'Included', 'budget' => 15]);
    Team::factory()->create(['name' => 'Excluded', 'budget' => 15]);
    Team::factory()->create(['name' => 'Out of range', 'budget' => 30]);
    $user->teams()->attach($includedTeam, ['role' => 'member']);

    $constrainRelated = static fn (BelongsToMany $relationship): BelongsToMany => $relationship
        ->where('teams.name', '!=', 'Excluded')
        ->whereBetween('teams.budget', [10, 20])
        ->where(static fn (EloquentBuilder $query): EloquentBuilder => $query
            ->where('teams.name', '!=', 'Nested')
            ->orWhere(static fn (EloquentBuilder $query): EloquentBuilder => $query->where('teams.budget', 99)->whereNotIn('teams.name', ['Never', 'Also never'])))
        ->whereColumn('teams.id', 'teams.id')
        ->whereIntegerInRaw('teams.budget', [15, 16])
        ->whereNotIn('teams.id', [])
        ->whereNotNull('teams.name');
    $constrainPivot = static fn (BelongsToMany $relationship): BelongsToMany => $relationship
        ->wherePivotBetween('team_id', [$includedTeam->getKey(), $includedTeam->getKey() + 5])
        ->wherePivot('user_id', '>=', $user->getKey())
        ->wherePivotNotBetween('user_id', [$user->getKey() + 1, $user->getKey() + 3])
        ->wherePivot('user_id', '!=', false)
        ->wherePivotNull('created_at');
    $relationship = Relation::noConstraints(fn (): BelongsToMany => $user->teams());
    $relationship = $pivotFirst ? $constrainRelated($constrainPivot($relationship)) : $constrainPivot($constrainRelated($relationship));
    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);
    $pivotBindings = [$includedTeam->getKey(), $includedTeam->getKey() + 5, $user->getKey(), $user->getKey() + 1, $user->getKey() + 3, false];

    expect($preparedQuery->getRawBindings()['join'])->toBe($pivotBindings)
        ->and($preparedQuery->getRawBindings()['where'])->toBe(['Excluded', 10, 20, 'Nested', 99, 'Never', 'Also never'])
        ->and($preparedQuery->getQuery()->joins[0]->getBindings())->toBe($pivotBindings)
        ->and($preparedQuery->get()->modelKeys())->toBe([$includedTeam->getKey()]);
})->with([false, true]);

it('preserves additional related constraint bindings in either declaration order', function (string $constraint, bool $pivotFirst): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $includedTeam = Team::factory()->create(['name' => 'Included', 'budget' => 15, 'created_at' => '2025-05-03 14:30:00']);
    $unattachedTeam = Team::factory()->create(['name' => 'Unattached', 'budget' => 15, 'created_at' => '2025-05-03 14:30:00']);
    $excludedTeam = Team::factory()->create(['name' => 'Excluded', 'budget' => 30, 'created_at' => '2020-01-01 03:00:00']);
    $user->teams()->attach([$includedTeam->getKey(), $excludedTeam->getKey()], ['role' => 'member']);
    $otherUser->teams()->attach([$includedTeam->getKey(), $unattachedTeam->getKey()]);

    $constrainRelated = static fn (BelongsToMany $relationship): BelongsToMany => match ($constraint) {
        'date parts' => $relationship
            ->whereDate('teams.created_at', '>', '2025-01-01')
            ->whereTime('teams.created_at', '>', '12:00:00')
            ->whereDay('teams.created_at', '>', 2)
            ->whereMonth('teams.created_at', '>', 4)
            ->whereYear('teams.created_at', '>', 2024),
        'like' => $relationship->whereNotLike('teams.name', 'Exclu%'),
        'existence' => $relationship->whereHas('users', static fn (EloquentBuilder $query): EloquentBuilder => $query->where('users.id', $otherUser->getKey())),
        'absence' => $relationship->whereNotExists(static fn (Builder $query): Builder => $query->select('excluded.id')->from('teams as excluded')->whereColumn('excluded.id', 'teams.id')->where('excluded.name', 'Excluded')),
        'subquery' => $relationship->where('teams.budget', '<', static fn (Builder $query): Builder => $query->selectRaw('? + max(budget)', [0])->from('teams')->where('budget', '<', 50)),
        'nested' => $relationship->where(static fn (EloquentBuilder $query): EloquentBuilder => $query->where('teams.name', '!=', 'Excluded')->whereYear('teams.created_at', '>', 2024)),
    };
    $relationship = Relation::noConstraints(fn (): BelongsToMany => $user->teams());
    $relationship = $pivotFirst
        ? $constrainRelated($relationship->wherePivot('role', 'member'))
        : $constrainRelated($relationship)->wherePivot('role', 'member');
    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);
    $relatedBindings = match ($constraint) {
        'date parts' => ['2025-01-01', '12:00:00', '02', '04', 2024],
        'like' => ['Exclu%'],
        'existence' => [$otherUser->getKey()],
        'absence' => ['Excluded'],
        'subquery' => [0, 50],
        'nested' => ['Excluded', 2024],
    };

    expect($preparedQuery->getRawBindings()['join'])->toBe(['member'])
        ->and($preparedQuery->getQuery()->joins[0]->getBindings())->toBe(['member'])
        ->and($preparedQuery->getRawBindings()['where'])->toBe($relatedBindings)
        ->and($preparedQuery->orderBy('teams.id')->get()->modelKeys())->toBe([$includedTeam->getKey(), $unattachedTeam->getKey()]);
})->with(['date parts', 'like', 'existence', 'absence', 'subquery', 'nested'])->with([false, true]);

it('preserves bindings grouped by a named scope in either pivot declaration order', function (bool $pivotFirst): void {
    $user = User::factory()->create();
    $includedTeam = Team::factory()->create(['name' => 'Included']);
    $unattachedTeam = Team::factory()->create(['name' => 'Unattached']);
    $excludedTeam = Team::factory()->create(['name' => 'Excluded']);
    $user->teams()->attach([$includedTeam->getKey(), $excludedTeam->getKey()], ['role' => 'member']);
    $related = new class extends Team
    {
        protected $table = 'teams';

        public function scopeEligible(EloquentBuilder $query): void
        {
            $query->where('teams.name', 'Included')->orWhere('teams.name', 'Unattached');
        }
    };
    $relationship = Relation::noConstraints(fn (): BelongsToMany => new BelongsToMany($related->newQuery(), $user, 'team_user', 'user_id', 'team_id', 'id', 'id', 'teams'));
    $relationship = $pivotFirst
        ? $relationship->wherePivot('role', 'member')->eligible()
        : $relationship->eligible()->wherePivot('role', 'member');

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

    expect($preparedQuery->getRawBindings()['join'])->toBe(['member'])
        ->and($preparedQuery->getRawBindings()['where'])->toBe(['Included', 'Unattached'])
        ->and($preparedQuery->orderBy('teams.id')->get()->modelKeys())->toBe([$includedTeam->getKey(), $unattachedTeam->getKey()]);
})->with([false, true]);

it('preserves offset constraints in retained subqueries', function (): void {
    if (app(Connection::class)->getDriverName() === 'sqlsrv') {
        $this->markTestSkipped('Laravel compiles group-limited EXISTS queries with an ORDER BY that SQL Server rejects.');
    }

    $user = User::factory()->create();
    $teams = Team::factory()->count(3)->create(['name' => 'Group']);
    $user->teams()->attach($teams, ['role' => 'member']);
    $relationship = Relation::noConstraints(fn (): BelongsToMany => $user->teams())
        ->wherePivot('role', 'member')
        ->whereExists(static fn (Builder $query): Builder => $query->select('previous.id')->from('teams as previous')
            ->whereColumn('previous.id', '<=', 'teams.id')->orderBy('previous.id')->groupLimit(1, 'previous.name')->offset(1));

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

    expect($preparedQuery->orderBy('teams.id')->get()->modelKeys())->toBe([$teams[1]->getKey(), $teams[2]->getKey()]);
});

it('inserts pivot bindings after existing first join bindings and before later join bindings', function (): void {
    $user = User::factory()->create();
    $includedTeam = Team::factory()->create(['name' => 'Included']);
    Team::factory()->create(['name' => 'Excluded']);
    $user->teams()->attach($includedTeam, ['role' => 'member']);
    $relationship = $user->teams();
    $query = $relationship->getQuery()->getQuery();
    $query->joins[0]->where('team_user.role', '!=', 'first join');
    $query->addBinding(['first join'], 'join');
    $relationship
        ->joinSub(Team::query()->where('name', '!=', 'second table'), 'other_teams', static fn (JoinClause $join): JoinClause => $join
            ->on('other_teams.id', '=', 'teams.id')
            ->where('other_teams.name', '!=', 'second join'))
        ->where('teams.name', '!=', 'Excluded')
        ->wherePivot('role', 'member');

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

    expect($preparedQuery->getRawBindings()['join'])->toBe(['first join', $user->getKey(), 'member', 'second table', 'second join'])
        ->and($preparedQuery->getRawBindings()['where'])->toBe(['Excluded'])
        ->and($query->joins[0]->getBindings())->toBe(['first join', $user->getKey(), 'member'])
        ->and($query->joins[1]->getBindings())->toBe(['second join'])
        ->and($preparedQuery->get()->modelKeys())->toBe([$includedTeam->getKey()]);
});

it('rejects unsupported binding associations before changing the query', function (string $constraint): void {
    $user = User::factory()->create();
    $relationship = Relation::noConstraints(fn (): BelongsToMany => $user->teams())->wherePivot('role', 'member');

    if ($constraint === 'derived first join') {
        $relationship->getQuery()->getQuery()->joins = [];
        $relationship->joinSub($user->getConnection()->table('team_user')->where('user_id', $user->getKey()), 'team_user', 'teams.id', '=', 'team_user.team_id');
    } else {
        match ($constraint) {
            'raw' => $relationship->whereRaw('teams.name != ?', ['Excluded']),
            'nested raw' => $relationship->where(static fn (EloquentBuilder $query): EloquentBuilder => $query->whereRaw('teams.name != ?', ['Excluded'])),
            'expression' => $relationship->where('teams.budget', '<', new Expression('20')),
            'subquery list' => $relationship->whereIn('teams.id', static fn (Builder $query): Builder => $query->select('id')->from('teams')->where('name', '!=', 'Excluded')),
        };
    }

    $originalSql = $relationship->toSql();
    $originalBindings = $relationship->getRawBindings();

    expect(fn () => app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship))->toThrow(LogicException::class)
        ->and($relationship->toSql())->toBe($originalSql)
        ->and($relationship->getRawBindings())->toBe($originalBindings);
})->with(['raw', 'nested raw', 'expression', 'subquery list', 'derived first join']);

it('leaves binding-free pivot constraints and other relationships intact', function (): void {
    $user = User::factory()->create();
    $relationship = $user->posts()->where('title', '!=', 'Excluded');
    $sql = $relationship->toSql();
    $bindings = $relationship->getBindings();

    expect(app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship))
        ->toSql()->toBe($sql)
        ->getBindings()->toBe($bindings);

    $preparedQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints(
        Relation::noConstraints(fn (): BelongsToMany => $user->teams())
            ->where('teams.name', '!=', 'Excluded')
            ->wherePivotNull('role'),
    );

    expect($preparedQuery->getRawBindings()['join'])->toBe([])
        ->and($preparedQuery->getRawBindings()['where'])->toBe(['Excluded']);
});
it("removes only the relationship's own constraints", function (string $model, string $relationshipName): void {
    $record = match ($model) {
        User::class => User::factory()->create(['team_id' => Team::factory()->create()->id]),
        Team::class => Team::factory()->create(),
        Post::class => Post::factory()->create(['author_id' => User::factory()->create(['team_id' => Team::factory()->create()->id])->id]),
    };

    $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn (): Relation => $record->{$relationshipName}());
    $relationshipWithoutAnyConstraints = Relation::noConstraints(fn (): Relation => $record->{$relationshipName}());

    expect($relationship->toSql())->toBe($relationshipWithoutAnyConstraints->toSql())
        ->and($relationship->getBindings())->toBe($relationshipWithoutAnyConstraints->getBindings());
})->with([
    'belongs to' => [User::class, 'team'],
    'belongs to many' => [User::class, 'teams'],
    'belongs to many with pivot constraint' => [User::class, 'ownedTeams'],
    'has many' => [User::class, 'posts'],
    'has one with constraint' => [User::class, 'publishedPost'],
    'has one of many' => [User::class, 'latestPost'],
    'morph one' => [User::class, 'image'],
    'has one through' => [User::class, 'setting'],
    'belongs to through' => [User::class, 'company'],
    'has many through' => [Team::class, 'posts'],
    'belongs to through with lookup' => [Post::class, 'team'],
]);

it('keeps the constraints of other relationships used to create the relationship', function (): void {
    $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);

    $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn (): BelongsToMany => $user->companyTeams());

    expect($relationship->getBindings())->toBe([$user->team_id]);
});

it("hydrates the related records' keys when ordered by a pivot column with the same name", function (): void {
    $user = User::factory()->create();
    [$firstTeam, $secondTeam] = Team::factory()->count(2)->create();
    $user->teams()->attach($secondTeam);

    $teams = app(RelationshipJoiner::class)->prepareQueryForNoConstraints(
        Relation::noConstraints(fn (): BelongsToMany => $user->teams()->orderByPivot('id')),
    )->get();

    expect($teams->modelKeys())->toEqualCanonicalizing([$firstTeam->id, $secondTeam->id]);
});
