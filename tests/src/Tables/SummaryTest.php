<?php

use Filament\Actions\BulkAction;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Livewire\PostsTable;
use Filament\Tests\Fixtures\Livewire\PostsTableWithCursorPagination;
use Filament\Tests\Fixtures\Livewire\TicketDepartmentsReorderableTable;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Image;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\QueryBuilderItem;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\TicketMessage;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Tables\TestCase;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Livewire\Component;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('averages', function (): void {
    it('can average values in a column', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'average', $posts->avg('rating'));
    });

    it('can average values in a column on this pagination page', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'average', $posts->take(10)->avg('rating'), isCurrentPaginationPageOnly: true);
    });

    it('can average subset of values in a column', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'published_average', $posts->where('is_published', true)->avg('rating'));
    });

    it('can average subset of values in a column on this pagination page', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'published_average', $posts->take(10)->where('is_published', true)->avg('rating'), isCurrentPaginationPageOnly: true);
    });
});

describe('counts', function (): void {
    it('can count rows', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'count', $posts->count());
    });

    it('can count rows on this pagination page', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'count', $posts->take(10)->count(), isCurrentPaginationPageOnly: true);
    });

    it('can count subset of rows', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('is_published', 'published_count', $posts->where('is_published', true)->count());
    });

    it('can count subset of rows on this pagination page', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('is_published', 'published_count', $posts->take(10)->where('is_published', true)->count(), isCurrentPaginationPageOnly: true);
    });

    it('counts rows with a `null` value in the column', function (): void {
        Post::factory()->count(3)->create(['title' => 'Group', 'title2' => null]);
        Post::factory()->create(['title' => 'Group', 'title2' => 'Value']);

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Count::make('count');
        $livewire->getTable()
            ->columns([
                Tables\Columns\TextColumn::make('title2')->summarize($summarizer),
            ]);

        $state = $livewire->getTableSummarySelectedState($livewire->getAllTableSummaryQuery());

        expect($summarizer->selectedState($state[0])->getState())->toEqual(4);

        $livewire->tableGrouping = 'title';

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getAllTableSummaryQuery(),
            fn ($query) => $group->groupQuery($query, app(Post::class)),
        );

        expect($summarizer->selectedState($state['Group'])->getState())->toEqual(4);
    });
});

describe('ranges', function (): void {
    it('can get the range of values in a column', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'range', [$posts->min('rating'), $posts->max('rating')]);
    });

    it('can get the range of values in a column on this pagination page', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'range', [$posts->take(10)->min('rating'), $posts->take(10)->max('rating')], isCurrentPaginationPageOnly: true);
    });

    it('can get the range of a subset of values in a column', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'published_range', [$posts->where('is_published', true)->min('rating'), $posts->where('is_published', true)->max('rating')]);
    });

    it('can get the range of a subset of values in a column on this pagination page', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'published_range', [$posts->take(10)->where('is_published', true)->min('rating'), $posts->take(10)->where('is_published', true)->max('rating')], isCurrentPaginationPageOnly: true);
    });

    it('can get the range of values from a relationship in a column', function (): void {
        $posts = Post::factory()->count(20)->create();
        $posts->each(
            static fn (Post $post, int $index) => $post->author()->update(['name' => sprintf('Author %02d', $index)]),
        );

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('author.name', 'range', [$posts->min('author.name'), $posts->max('author.name')]);
    });

    it('can get the range of values from a relationship in a column on this pagination page', function (): void {
        $posts = Post::factory()->count(20)->create();
        $posts->each(
            static fn (Post $post, int $index) => $post->author()->update(['name' => sprintf('Author %02d', $index)]),
        );

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('author.name', 'range', [$posts->take(10)->min('author.name'), $posts->take(10)->max('author.name')], isCurrentPaginationPageOnly: true);
    });

    it('can scope relationship summaries with `query()` on soft-deletable models', function (): void {
        Post::factory()
            ->for(User::factory()->state(['name' => 'Published author']), 'author')
            ->create(['is_published' => true]);
        Post::factory()
            ->for(User::factory()->state(['name' => 'Draft author']), 'author')
            ->create(['is_published' => false]);
        Post::factory()
            ->for(User::factory()->state(['name' => 'Deleted author']), 'author')
            ->trashed()
            ->create(['is_published' => true]);

        $livewire = livewire(PostsTable::class);

        // Keep `SoftDeletingScope` active instead of letting `TrashedFilter` remove it.
        $livewire->instance()->getTable()->filters([]);

        $livewire->assertTableColumnSummarySet('author.name', 'published_range', ['Published author', 'Published author']);
    });

    it('retains search, filters and page limits for relationship summaries', function (): void {
        foreach (range(1, 12) as $index) {
            Post::factory()->for(User::factory()->state(['name' => sprintf('Author %02d', $index)]), 'author')
                ->create(['title' => 'Included', 'is_published' => true]);
        }

        Post::factory()->for(User::factory()->state(['name' => 'Excluded by search']), 'author')
            ->create(['title' => 'Other', 'is_published' => true]);
        Post::factory()->for(User::factory()->state(['name' => 'Excluded by filter']), 'author')
            ->create(['title' => 'Included', 'is_published' => false]);

        livewire(PostsTable::class)
            ->searchTable('Included')
            ->filterTable('is_published')
            ->assertTableColumnSummarySet('author.name', 'range', ['Author 01', 'Author 12'])
            ->assertTableColumnSummarySet('author.name', 'range', ['Author 01', 'Author 10'], isCurrentPaginationPageOnly: true);
    });

    it('summarizes relationships from ordered table queries with and without a limit', function (): void {
        Post::factory()->for(User::factory()->state(['name' => 'First author']), 'author')->create();
        Post::factory()->for(User::factory()->state(['name' => 'Second author']), 'author')->create();

        $summarizer = Tables\Columns\Summarizers\Range::make();
        Tables\Columns\TextColumn::make('author.name')->summarize($summarizer);

        expect($summarizer->query(Post::query()->orderBy('posts.id'))->getState())
            ->toEqual(['First author', 'Second author'])
            ->and($summarizer->query(Post::query()->orderByDesc('posts.id')->limit(1))->getState())
            ->toEqual(['Second author', 'Second author']);
    });
});

describe('sums', function (): void {
    it('can sum values in a column', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'sum', $posts->sum('rating'));
    });

    it('can sum values in a column on this pagination page', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'sum', $posts->take(10)->sum('rating'), isCurrentPaginationPageOnly: true);
    });

    it('can sum subset of values in a column', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'published_sum', $posts->where('is_published', true)->sum('rating'));
    });

    it('can sum subset of values in a column on this pagination page', function (): void {
        $posts = Post::factory()->count(20)->create();

        livewire(PostsTable::class)
            ->assertCanSeeTableRecords($posts->take(10))
            ->assertTableColumnSummarySet('rating', 'published_sum', $posts->take(10)->where('is_published', true)->sum('rating'), isCurrentPaginationPageOnly: true);
    });

    it('only summarizes rows admitted by the forward relationship and table query', function (string $relationship, int $expected): void {
        $author = User::factory()->create();
        Post::factory()->for($author, 'author')->create(['rating' => 3, 'is_published' => false]);
        Post::factory()->for($author, 'author')->create(['rating' => 7, 'is_published' => true]);
        Post::factory()->for($author, 'author')->trashed()->create(['rating' => 50]);
        Post::factory()->create(['rating' => 90]);

        $summarizer = Tables\Columns\Summarizers\Sum::make();
        Tables\Columns\TextColumn::make("{$relationship}.rating")
            ->inverseRelationship('author')
            ->summarize($summarizer);

        expect($summarizer->query(User::query()->whereKey($author))->getState())->toEqual($expected);

        $summarizer->using(fn (QueryBuilder $query) => $query->sum('posts.rating'));

        expect($summarizer->getState())->toEqual($expected);
    })->with(['published posts' => ['publishedPosts', 7], 'latest post' => ['latestPost', 7]]);

    it('only summarizes pivot-constrained related rows', function (): void {
        $owner = User::factory()->create();
        $otherOwner = User::factory()->create();
        $ownedTeam = Team::factory()->create(['budget' => 13]);
        $memberTeam = Team::factory()->create(['budget' => 41]);
        $owner->teams()->attach($ownedTeam, ['role' => 'owner']);
        $owner->teams()->attach($memberTeam, ['role' => 'member']);
        $otherOwner->teams()->attach($memberTeam, ['role' => 'owner']);

        $summarizer = Tables\Columns\Summarizers\Sum::make();
        Tables\Columns\TextColumn::make('ownedTeams.budget')->summarize($summarizer);

        expect($summarizer->query(User::query()->whereKey($owner))->getState())->toEqual(13);
    });

    it('summarizes every pivot record with `allowDuplicates()`', function (): void {
        $ticket = Ticket::factory()->create();
        $department = Department::factory()->create();

        foreach ([3, 5, 7] as $quantity) {
            $ticket->departments()->attach($department, ['quantity' => $quantity]);
        }

        $livewire = livewire(TicketDepartmentsReorderableTable::class, [
            'ticketKey' => $ticket->getKey(),
            'duplicates' => true,
            'isPaginated' => true,
        ])->instance();
        $count = Tables\Columns\Summarizers\Count::make('count');
        $sum = Tables\Columns\Summarizers\Sum::make('sum');
        $livewire->getTable()
            ->columns([
                Tables\Columns\TextColumn::make('name')->summarize($count),
                Tables\Columns\TextColumn::make('quantity')->summarize($sum),
                Tables\Columns\TextColumn::make('tickets_count')->counts('tickets'),
            ])
            ->defaultSort('department_ticket.id');
        $livewire->tableRecordsPerPage = 2;
        $livewire->flushCachedTableRecords();

        [$state] = $livewire->getTableSummarySelectedState($query = $livewire->getAllTableSummaryQuery());

        expect($count->selectedState($state)->getState())->toEqual(3)
            ->and($sum->selectedState($state)->getState())->toEqual(15)
            ->and($sum->query($query)->selectedState([])->getState())->toEqual(15);

        [$state] = $livewire->getTableSummarySelectedState($query = $livewire->getPageTableSummaryQuery());

        expect($count->selectedState($state)->getState())->toEqual(2)
            ->and($sum->selectedState($state)->getState())->toEqual(8)
            ->and($sum->query($query)->selectedState([])->getState())->toEqual(8);
    });

    it('retains constraints through nested relationships without multiplying shared rows', function (): void {
        $author = User::factory()->create();
        $team = Team::factory()->create(['budget' => 13]);
        $otherTeam = Team::factory()->create(['budget' => 41]);
        $author->teams()->attach($team, ['role' => 'owner']);
        $author->teams()->attach($otherTeam, ['role' => 'member']);
        $posts = Post::factory()->for($author, 'author')->count(2)->create();

        $summarizer = Tables\Columns\Summarizers\Sum::make();
        Tables\Columns\TextColumn::make('author.ownedTeams.budget')->summarize($summarizer);

        expect($summarizer->query(Post::query()->whereKey($posts->modelKeys()))->getState())->toEqual(13);
    });

    it('summarizes the forward self-relationship without guessing its inverse', function (): void {
        $connection = QueryBuilderItem::query()->getConnection();
        $originalPrefix = $connection->getTablePrefix();
        $connection->setTablePrefix('fo_');

        try {
            $parent = QueryBuilderItem::query()->create(['length' => 100]);
            $child = $parent->children()->create(['length' => 7]);
            $child->children()->create(['length' => 29]);
            $otherParent = QueryBuilderItem::query()->create(['length' => 200]);
            $otherParent->children()->create(['length' => 61]);

            $summarizer = Tables\Columns\Summarizers\Sum::make();
            Tables\Columns\TextColumn::make('children.length')->summarize($summarizer);

            expect($summarizer->query(QueryBuilderItem::query()->whereKey($parent))->getState())->toEqual(7);
        } finally {
            $connection->setTablePrefix($originalPrefix);
        }
    });
});

describe('group summary rendering', function (): void {
    it('summarizes date groups without splitting times on the same day', function (string $column): void {
        foreach ([
            ['2026-01-01 00:00:00', 3],
            ['2026-01-01 23:59:59', 5],
            ['2026-01-02 00:00:00', 11],
            [null, 17],
        ] as [$date, $rating]) {
            Post::factory()
                ->for(User::factory()->state(['email_verified_at' => $date]), 'author')
                ->create(['published_at' => $date, 'rating' => $rating]);
        }

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Sum::make('sum');
        $livewire->getTable()
            ->columns([
                Tables\Columns\TextColumn::make('rating')->summarize($summarizer),
            ])
            ->defaultGroup(Tables\Grouping\Group::make('date')->column($column)->date());

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getTable()->getQuery(),
            fn ($query) => $group->groupQuery($query, app(Post::class)),
        );

        expect($state)->toHaveCount(3)->toHaveKeys(['2026-01-01', '2026-01-02', ''])
            ->and($summarizer->selectedState($state['2026-01-01'])->getState())->toEqual(8)
            ->and($summarizer->selectedState($state['2026-01-02'])->getState())->toEqual(11)
            ->and($summarizer->selectedState($state[''])->getState())->toEqual(17);
    })->with([
        'date column' => 'published_at',
        'relationship date column' => 'author.email_verified_at',
    ]);

    it('summarizes groups of a column with a reserved name', function (bool $isDate): void {
        DatabaseSchema::table('posts', static function (Blueprint $table): void {
            $table->dateTime('order')->nullable();
        });

        foreach ([
            ['2026-01-01 08:00:00', 3],
            ['2026-01-01 08:00:00', 5],
            ['2026-01-02 08:00:00', 11],
        ] as [$order, $rating]) {
            Post::factory()->create(['order' => $order, 'rating' => $rating]);
        }

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Sum::make('sum');
        $livewire->getTable()
            ->columns([
                Tables\Columns\TextColumn::make('rating')->summarize($summarizer),
            ])
            ->defaultGroup(Tables\Grouping\Group::make('order')->date($isDate));

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getTable()->getQuery(),
            fn ($query) => $group->groupQuery($query, app(Post::class)),
        );

        expect(collect($state)->map(fn (array $groupState): mixed => $summarizer->selectedState($groupState)->getState())->sort()->values()->all())
            ->toEqual([8, 11]);
    })->with([
        'column' => false,
        'date column' => true,
    ]);

    it('summarizes groups with decimal keys separately', function (): void {
        DatabaseSchema::table('posts', static function (Blueprint $table): void {
            $table->double('hours')->nullable();
        });

        $posts = collect([[1, 3], [1.25, 5], [1.5, 7], [1.5, 11]])
            ->map(fn (array $post): Post => Post::factory()->create(['hours' => $post[0], 'rating' => $post[1]]));

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Sum::make('sum');
        $livewire->getTable()
            ->columns([
                Tables\Columns\TextColumn::make('rating')->summarize($summarizer),
            ])
            ->defaultGroup(Tables\Grouping\Group::make('hours'));

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getTable()->getQuery(),
            fn ($query) => $group->groupQuery($query, app(Post::class)),
        );

        // Databases format decimals differently, so use the key that rendering looks up for each post.
        $getPostState = fn (int $index): mixed => $summarizer->selectedState($state[$group->getStringKey($posts[$index]->fresh())])->getState();

        expect($state)->toHaveCount(3)
            ->and($getPostState(0))->toEqual(3)
            ->and($getPostState(1))->toEqual(5)
            ->and($getPostState(2))->toEqual(18);
    });

    it('retains the current owner when grouping a `BelongsToMany` table by a relationship', function (): void {
        $owner = User::factory()->create();
        $otherOwner = User::factory()->create();
        $sharedTeam = Team::factory()->create(['budget' => 13]);
        $otherTeam = Team::factory()->create(['company_id' => $sharedTeam->company_id, 'budget' => 71]);
        $owner->teams()->attach($sharedTeam, ['role' => 'owner']);
        $otherOwner->teams()->attach([$sharedTeam->id, $otherTeam->id], ['role' => 'member']);

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Sum::make('sum');
        $livewire->getTable()
            ->query(null)
            ->relationship(fn () => $owner->teams()->withPivot('id'))
            ->columns([
                Tables\Columns\TextColumn::make('name'),
                Tables\Columns\TextColumn::make('budget')->summarize($summarizer),
            ])
            ->defaultGroup(Tables\Grouping\Group::make('company.name'));

        $group = $livewire->getTableGrouping();
        $query = $livewire->getTable()->getQuery();
        $state = $livewire->getTableSummarySelectedState(
            $query,
            fn ($query) => $group->groupQuery($query, app(Team::class)),
        );

        $summarizer->selectedState(array_values($state)[0]);

        expect($summarizer->getState())->toEqual(13);
    });

    it('summarizes groups of a pivot column', function (bool $allowsDuplicates): void {
        $ticket = Ticket::factory()->create();

        foreach ([[10, 3], [20, 5], [20, 7]] as [$price, $quantity]) {
            $ticket->departments()->attach(Department::factory()->create(), ['price' => $price, 'quantity' => $quantity]);
        }

        $livewire = livewire(TicketDepartmentsReorderableTable::class, [
            'ticketKey' => $ticket->getKey(),
            'duplicates' => $allowsDuplicates,
        ])->instance();
        $summarizer = Tables\Columns\Summarizers\Sum::make('sum');
        $livewire->getTable()
            ->columns([
                Tables\Columns\TextColumn::make('quantity')->summarize($summarizer),
            ])
            ->defaultGroup(Tables\Grouping\Group::make('price'));

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getAllTableSummaryQuery(),
            fn ($query) => $group->groupQuery($query, app(Department::class)),
        );

        expect($state)->toHaveCount(2)->toHaveKeys([10, 20])
            ->and($summarizer->selectedState($state[10])->getState())->toEqual(3)
            ->and($summarizer->selectedState($state[20])->getState())->toEqual(12);
    })->with([
        'unique records' => false,
        'duplicate records' => true,
    ]);

    it('summarizes groups of a related column that the pivot table also has', function (): void {
        $ticket = Ticket::factory()->create();

        foreach ([['2026-01-01', 3], ['2026-01-02', 5], ['2026-01-02', 7]] as [$createdAt, $quantity]) {
            $ticket->departments()->attach(Department::factory()->create(['created_at' => $createdAt]), ['quantity' => $quantity]);
        }

        $livewire = livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey()])->instance();
        $summarizer = Tables\Columns\Summarizers\Sum::make('sum');
        $livewire->getTable()
            ->columns([
                Tables\Columns\TextColumn::make('quantity')->summarize($summarizer),
            ])
            ->defaultGroup(
                Tables\Grouping\Group::make('created_at')
                    ->date()
                    ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $query->orderBy('departments.created_at', $direction)),
            );

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getAllTableSummaryQuery(),
            fn ($query) => $group->groupQuery($query, app(Department::class)),
        );

        expect($state)->toHaveCount(2)
            ->and($summarizer->selectedState($state['2026-01-01'])->getState())->toEqual(3)
            ->and($summarizer->selectedState($state['2026-01-02'])->getState())->toEqual(12);
    });

    it('applies the global scopes of the related model when grouping by a relationship', function (): void {
        $activeAuthor = User::factory()->create(['name' => 'Shared name', 'status' => 'active']);
        $inactiveAuthor = User::factory()->create(['name' => 'Shared name', 'status' => 'inactive']);
        Post::factory()->create(['author_id' => $activeAuthor->id, 'rating' => 2]);
        Post::factory()->create(['author_id' => $inactiveAuthor->id, 'rating' => 40]);

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Sum::make('sum');
        $livewire->getTable()
            ->columns([
                Tables\Columns\TextColumn::make('rating')->summarize($summarizer),
            ]);
        $livewire->tableGrouping = 'activeAuthor.name';

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getTable()->getQuery(),
            fn ($query) => $group->groupQuery($query, app(Post::class)),
        );

        expect($state)->toHaveKeys(['Shared name', ''])
            ->and($summarizer->selectedState($state['Shared name'])->getState())->toEqual(2)
            ->and($summarizer->selectedState($state[''])->getState())->toEqual(40);
    });

    it('keeps the scopes removed by the relationship when grouping by it', function (): void {
        $trashedTicket = Ticket::factory()->create();
        TicketMessage::factory()->count(2)->create(['ticket_id' => $trashedTicket->id]);
        $trashedTicket->delete();

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Count::make('count');
        $livewire->getTable()
            ->query(TicketMessage::query())
            ->columns([
                Tables\Columns\TextColumn::make('id')->summarize($summarizer),
            ])
            ->defaultGroup(Tables\Grouping\Group::make('ticket.id'));

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getTable()->getQuery(),
            fn ($query) => $group->groupQuery($query, app(TicketMessage::class)),
        );

        expect($state)->toHaveKey($trashedTicket->id)
            ->and($summarizer->selectedState($state[$trashedTicket->id])->getState())->toEqual(2);
    });

    it('summarizes table queries that select from a sub-query when grouping by a relationship', function (): void {
        $author = User::factory()->create(['name' => 'Author', 'score' => 7]);
        Post::factory()->count(2)->create(['author_id' => $author->id]);

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Sum::make('sum');
        $livewire->getTable()
            ->query(Post::query()->fromSub(
                Post::query()
                    ->withoutGlobalScopes()
                    ->select(['posts.*', 'joined_authors.score'])
                    ->join('users as joined_authors', 'joined_authors.id', '=', 'posts.author_id'),
                'posts',
            ))
            ->columns([
                Tables\Columns\TextColumn::make('score')->summarize($summarizer),
            ]);
        $livewire->tableGrouping = 'author.name';

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getTable()->getQuery(),
            fn ($query) => $group->groupQuery($query, app(Post::class)),
        );

        expect($summarizer->selectedState($state['Author'])->getState())->toEqual(14);
    });

    it('summarizes groups of a relationship to the same table', function (): void {
        Post::resolveRelationUsing('sortParent', fn (Post $post) => $post->belongsTo(Post::class, 'sort'));

        $target = Post::factory()->create(['title' => 'Target']);
        Post::factory()->create(['title' => 'First', 'sort' => $target->id]);
        Post::factory()->create(['title' => 'Second', 'sort' => $target->id]);

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Count::make('count');
        $livewire->getTable()
            ->columns([
                Tables\Columns\TextColumn::make('id')->summarize($summarizer),
            ])
            ->defaultGroup(Tables\Grouping\Group::make('sortParent.title'));

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getTable()->getQuery(),
            fn ($query) => $group->groupQuery($query, app(Post::class)),
        );

        expect($state)->toHaveKeys(['Target', ''])
            ->and($summarizer->selectedState($state['Target'])->getState())->toEqual(2);
    });

    it('summarizes groups of a relationship that returns many records', function (): void {
        $author = User::factory()->create();
        Post::factory()->create(['author_id' => $author->id, 'title' => 'Shared title']);

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Count::make('count');
        $livewire->getTable()
            ->query(User::query())
            ->columns([
                Tables\Columns\TextColumn::make('id')->summarize($summarizer),
            ])
            ->defaultGroup(Tables\Grouping\Group::make('posts.title')->orderQueryUsing(fn ($query) => $query));

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getTable()->getQuery(),
            fn ($query) => $group->groupQuery($query, app(User::class)),
        );

        expect($summarizer->selectedState($state['Shared title'])->getState())->toEqual(1);
    });

    it('applies the constraints of a relationship that returns many records when grouping by it', function (): void {
        $author = User::factory()->create();
        Post::factory()->create(['author_id' => $author->id, 'title' => 'Shared title', 'is_published' => true]);
        Post::factory()->create(['author_id' => User::factory()->create()->id, 'title' => 'Shared title', 'is_published' => false]);

        $livewire = livewire(PostsTable::class)->instance();
        $summarizer = Tables\Columns\Summarizers\Count::make('count');
        $livewire->getTable()
            ->query(User::query())
            ->columns([
                Tables\Columns\TextColumn::make('id')->summarize($summarizer),
            ])
            ->defaultGroup(Tables\Grouping\Group::make('publishedPosts.title')->orderQueryUsing(fn ($query) => $query));

        $group = $livewire->getTableGrouping();
        $state = $livewire->getTableSummarySelectedState(
            $livewire->getTable()->getQuery(),
            fn ($query) => $group->groupQuery($query, app(User::class)),
        );

        expect($summarizer->selectedState($state['Shared title'])->getState())->toEqual(1);
    });

    it('renders summaries for groups with non-text-safe keys', function (string $groupKey): void {
        $driver = DB::connection()->getDriverName();

        if (($driver === 'pgsql') || (($driver !== 'sqlite') && ! mb_check_encoding($groupKey, 'UTF-8'))) {
            $this->markTestSkipped('The database text column does not support this group key.');
        }

        Post::factory()->create(['title' => $groupKey, 'rating' => 7]);
        Post::factory()->create(['title' => $groupKey, 'rating' => 11]);
        Post::factory()->create(['title' => 'ordinary', 'rating' => 3]);

        $livewire = livewire(TestTableWithNonTextGroupKeys::class)->assertOk();
        $column = $livewire->instance()->getTable()->getColumn('rating');
        $query = $livewire->instance()->getTableGrouping()->scopeQueryByKey(Post::query(), $groupKey);

        expect($column->getSummarizers($query))->toHaveKey('sum')
            ->and($column->getSummarizer('sum')->query($query)->selectedState([])->getState())->toEqual(18);
    })->with([
        'null byte' => ["group\0key"],
        'invalid UTF-8' => ["group\xFFkey"],
    ]);

    it('caches summary visibility by query structure and typed bindings', function (): void {
        $evaluations = 0;
        $summarizer = Tables\Columns\Summarizers\Sum::make()
            ->hidden(function () use (&$evaluations): bool {
                return (++$evaluations % 2) === 0;
            });
        $queries = [
            null,
            Post::query()->where('title', 'first'),
            Post::query()->where('title', 'second'),
            Post::query()->where('content', 'second'),
            Post::query()->where('rating', 1),
            Post::query()->where('rating', '1'),
            Post::query()->where('rating', true),
            Post::query()->where('rating', 1.0),
            Post::query()->where('rating', null),
            Post::query()->whereIn('title', ['a', 'bc']),
            Post::query()->whereIn('title', ['ab', 'c']),
            Post::query()->whereIn('title', ['bc', 'a']),
            Post::query()->where('title', "group\0key"),
            Post::query()->where('title', "group\xFFkey"),
            Post::query()->where('title', "group\xFEkey"),
            Post::query()->where('title', "quote'\\?\r\n☃"),
            Post::query()->where('created_at', new DateTimeImmutable('2026-01-02 03:04:05 UTC')),
            Post::query()->withGlobalScope('title', static fn (Builder $query) => $query->where('title', 'scoped first')),
            Post::query()->withGlobalScope('title', static fn (Builder $query) => $query->where('title', 'scoped second')),
            Post::query()->withoutGlobalScopes()->beforeQuery(static fn (QueryBuilder $query) => $query->where('rating', 7)),
            Post::query()->withoutGlobalScopes()->beforeQuery(static fn (QueryBuilder $query) => $query->where('rating', 9)),
        ];
        $connection = DB::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();

        try {
            foreach ($queries as $index => $query) {
                $expected = ($index % 2) === 1;

                expect($summarizer->query($query)->isHidden())->toBe($expected)
                    ->and($summarizer->query($query ? clone $query : null)->isVisible())->toBe(! $expected)
                    ->and($evaluations)->toBe($index + 1);
            }

            foreach (array_reverse($queries, preserve_keys: true) as $index => $query) {
                expect($summarizer->query($query)->isHidden())->toBe(($index % 2) === 1);
            }

            expect($evaluations)->toBe(count($queries));
            expect($connection->getQueryLog())->toBeEmpty();
        } finally {
            $connection->disableQueryLog();
        }
    });

    it('does not mutate the summary query when caching visibility', function (): void {
        $query = Post::query()->withoutGlobalScopes();
        $query->getQuery()->beforeQuery(static fn (QueryBuilder $query) => $query->where('rating', 7));
        $evaluations = 0;
        $summarizer = Tables\Columns\Summarizers\Sum::make()
            ->query($query)
            ->visible(function () use (&$evaluations): bool {
                $evaluations++;

                return true;
            });

        expect($summarizer->isVisible())->toBeTrue()
            ->and($summarizer->isVisible())->toBeTrue()
            ->and($evaluations)->toBe(1)
            ->and($query->getQuery()->getBindings())->toBeEmpty()
            ->and((clone $query)->toSql())->toContain('where')
            ->and($query->getQuery()->getBindings())->toBeEmpty();
    });

    it('supports non-serializable string bindings in summary visibility queries', function (): void {
        Post::factory()->create(['title' => 'group', 'rating' => 13]);
        $binding = new class implements Stringable
        {
            public function __toString(): string
            {
                return 'group';
            }
        };
        $evaluations = 0;
        $column = Tables\Columns\TextColumn::make('rating')->summarize(
            Tables\Columns\Summarizers\Sum::make('sum')
                ->visible(function () use (&$evaluations): bool {
                    $evaluations++;

                    return true;
                }),
        );
        $query = Post::query()->where('title', $binding);

        expect($column->getSummarizers($query))->toHaveKey('sum')
            ->and($column->getSummarizer('sum')->query($query)->getState())->toEqual(13)
            ->and($column->getSummarizers(Post::query()->where('title', clone $binding)))->toHaveKey('sum')
            ->and($evaluations)->toBe(1);
    });

    it('renders group summaries when page and all-table summaries are disabled', function (): void {
        Post::factory()->count(5)->create(['is_published' => true]);

        livewire(TestTableWithGroupSummariesOnly::class)
            ->assertSeeHtml('fi-ta-summary-row')
            ->assertDontSeeHtml('fi-ta-summary-header-row');
    });

    it('renders the trailing group summary when the next page starts a different group', function (): void {
        Post::factory()->count(10)->create(['title' => 'A']);
        Post::factory()->create(['title' => 'B']);

        livewire(PostsTable::class)
            ->set('tableRecordsPerPage', 10)
            ->set('tableGrouping', 'title')
            ->assertSee('A summary')
            ->assertDontSee('B summary');
    });

    it('does not render the trailing group summary when the next page continues the same group', function (): void {
        Post::factory()->count(15)->create(['title' => 'A']);

        livewire(PostsTable::class)
            ->set('tableRecordsPerPage', 10)
            ->set('tableGrouping', 'title')
            ->assertDontSee('A summary');
    });

    it('renders the trailing group summary with cursor pagination when the next page starts a different group', function (): void {
        Post::factory()->count(10)->create(['title' => 'A']);
        Post::factory()->create(['title' => 'B']);

        livewire(PostsTableWithCursorPagination::class)
            ->set('tableRecordsPerPage', 10)
            ->set('tableGrouping', 'title')
            ->assertSee('A summary')
            ->assertDontSee('B summary');
    });

    it('does not render the trailing group summary with cursor pagination when the next page continues the same group', function (): void {
        Post::factory()->count(15)->create(['title' => 'A']);

        livewire(PostsTableWithCursorPagination::class)
            ->set('tableRecordsPerPage', 10)
            ->set('tableGrouping', 'title')
            ->assertDontSee('A summary');
    });
});

describe('custom database summaries', function (): void {
    beforeEach(function (): void {
        $databaseConnection = DB::connection();

        config()->set('database.connections.native-summary', ['driver' => 'native-summary']);
        DB::extend('native-summary', static function () use ($databaseConnection): Connection {
            $connection = new class($databaseConnection->getPdo(), $databaseConnection->getDatabaseName(), $databaseConnection->getTablePrefix(), ['driver' => 'native-summary', 'name' => 'native-summary']) extends Connection
            {
                public function query()
                {
                    return new class($this, $this->getQueryGrammar(), $this->getPostProcessor()) extends QueryBuilder
                    {
                        public function from($table, $as = null)
                        {
                            if (! is_string($table)) {
                                throw new LogicException('This driver does not support SQL subqueries.');
                            }

                            return parent::from($table, $as);
                        }

                        public function selectRaw($expression, array $bindings = []): never
                        {
                            throw new LogicException('This driver does not support raw SQL selections.');
                        }

                        public function toRawSql(): never
                        {
                            throw new LogicException('This driver does not support compiling SQL.');
                        }

                        public function get($columns = ['*'])
                        {
                            // SQLite requires a limit when executing an offset-only native query.
                            if ($this->offset && ($this->limit === null)) {
                                return $this->clone()->limit(PHP_INT_MAX)->get($columns);
                            }

                            return parent::get($columns);
                        }
                    };
                }
            };
            $connection->setQueryGrammar($databaseConnection->getQueryGrammar());
            $connection->setPostProcessor($databaseConnection->getPostProcessor());

            return $connection;
        });
    });

    it('preserves query-specific scopes in relationship summaries', function (string $scope): void {
        Post::factory()->for(User::factory()->state(['name' => 'Allowed']), 'author')->create(['rating' => 17]);
        Post::factory()->for(User::factory()->state(['name' => 'Excluded']), 'author')->create(['rating' => 41]);

        $summarizer = Tables\Columns\Summarizers\Range::make();
        Tables\Columns\TextColumn::make('author.name')->summarize($summarizer);

        $query = Post::on('native-summary')->withGlobalScope($scope, static fn (Builder $query): Builder => $query->where('rating', 17));

        expect($summarizer->query($query)->getState())->toEqual(['Allowed', 'Allowed']);
    })->with(['permissions', SoftDeletingScope::class]);

    it('retains forward relationship constraints in native summaries', function (): void {
        $author = User::factory()->create();
        Post::factory()->for($author, 'author')->create(['rating' => 3, 'is_published' => false]);
        Post::factory()->for($author, 'author')->create(['rating' => 7, 'is_published' => true]);
        Post::factory()->for($author, 'author')->trashed()->create(['rating' => 50, 'is_published' => true]);
        Post::factory()->create(['rating' => 90, 'is_published' => true]);

        $summarizer = Tables\Columns\Summarizers\Sum::make();
        Tables\Columns\TextColumn::make('publishedPosts.rating')->inverseRelationship('author')->summarize($summarizer);

        expect($summarizer->query(User::on('native-summary')->whereKey($author))->getState())->toEqual(7);
    });

    it('retains nested forward constraints without multiplying shared records in native summaries', function (): void {
        $author = User::factory()->create();
        $ownedTeam = Team::factory()->create(['budget' => 13]);
        $memberTeam = Team::factory()->create(['budget' => 41]);
        $author->teams()->attach($ownedTeam, ['role' => 'owner']);
        $author->teams()->attach($memberTeam, ['role' => 'member']);
        $posts = Post::factory()->for($author, 'author')->count(2)->create();
        $otherAuthor = User::factory()->create();
        $otherAuthor->teams()->attach($ownedTeam, ['role' => 'owner']);
        $posts->push(Post::factory()->for($otherAuthor, 'author')->create());

        $summarizer = Tables\Columns\Summarizers\Sum::make();
        Tables\Columns\TextColumn::make('author.ownedTeams.budget')->summarize($summarizer);

        expect($summarizer->query(Post::on('native-summary')->whereKey($posts->modelKeys()))->getState())->toEqual(13);
    });

    it('uses the supplied source window for native relationship summaries without a table', function (?int $limit, int $offset, array $expected): void {
        Post::factory()->for(User::factory()->state(['name' => 'First']), 'author')->create();
        Post::factory()->for(User::factory()->state(['name' => 'Second']), 'author')->create();

        $summarizer = Tables\Columns\Summarizers\Range::make();
        Tables\Columns\TextColumn::make('author.name')->summarize($summarizer);
        $query = Post::on('native-summary')->select('title')->orderByDesc('posts.id')->offset($offset);

        if ($limit !== null) {
            $query->limit($limit);
        }

        expect($summarizer->query($query)->getState())->toEqual($expected);
    })->with([
        [1, 0, ['Second', 'Second']],
        [0, 0, [null, null]],
        [null, 1, ['First', 'First']],
        [1, 10, [null, null]],
    ]);

    it('rejects native `MorphTo` summaries even when the source is empty', function (): void {
        Image::factory()->for(Post::factory(), 'imageable')->create();

        $summarizer = Tables\Columns\Summarizers\Count::make();
        Tables\Columns\TextColumn::make('imageable.id')->summarize($summarizer);

        expect(fn (): mixed => $summarizer->query(Image::on('native-summary')->whereKey([]))->getState())
            ->toThrow(LogicException::class, 'Native relationship summaries require');
    });

    it('preserves filters, scopes, page boundaries and summary callbacks without SQL subqueries', function (): void {
        foreach ([0, 2, 7, 11, 29, 53, 97] as $rating) {
            Post::factory()->create(['rating' => $rating, 'is_published' => in_array($rating, [2, 11, 53], true)]);
        }

        Post::factory()->create(['rating' => 199])->delete();

        $livewire = livewire(TestTableWithNativeSummaries::class)
            ->set('tableRecordsPerPage', 5)
            ->assertOk()
            ->assertTableColumnSummarySet('rating', 'sum', 199)
            ->assertTableColumnSummarySet('rating', 'average', 199 / 6)
            ->assertTableColumnSummarySet('rating', 'count', 6)
            ->assertTableColumnSummarySet('rating', 'range', [2, 97])
            ->assertTableColumnSummarySet('rating', 'published', 66)
            ->assertTableColumnSummarySet('rating', 'sum', 197, isCurrentPaginationPageOnly: true)
            ->assertTableColumnSummarySet('rating', 'average', 197 / 5, isCurrentPaginationPageOnly: true)
            ->assertTableColumnSummarySet('rating', 'count', 5, isCurrentPaginationPageOnly: true)
            ->assertTableColumnSummarySet('rating', 'range', [7, 97], isCurrentPaginationPageOnly: true)
            ->assertTableColumnSummarySet('rating', 'published', 64, isCurrentPaginationPageOnly: true)
            ->call('gotoPage', 2)
            ->assertTableColumnSummarySet('rating', 'sum', 2, isCurrentPaginationPageOnly: true)
            ->assertTableColumnSummarySet('rating', 'count', 1, isCurrentPaginationPageOnly: true)
            ->assertTableColumnSummarySet('rating', 'sum', 199);

        $iconCounts = $livewire->instance()->getTable()->getColumn('is_published')->getSummarizer('icons')
            ->query(Post::on('native-summary')->withoutGlobalScopes()->where('rating', 2)->orWhere('rating', 7))
            ->getState();

        expect(collect($iconCounts)->flatten()->all())->toBe([1, 1]);
    });

    it('preserves a selected and limited source before applying summary callbacks', function (): void {
        foreach ([2, 7, 11, 29, 53, 97] as $rating) {
            Post::factory()->create(['rating' => $rating, 'is_published' => in_array($rating, [2, 11, 53], true)]);
        }

        $column = livewire(TestTableWithNativeSummaries::class)->instance()->getTable()->getColumn('rating');
        $query = Post::on('native-summary')->select(['title', 'rating'])->orderBy('rating', 'desc')->offset(1)->limit(3);

        expect($column->getSummarizer('sum')->query($query)->getState())->toBe(93)
            ->and($column->getSummarizer('published')->query($query)->getState())->toBe(64)
            ->and($column->getSummarizer('range')->query($query)->getState())->toEqual([11, 53])
            ->and($column->getSummarizer('sum')->using(static fn (QueryBuilder $query): mixed => $query->max('rating') - $query->min('rating'))->getState())->toBe(42);

        expect($column->getSummarizer('sum')->using(null)->query(static fn (QueryBuilder $query): QueryBuilder => $query)->getState())->toBe(93);

        $summarizer = $column->getSummarizer('sum')->using(null)
            ->query(Post::on('native-summary')->where('is_published', true))
            ->query(static fn (QueryBuilder $query): QueryBuilder => $query->clone()->where('rating', 11)->orWhere('rating', 29));

        expect($summarizer->getState())->toBe(11);

        expect($summarizer->query(Post::on('native-summary')->withoutGlobalScopes())->query(static fn (QueryBuilder $query): QueryBuilder => $query)->getState())->toBe(199);
    });

    it('summarizes empty source windows', function (int $offset, int $limit): void {
        Post::factory()->create(['rating' => 13]);

        $column = livewire(TestTableWithNativeSummaries::class)->instance()->getTable()->getColumn('rating');
        $query = Post::on('native-summary')->withoutGlobalScopes()
            ->where('rating', 13)->orWhere('rating', 17)
            ->orderBy('id')->offset($offset)->limit($limit);

        expect($column->getSummarizer('sum')->query($query)->getState())->toBe(0)
            ->and($column->getSummarizer('average')->query($query)->getState())->toBeNull()
            ->and($column->getSummarizer('count')->query($query)->getState())->toBe(0)
            ->and($column->getSummarizer('range')->query($query)->getState())->toBe([null, null]);
    })->with([[0, 0], [10, 5]]);

    it('evaluates visibility for each native summary query', function (): void {
        Post::factory()->create(['rating' => 13]);

        $summarizer = livewire(TestTableWithNativeSummaries::class)->instance()->getTable()->getColumn('rating')->getSummarizer('sum')
            ->visible(static fn (Builder $query): bool => $query->count() > 0);

        expect($summarizer->query(Post::on('native-summary')->where('rating', 13))->isVisible())->toBeTrue()
            ->and($summarizer->query(Post::on('native-summary')->where('rating', 17))->isVisible())->toBeFalse();
    });

    it('rejects transformed source queries rather than returning misleading native summaries', function (): void {
        $summarizer = livewire(TestTableWithNativeSummaries::class)->instance()->getTable()->getColumn('rating')->getSummarizer('sum');

        foreach ([
            Post::on('native-summary')->distinct(),
            Post::on('native-summary')->groupBy('rating'),
            Post::on('native-summary')->having('rating', '>', 0),
            Post::on('native-summary')->union(Post::on('native-summary')),
            Post::on('native-summary')->unionAll(Post::on('native-summary')),
        ] as $query) {
            expect(fn (): mixed => $summarizer->query($query)->getState())->toThrow(LogicException::class, 'Native database summaries do not support');
        }
    });

    it('rejects joins only when source pagination cannot preserve joined rows', function (): void {
        Post::factory()->create(['rating' => 13]);
        User::factory()->count(2)->create();

        $summarizer = livewire(TestTableWithNativeSummaries::class)->instance()->getTable()->getColumn('rating')->getSummarizer('sum');
        $query = Post::on('native-summary')->crossJoin('users')->orderBy('posts.id');

        expect($summarizer->query($query)->getState())->toBe(39)
            ->and(fn (): mixed => $summarizer->query($query->clone()->limit(1))->getState())->toThrow(LogicException::class, 'joins')
            ->and(fn (): mixed => $summarizer->query($query->clone()->offset(1))->getState())->toThrow(LogicException::class, 'joins');
    });

    it('renders summaries for ordinary and date groups without SQL grouping', function (string $group): void {
        Post::factory()->create(['title' => 'First', 'rating' => 13, 'created_at' => '2026-01-01 09:00:00']);
        Post::factory()->create(['title' => 'First', 'rating' => 17, 'created_at' => '2026-01-01 15:00:00']);
        Post::factory()->create(['title' => 'Second', 'rating' => 41, 'created_at' => '2026-01-02 09:00:00']);

        $livewire = livewire(TestTableWithNativeSummaries::class)->set('tableGrouping', $group)->assertOk();
        $table = $livewire->instance()->getTable();
        $query = $table->getGrouping()->scopeQuery($livewire->instance()->getAllTableSummaryQuery(), Post::query()->oldest('id')->first());

        expect($table->getColumn('rating')->getSummarizer('sum')->query($query)->getState())->toBe(30);
    })->with(['title', 'created_at']);
});

describe('responsive summary rendering', function (): void {
    it('renders summaries with unsupported responsive breakpoints', function (): void {
        Post::factory()->create();

        livewire(TestTableWithResponsiveSummaryFallbacks::class)
            ->assertOk();
    });

    it('renders summaries when all columns use `hidden()`', function (): void {
        Post::factory()->create();

        livewire(TestTableWithResponsiveSummaryFallbacks::class)
            ->set('hideAllColumns', true)
            ->assertOk();
    });
});

describe('group summaries in the header', function (): void {
    beforeEach(function (): void {
        Post::factory()->create(['title' => 'A', 'rating' => 13]);
        Post::factory()->create(['title' => 'A', 'rating' => 17]);
        Post::factory()->create(['title' => 'B', 'rating' => 41]);
    });

    it('renders group summaries in the group header instead of a trailing row', function (): void {
        livewire(TestTableWithGroupSummariesInHeader::class)
            ->assertSeeInOrder(['Total 30', 'Rating 13', 'Rating 17', 'Total 41', 'Rating 41'])
            ->assertDontSeeHtml('fi-ta-summary-row');
    });

    it('renders a trailing group summary row by default', function (): void {
        livewire(TestTableWithGroupSummariesInHeader::class, ['summariesInHeader' => false])
            ->assertSeeInOrder(['Rating 13', 'Rating 17', 'Total 30', 'Rating 41', 'Total 41'])
            ->assertSeeHtml('fi-ta-summary-row');
    });

    it('renders the summary of the whole group when the group continues on the next page', function (): void {
        Post::factory()->count(10)->create(['title' => 'A', 'rating' => 1]);

        livewire(TestTableWithGroupSummariesInHeader::class)
            ->set('tableRecordsPerPage', 5)
            ->assertSee('Total 40')
            ->assertDontSee('Total 41');
    });

    it('renders the group checkbox alongside group summaries in the header', function (): void {
        livewire(TestTableWithGroupSummariesInHeader::class, ['isSelectable' => true])
            ->assertSeeHtml('fi-ta-group-checkbox')
            ->assertSeeInOrder(['Total 30', 'Rating 13']);
    });

    it('renders group summaries before the records of a content grid', function (): void {
        livewire(TestTableWithGroupSummariesInHeader::class, ['hasContentGrid' => true])
            ->assertSeeHtml('fi-ta-group-summary')
            ->assertSeeInOrder(['Total 30', 'Rating 13', 'Rating 17', 'Total 41', 'Rating 41']);
    });

    it('does not move group summaries into the header when only groups are rendered', function (): void {
        livewire(TestTableWithGroupSummariesInHeader::class, ['isGroupsOnly' => true])
            ->assertSeeHtml('fi-ta-summary-row')
            ->assertSeeInOrder(['Total 30', 'Total 41']);
    });

    it('keeps group summaries in a trailing row when no column before them is visible at every breakpoint', function (): void {
        livewire(TestTableWithGroupSummariesInHeader::class, ['isTitleResponsive' => true])
            ->assertSeeHtml('fi-ta-summary-row')
            ->assertSeeInOrder(['Rating 13', 'Rating 17', 'Total 30', 'Rating 41', 'Total 41']);
    });

    it('renders group summaries in the header when another column before them is visible at every breakpoint', function (): void {
        livewire(TestTableWithGroupSummariesInHeader::class, ['isTitleResponsive' => true, 'hasContentColumn' => true])
            ->assertDontSeeHtml('fi-ta-summary-row')
            ->assertSeeInOrder(['Total 30', 'Rating 13', 'Rating 17', 'Total 41', 'Rating 41']);
    });

    it('aligns group header summaries and checkboxes with the record cells in the browser', function (?string $checkboxPosition, ?string $actionsPosition): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $page = visit('/group-summaries-in-header-browser-test?' . http_build_query(array_filter([
            'checkboxPosition' => $checkboxPosition,
            'actionsPosition' => $actionsPosition,
        ])));

        $measureAlignment = <<<'JS'
            (() => {
                const headerRow = document.querySelector('.fi-ta-group-header-row')
                const recordRow = headerRow.nextElementSibling
                const isAligned = (first, second) => {
                    if (! first || ! second) {
                        return first === second
                    }

                    const firstBox = first.getBoundingClientRect()
                    const secondBox = second.getBoundingClientRect()

                    return (Math.abs(firstBox.left - secondBox.left) < 1) && (Math.abs(firstBox.right - secondBox.right) < 1)
                }

                return {
                    summary: isAligned(headerRow.querySelector('.fi-ta-text-summary')?.closest('td'), recordRow.querySelector('.fi-ta-cell-rating')),
                    checkbox: isAligned(headerRow.querySelector('.fi-ta-group-selection-cell'), recordRow.querySelector('.fi-ta-selection-cell')),
                    width: Math.abs(headerRow.getBoundingClientRect().width - recordRow.getBoundingClientRect().width) < 1,
                }
            })()
            JS;

        expect($page->script($measureAlignment))->toBe(['summary' => true, 'checkbox' => true, 'width' => true]);

        $page->click('.fi-ta-group-header >> nth=0');

        expect($page->script(<<<'JS'
            (() => {
                const headerRow = document.querySelector('.fi-ta-group-header-row')

                return [
                    headerRow.querySelector('.fi-ta-text-summary').checkVisibility(),
                    headerRow.nextElementSibling.checkVisibility(),
                ]
            })()
            JS))->toBe([true, false]);
    })->with([
        'without selection' => [null],
        'checkboxes before cells' => ['before'],
        'checkboxes after cells' => ['after'],
    ])->with([
        'without record actions' => [null],
        'record actions before cells' => ['before_cells'],
        'record actions before columns' => ['before_columns'],
        'record actions after columns' => ['after_columns'],
        'record actions after cells' => ['after_cells'],
    ]);

    it('keeps group header summaries aligned with responsive columns in the browser', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $page = visit('/group-summaries-in-header-browser-test?isTitleResponsive=1');

        $measureAlignment = <<<'JS'
            (() => {
                const headerRow = document.querySelector('.fi-ta-group-header-row')
                const summaryBox = headerRow.querySelector('.fi-ta-text-summary').closest('td').getBoundingClientRect()
                const ratingBox = headerRow.nextElementSibling.querySelector('.fi-ta-cell-rating').getBoundingClientRect()

                return (Math.abs(summaryBox.left - ratingBox.left) < 1) && (Math.abs(summaryBox.right - ratingBox.right) < 1)
            })()
            JS;

        expect($page->resize(1280, 800)->script($measureAlignment))->toBeTrue()
            ->and($page->resize(700, 800)->script($measureAlignment))->toBeTrue();
    });

    it('renders group summaries in the header without accessibility issues in the browser', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $page = visit('/group-summaries-in-header-browser-test?checkboxPosition=before&actionsPosition=after_cells');

        $page
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        $page->inDarkMode()->assertNoAccessibilityIssues();
    });

    it('keeps the group checkbox beside the group title above the summaries when stacked on mobile in the browser', function (string $checkboxPosition): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $page = visit('/group-summaries-in-header-browser-test?' . http_build_query([
            'checkboxPosition' => $checkboxPosition,
            'stackedOnMobile' => 1,
        ]))->resize(390, 844);

        expect($page->script(<<<'JS'
            (() => {
                const headerRow = document.querySelector('.fi-ta-group-header-row')
                const titleBox = headerRow.querySelector('.fi-ta-group-header-cell').getBoundingClientRect()
                const checkboxBox = headerRow.querySelector('.fi-ta-group-selection-cell').getBoundingClientRect()
                const summaryBox = headerRow.querySelector('.fi-ta-group-header-summary-cell:has(.fi-ta-text-summary)').getBoundingClientRect()

                return [
                    Math.abs(titleBox.top - checkboxBox.top) < 1,
                    checkboxBox.left > titleBox.left,
                    summaryBox.top >= titleBox.bottom,
                ]
            })()
            JS))->toBe([true, true, true]);
    })->with([
        'checkboxes before cells' => ['before'],
        'checkboxes after cells' => ['after'],
    ]);
});

class TestTableWithNativeSummaries extends PostsTable
{
    public function table(Table $table): Table
    {
        return $table
            ->query(Post::on('native-summary')->where('rating', '>', 0))
            ->defaultSort('id', 'desc')
            ->groups([
                Tables\Grouping\Group::make('title'),
                Tables\Grouping\Group::make('created_at')->date(),
            ])
            ->columns([
                Tables\Columns\TextColumn::make('title'),
                Tables\Columns\IconColumn::make('is_published')->boolean()->summarize(
                    Tables\Columns\Summarizers\Count::make('icons')->icons(),
                ),
                Tables\Columns\TextColumn::make('rating')->summarize([
                    Tables\Columns\Summarizers\Sum::make('sum'),
                    Tables\Columns\Summarizers\Average::make('average'),
                    Tables\Columns\Summarizers\Count::make('count'),
                    Tables\Columns\Summarizers\Range::make('range'),
                    Tables\Columns\Summarizers\Sum::make('published')->query(static fn (QueryBuilder $query): QueryBuilder => $query->where('is_published', true)),
                ]),
            ]);
    }
}

describe('custom data summaries', function (): void {
    it('discovers configured summaries without evaluating visibility when no query is supplied', function (): void {
        $summarizer = Tables\Columns\Summarizers\Summarizer::make('summary')
            ->visible(fn (Builder $query): never => throw new LogicException('Structural discovery evaluated visibility'));
        $hiddenSummarizer = Tables\Columns\Summarizers\Summarizer::make('hidden')->hidden();
        $column = Tables\Columns\TextColumn::make('rating')->summarize([$summarizer, $hiddenSummarizer]);

        expect($column->getSummarizers())->toBe(['summary' => $summarizer, 'hidden' => $hiddenSummarizer])
            ->and($column->getSummarizers(null))->toBe($column->getSummarizers())
            ->and($column->getSummarizer('summary'))->toBe($summarizer)
            ->and($column->getSummarizer('hidden'))->toBe($hiddenSummarizer)
            ->and($column->hasSummary())->toBeTrue()
            ->and($column->hasSummary(null))->toBeTrue()
            ->and($column->getVisibleSummarizers(null))->toBe([]);
    });

    it('does not execute or render hidden summarizers without a query', function (): void {
        livewire(TestTableWithCustomDataSummaries::class)
            ->assertSee('Visible custom summary')
            ->assertSee('Nullable query summary')
            ->assertSee('Typed component summary')
            ->assertDontSee('Hidden custom summary')
            ->assertDontSee('Invisible custom summary')
            ->assertDontSee('Required query summary');
    });

    it('does not render summary rows when all custom-data summarizers are hidden', function (): void {
        Tables\Columns\Summarizers\Summarizer::configureUsing(
            fn (Tables\Columns\Summarizers\Summarizer $summarizer) => $summarizer->hidden(),
            during: function (): void {
                $livewire = livewire(TestTableWithCustomDataSummaries::class)
                    ->assertDontSeeHtml('fi-ta-summary-row');

                expect($livewire->instance()->getTable()->hasSummary(null))->toBeTrue();
            },
        );
    });

    it('preserves summarizer lookup, typed visibility and query callbacks when the query is null', function (): void {
        Post::factory()->create(['is_published' => true, 'rating' => 7]);
        Post::factory()->create(['is_published' => false, 'rating' => 13]);
        $summarizer = Tables\Columns\Summarizers\Summarizer::make('summary')
            ->visible(fn (?Builder $query): bool => ! $query instanceof Builder)
            ->query(fn ($query) => $query)
            ->using(fn ($query): int => $query?->sum('rating') ?? 17);
        $column = Tables\Columns\TextColumn::make('rating')->summarize($summarizer);

        expect($column->getVisibleSummarizers(Post::query()))->toBe([])
            ->and($column->getVisibleSummarizers(null))->toBe(['summary' => $summarizer])
            ->and($column->getSummarizers(Post::query()))->toBe([])
            ->and($column->getSummarizers())->toBe(['summary' => $summarizer])
            ->and($column->getSummarizers(null))->toBe($column->getSummarizers())
            ->and($column->hasSummary(null))->toBeTrue()
            ->and($column->getSummarizer('summary'))->toBe($summarizer)
            ->and($summarizer->hasQueryModificationCallback())->toBeTrue()
            ->and($summarizer->getState())->toBe(20)
            ->and($column->getSummarizers(fn ($query) => $query->where('is_published', true)))->toBe([])
            ->and($summarizer->getState())->toBe(7);
    });
});

class TestTableWithCustomDataSummaries extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => [1 => ['name' => 'Item', 'amount' => 7]])
            ->columns([
                Tables\Columns\TextColumn::make('name'),
                Tables\Columns\TextColumn::make('amount')->summarize([
                    Tables\Columns\Summarizers\Summarizer::make('visible')
                        ->label('Visible custom summary')
                        ->visible(fn (): bool => true)
                        ->using(fn ($query): int => $query === null ? 7 : 0),
                    Tables\Columns\Summarizers\Summarizer::make('nullable')
                        ->label('Nullable query summary')
                        ->visible(fn (?Builder $query): bool => ! $query instanceof Builder)
                        ->using(fn (): int => 11),
                    Tables\Columns\Summarizers\Summarizer::make('component')
                        ->label('Typed component summary')
                        ->visible(fn (self $livewire): bool => $livewire instanceof self)
                        ->using(fn (): int => 19),
                    Tables\Columns\Summarizers\Summarizer::make('required_query')
                        ->label('Required query summary')
                        ->visible(fn (Builder $query): bool => $query->exists())
                        ->using(fn (): never => throw new LogicException('Query-dependent summarizer executed')),
                    Tables\Columns\Summarizers\Summarizer::make('hidden')
                        ->label('Hidden custom summary')
                        ->hidden()
                        ->using(fn (): never => throw new LogicException('Hidden summarizer executed')),
                    Tables\Columns\Summarizers\Summarizer::make('invisible')
                        ->label('Invisible custom summary')
                        ->visible(false)
                        ->using(fn (): never => throw new LogicException('Invisible summarizer executed')),
                ]),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithNonTextGroupKeys extends PostsTable
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->groups([
                Tables\Grouping\Group::make('title')
                    ->getTitleFromRecordUsing(static fn (Post $record): string => bin2hex($record->title)),
            ])
            ->defaultGroup('title');
    }
}

class TestTableWithResponsiveSummaryFallbacks extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public bool $hideAllColumns = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->hidden(fn (): bool => $this->hideAllColumns)
                    ->visibleFrom('unknown'),
                Tables\Columns\TextColumn::make('rating')
                    ->hidden(fn (): bool => $this->hideAllColumns)
                    ->hiddenFrom('base')
                    ->summarize(Tables\Columns\Summarizers\Count::make()),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithGroupSummariesOnly extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                Tables\Columns\TextColumn::make('title'),
                Tables\Columns\TextColumn::make('rating')
                    ->summarize([
                        Tables\Columns\Summarizers\Sum::make('sum'),
                    ]),
            ])
            ->defaultGroup(
                Tables\Grouping\Group::make('is_published'),
            )
            ->summaries(pageCondition: false, allTableCondition: false);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithGroupSummariesInHeader extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public bool $summariesInHeader = true;

    public bool $isSelectable = false;

    public bool $hasContentGrid = false;

    public bool $isGroupsOnly = false;

    public bool $isTitleResponsive = false;

    public bool $hasContentColumn = false;

    public function table(Table $table): Table
    {
        $columns = [
            Tables\Columns\TextColumn::make('title')
                ->hiddenFrom($this->isTitleResponsive ? 'md' : null),
            ...($this->hasContentColumn ? [Tables\Columns\TextColumn::make('content')] : []),
            Tables\Columns\TextColumn::make('rating')
                ->prefix('Rating ')
                ->summarize(
                    Tables\Columns\Summarizers\Sum::make('sum')
                        ->formatStateUsing(fn (mixed $state): string => "Total {$state}"),
                ),
        ];

        return $table
            ->query(Post::query())
            ->defaultSort('id')
            ->columns($this->hasContentGrid ? [Tables\Columns\Layout\Stack::make($columns)] : $columns)
            ->contentGrid($this->hasContentGrid ? ['md' => 2] : null)
            ->defaultGroup(
                Tables\Grouping\Group::make('title')->summariesInHeader($this->summariesInHeader),
            )
            ->groupsOnly($this->isGroupsOnly)
            ->toolbarActions($this->isSelectable ? [BulkAction::make('process')] : [])
            ->summaries(pageCondition: false, allTableCondition: false);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}
