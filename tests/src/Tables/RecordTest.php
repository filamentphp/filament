<?php

use Filament\Actions\Action;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Livewire\PaginatedPostsReorderableTable;
use Filament\Tests\Fixtures\Livewire\PostsReorderableTable;
use Filament\Tests\Fixtures\Livewire\PostsTable;
use Filament\Tests\Fixtures\Livewire\ScopedTicketDepartmentsTable;
use Filament\Tests\Fixtures\Livewire\TeamPostsReorderableTable;
use Filament\Tests\Fixtures\Livewire\TicketDepartmentsReorderableTable;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\DepartmentTicket;
use Filament\Tests\Fixtures\Models\HiddenDepartmentTicket;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Tables\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can list records', function (): void {
    $posts = Post::factory()->count(10)->create();

    livewire(PostsTable::class)
        ->assertCanSeeTableRecords($posts);
});

describe('single-record relationship aggregates', function (): void {
    it('preserves aggregate-dependent callback decisions independently of column preferences', function (string $recordSource, bool $hidesAggregate, string $operation): void {
        $ticket = Ticket::factory()->create();
        $restricted = Department::factory()->create(['name' => 'Restricted']);
        $editable = Department::factory()->create(['name' => 'Editable']);
        Ticket::factory()->create()->departments()->attach($restricted);
        $ticket->departments()->attach([$restricted->getKey(), $editable->getKey()], ['quantity' => 7]);

        $component = livewire(AggregateRecordTable::class, [
            'ticketKey' => $ticket->getKey(),
            'recordSource' => $recordSource,
            'duplicates' => $recordSource === 'pivot',
        ]);

        if ($hidesAggregate) {
            $columns = $component->get('tableColumns');
            $columns[1]['isToggled'] = false;
            $component->call('applyTableColumnManager', $columns);
        }

        $table = $component->instance()->getTable();

        expect(array_keys($table->getVisibleColumns()))->toBe($hidesAggregate ? ['name'] : ['name', 'tickets_count']);
        $aggregate = $component->instance()->getTableRecords()->firstWhere('name', 'Restricted')->getAttribute('tickets_count');

        if ($hidesAggregate) {
            expect($aggregate)->toBeNull();
        } else {
            expect($aggregate)->toEqual(2);
        }

        foreach ([$restricted, $editable] as $department) {
            $key = (string) (($recordSource === 'pivot')
                ? DB::table('department_ticket')->where('ticket_id', $ticket->getKey())->where('department_id', $department->getKey())->value('id')
                : $department->getKey());

            if ($operation === 'inline') {
                $component->call('updateTableColumnState', 'name', $key, 'Updated');

                if ($department->is($restricted)) {
                    $component->assertReturned(['error' => __('filament-tables::table.columns.editable.unavailable')]);
                }
            } else {
                // Call the Livewire endpoint directly, without the test helper's visibility precheck.
                $component->call('mountAction', 'rename', [], ['table' => true, 'recordKey' => $key])
                    ->assertActionNotMounted();
            }

            expect($department->fresh()->name)->toBe($department->is($restricted) ? 'Restricted' : 'Updated');
        }

        expect($ticket->departments()->pluck('quantity')->all())->toEqual([7, 7]);
    })->with(['query', 'relationship', 'pivot'])->with([false, true])->with(['inline', 'action']);
});

it('resolves and counts eligible attachment keys with `allowDuplicates()`', function (bool $checksSelectability): void {
    $ticket = Ticket::factory()->create();
    $otherTicket = Ticket::factory()->create();
    $sales = Department::factory()->create(['name' => 'Sales']);
    $engineering = Department::factory()->create(['name' => 'Engineering']);
    $otherTicket->departments()->attach($sales);
    $otherTicket->departments()->attach($sales);
    $ticket->departments()->attach($sales, ['quantity' => 3]);
    $ticket->departments()->attach($sales, ['quantity' => 7]);
    $ticket->departments()->attach($engineering, ['quantity' => 9]);
    $expectedQuantities = $checksSelectability ? [3] : [3, 7];
    $expectedKeys = DB::table('department_ticket')->where('ticket_id', $ticket->getKey())->whereIn('quantity', $expectedQuantities)->orderBy('id')->pluck('id')->map(strval(...))->all();

    Table::configureUsing(
        static fn (Table $table): Table => $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->withGlobalScope(
                'projection',
                static fn (Builder $query): Builder => $query->select('departments.*')->withCount('tickets'),
            ))
            ->checkIfRecordIsSelectableUsing($checksSelectability ? static fn (Department $record): bool => $record->quantity !== 7 : null),
        during: function () use ($ticket, $expectedKeys, $expectedQuantities): void {
            $component = livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => true])->searchTable('Sales');

            expect($component->instance()->getAllSelectableTableRecordKeys())->toEqualCanonicalizing($expectedKeys);
            expect($component->instance()->getAllSelectableTableRecordsCount())->toBe(count($expectedQuantities));

            foreach ($expectedKeys as $index => $key) {
                $record = $component->instance()->getTableRecord($key);

                expect((int) $record->quantity)->toBe($expectedQuantities[$index]);
                expect($component->instance()->getTableRecordKey($record))->toBe($key);
            }
        },
    );
})->with([false, true]);

it('preserves related model key casts in selected records with `allowDuplicates()`', function (bool $shouldFetchRecords, ?int $chunkSize): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->create();
    $ticket->departments()->attach($department, ['quantity' => 3]);
    $pivotKey = DB::table('department_ticket')->value('id');
    $relationship = $ticket->departments()->withPivot('id')->using((new class extends Pivot
    {
        public $incrementing = true;

        protected $casts = ['quantity' => 'string'];
    })::class);
    $relationship->getRelated()->mergeCasts(['id' => 'string']);

    Table::configureUsing(
        static fn (Table $table): Table => $table->relationship(static fn () => $relationship),
        during: function () use ($ticket, $department, $pivotKey, $shouldFetchRecords, $chunkSize): void {
            $component = livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => true])
                ->set('selectedTableRecords', [(string) $pivotKey]);
            $records = $component->instance()->getSelectedTableRecords($shouldFetchRecords, $chunkSize);

            if (! $shouldFetchRecords) {
                expect($records->map(strval(...))->all())->toBe([(string) $department->getKey()]);

                return;
            }

            $record = $records->first();
            expect($record->quantity)->toBe('3');
            expect($record->getKey())->toBe((string) $department->getKey());
            expect($component->instance()->getTableRecordKey($record))->toBe((string) $pivotKey);
        },
    );
})->with([[true, null], [true, 1], [false, null]]);

describe('record link attributes', function (): void {
    it('can set `extraRecordLinkAttributes()`', function (): void {
        $table = livewire(PostsTable::class)->instance()->getTable();
        $table->extraRecordLinkAttributes(['data-test' => 'value']);

        $post = Post::factory()->create();
        $attributes = $table->getExtraRecordLinkAttributeBag($post);

        expect($attributes->get('data-test'))->toBe('value');
    });

    it('can evaluate `extraRecordLinkAttributes()` with a `Closure`', function (): void {
        $table = livewire(PostsTable::class)->instance()->getTable();
        $table->extraRecordLinkAttributes(fn ($record): array => [
            'data-id' => (string) $record->getKey(),
        ]);

        $post = Post::factory()->create();
        $attributes = $table->getExtraRecordLinkAttributeBag($post);

        expect($attributes->get('data-id'))->toBe((string) $post->getKey());
    });

    it('can merge `extraRecordLinkAttributes()`', function (): void {
        $table = livewire(PostsTable::class)->instance()->getTable();
        $table->extraRecordLinkAttributes(['data-test' => 'value1']);
        $table->extraRecordLinkAttributes(['data-test2' => 'value2'], merge: true);

        $post = Post::factory()->create();
        $attributes = $table->getExtraRecordLinkAttributeBag($post);

        expect($attributes->get('data-test'))->toBe('value1')
            ->and($attributes->get('data-test2'))->toBe('value2');
    });
});

/**
 * @param  Collection<int, Department>  $departments
 * @param  array<string, mixed>  $extraPivotData
 */
function attachDepartmentsWithSort(Ticket $ticket, Collection $departments, int $sortOffset = 1, array $extraPivotData = []): void
{
    foreach ($departments->values() as $index => $department) {
        $ticket->departments()->attach($department->getKey(), [
            'sort' => $sortOffset + $index,
            ...$extraPivotData,
        ]);
    }
}

/**
 * @return array<int, int>
 */
function pivotSortKeyedByDepartment(Ticket $ticket): array
{
    return DB::table('department_ticket')
        ->where('ticket_id', $ticket->getKey())
        ->pluck('sort', 'department_id')
        ->map(static fn ($sort): int => (int) $sort)
        ->all();
}

function postSort(int | string $postKey): ?int
{
    $sort = DB::table('posts')->where('id', $postKey)->value('sort');

    return is_null($sort) ? null : (int) $sort;
}

describe('browser reordering', function (): void {
    it('hides related-resource reorder controls in read-only relation managers', function (): void {
        Artisan::call('filament:assets');
        $owner = User::factory()->create();
        $this->actingAs($owner);
        Post::factory()->for($owner, 'author')->create(['title' => 'First', 'sort' => 1]);
        Post::factory()->for($owner, 'author')->create(['title' => 'Second', 'sort' => 2]);

        $page = visit('/table-reordering-browser-test?relationOwner=' . $owner->getKey());
        $page->assertSee('First')->assertSee('Second')
            ->assertMissing('[data-testid="toggle-reordering"]')
            ->assertMissing('[data-table-reorder-direction]')
            ->assertNoAccessibilityIssues();
        $page->inDarkMode()->assertNoAccessibilityIssues();
    });

    it('persists drag reordering and disables moves beyond table boundaries', function (bool $grid): void {
        Artisan::call('filament:assets');
        $posts = Post::factory()->count(3)->sequence(
            ['title' => 'Alpha', 'sort' => 1],
            ['title' => 'Beta', 'sort' => 2],
            ['title' => 'Gamma', 'sort' => 3],
        )->create();
        $this->actingAs(User::factory()->create());
        $page = visit('/table-reordering-browser-test?grid=' . (int) $grid);
        $recordControls = static fn (Post $post): string => ':has(> [data-table-reorder-label="' . $post->title . '"])';
        $firstUp = $recordControls($posts[0]) . ' [data-table-reorder-direction="up"]';
        $readOrder = 'Array.from(document.querySelectorAll("[data-table-reorder-label]")).map(element => element.getAttribute("data-table-reorder-label")).join(",")';
        $movesAreReady = 'Array.from(document.querySelectorAll("[data-table-reorder-direction]")).every(element => element.disabled || element.getAttribute("aria-disabled") !== "true")';

        $page->click('[data-testid="toggle-reordering"]')
            ->assertDisabled($firstUp)
            ->assertDisabled($recordControls($posts[2]) . ' [data-table-reorder-direction="down"]')
            ->assertScript('Array.from(document.querySelectorAll("[data-table-reorder-direction], .fi-ta-reorder-handle")).every(element => element.tabIndex === -1)', true);

        $page->drag($recordControls($posts[0]) . ' > .fi-ta-reorder-handle', $recordControls($posts[2]) . ' > .fi-ta-reorder-handle')
            ->assertScript($readOrder, 'Beta,Gamma,Alpha')
            ->assertScript($movesAreReady, true)
            ->assertDisabled($recordControls($posts[0]) . ' [data-table-reorder-direction="down"]')
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();
        expect(Post::query()->orderBy('sort')->pluck('id')->all())->toBe([$posts[1]->getKey(), $posts[2]->getKey(), $posts[0]->getKey()]);

        $page->drag($recordControls($posts[0]) . ' > .fi-ta-reorder-handle', $recordControls($posts[1]) . ' > .fi-ta-reorder-handle')
            ->assertScript($readOrder, 'Alpha,Beta,Gamma')
            ->assertScript($movesAreReady, true);

        expect(Post::query()->orderBy('sort')->pluck('id')->all())->toBe($posts->pluck('id')->all());

        $page->inDarkMode()
            ->click('[data-testid="toggle-reordering"]')
            ->assertDisabled($firstUp)
            ->assertNoAccessibilityIssues();
    })->with(['standard' => false, 'grid' => true]);

    it('hides unauthorized table reorder controls in both themes', function (): void {
        Artisan::call('filament:assets');
        Post::factory()->count(2)->sequence(['sort' => 1], ['sort' => 2])->create();
        $this->actingAs(User::factory()->create());
        $page = visit('/table-reordering-browser-test?authorized=0');
        $page
            ->assertMissing('[data-testid="toggle-reordering"]')
            ->assertMissing('[data-table-reorder-direction]')
            ->assertNoAccessibilityIssues();
        $page->inDarkMode()->assertNoAccessibilityIssues();
    });
});

describe('reordering', function (): void {
    it('moves array records through custom `reorderTable()` persistence', function (): void {
        $component = livewire(new class extends PostsReorderableTable
        {
            public function table(Table $table): Table
            {
                return parent::table($table)->query(null)->records(static fn (): array => [
                    'first-record' => ['title' => 'Alpha'],
                    'second-record' => ['title' => 'Beta'],
                    'third-record' => ['title' => 'Gamma'],
                ]);
            }

            public function reorderTable(array $order, int | string | null $draggedRecordKey = null): void
            {
                $this->beforeReorderingOrder = $order;
            }
        });

        $component->call('toggleTableReordering')
            ->call('moveTableRecord', 'second-record', 'down')
            ->assertSet('beforeReorderingOrder', ['first-record', 'third-record', 'second-record']);
    });

    it('uses `reorderRecords()` only for unsupported database drivers', function (string $direction, bool $usesUnsupportedDriver): void {
        $posts = Post::factory()->count(3)->sequence(['sort' => 1], ['sort' => 2], ['sort' => 3])->create(['rating' => 2]);
        $unsubmittedPost = Post::factory()->create(['rating' => 2, 'sort' => 10]);
        $excludedPost = Post::factory()->create(['rating' => 1, 'sort' => 20]);
        $order = [(string) $posts[1]->getKey(), (string) $posts[2]->getKey(), (string) $posts[0]->getKey(), (string) $excludedPost->getKey()];

        $component = livewire(new class extends PostsReorderableTable
        {
            public bool $usesUnsupportedDriver = false;

            /** @var array{keyColumn: string, orderColumn: string, orderedKeys: array<int, int | string>} | null */
            public ?array $reordered = null;

            /** @var array<int, int | string> */
            public array $matchingKeys = [];

            public function table(Table $table): Table
            {
                $component = $this;

                $query = new class(Post::query()->getQuery(), $component) extends Builder
                {
                    public function __construct(
                        QueryBuilder $query,
                        private readonly PostsReorderableTable $component,
                    ) {
                        parent::__construct($query);
                    }

                    public function getConnection(): Connection
                    {
                        return $this->component->usesUnsupportedDriver
                            ? new Connection(null, config: ['driver' => 'unsupported'])
                            : $this->query->getConnection();
                    }

                    public function reorderRecords(string $keyColumn, string $orderColumn, array $orderedKeys): void
                    {
                        $this->component->reordered = ['keyColumn' => $keyColumn, 'orderColumn' => $orderColumn, 'orderedKeys' => $orderedKeys];
                        $this->component->matchingKeys = $this->pluck($keyColumn)->all();
                    }
                };

                return parent::table($table)->query($query->setModel(new Post)->where('rating', 2));
            }
        }, ['direction' => $direction, 'usesUnsupportedDriver' => $usesUnsupportedDriver])
            ->call('reorderTable', $order)
            ->assertSet('beforeReorderingOrder', $order)
            ->assertSet('afterReorderingOrder', $order);

        $expectedKeys = $direction === 'desc' ? array_reverse($order) : $order;
        $expectedSorts = $usesUnsupportedDriver ? [1, 2, 3] : ($direction === 'desc' ? [1, 3, 2] : [3, 1, 2]);

        expect($component->get('reordered'))->toBe($usesUnsupportedDriver ? ['keyColumn' => 'id', 'orderColumn' => 'sort', 'orderedKeys' => $expectedKeys] : null)
            ->and($component->get('matchingKeys'))->toEqualCanonicalizing($usesUnsupportedDriver ? $posts->modelKeys() : [])
            ->and($posts->map(fn (Post $post): ?int => postSort($post->getKey()))->all())->toBe($expectedSorts)
            ->and(postSort($unsubmittedPost->getKey()))->toBe(10)
            ->and(postSort($excludedPost->getKey()))->toBe(20);
    })->with(['asc', 'desc'])->with(['unsupported' => true, 'supported' => false]);

    it('moves records in rendered order and respects boundaries and authorization', function (string $direction): void {
        $posts = Post::factory()->count(3)->sequence(['sort' => 1], ['sort' => 2], ['sort' => 3])->create();
        $orderedPosts = $direction === 'desc' ? $posts->reverse()->values() : $posts;
        $order = $orderedPosts->pluck('id')->map('strval')->all();
        $component = livewire(PostsReorderableTable::class, ['direction' => $direction]);

        $component->call('moveTableRecord', (string) $orderedPosts[0]->getKey(), 'down');
        expect($posts->map(fn (Post $post): int => postSort($post->getKey()))->all())->toBe([1, 2, 3]);

        $component->call('toggleTableReordering')
            ->call('moveTableRecord', $order[0], 'up')
            ->call('moveTableRecord', $order[2], 'down')
            ->call('moveTableRecord', 'missing', 'down')
            ->call('moveTableRecord', $order[0], 'sideways');

        expect($posts->map(fn (Post $post): int => postSort($post->getKey()))->all())->toBe([1, 2, 3]);

        $component->call('moveTableRecord', $order[0], 'down');
        [$order[0], $order[1]] = [$order[1], $order[0]];
        $component->assertSet('beforeReorderingOrder', $order)->assertSet('afterReorderingOrder', $order);

        expect(Post::query()->orderBy('sort', $direction)->pluck('id')->map('strval')->all())->toBe($order);

        $component->set('reorderAuthorized', false)->call('moveTableRecord', $order[0], 'down');
        expect(Post::query()->orderBy('sort', $direction)->pluck('id')->map('strval')->all())->toBe($order);
    })->with(['asc', 'desc']);

    it('reorders `BelongsToMany` pivot records', function (): void {
        $ticket = Ticket::factory()->create();
        $departments = Department::factory()->count(3)->create();
        attachDepartmentsWithSort($ticket, $departments);

        $order = $departments->pluck('id')->reverse()->values()->all();

        livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey()])
            ->call('reorderTable', $order);

        $sortByDepartment = pivotSortKeyedByDepartment($ticket);

        foreach ($order as $index => $departmentKey) {
            expect($sortByDepartment[$departmentKey])->toBe($index + 1);
        }
    });

    it('reorders `BelongsToMany` pivot records in the `desc` direction', function (): void {
        $ticket = Ticket::factory()->create();
        $departments = Department::factory()->count(3)->create();
        attachDepartmentsWithSort($ticket, $departments);

        $order = $departments->pluck('id')->values()->all();

        livewire(TicketDepartmentsReorderableTable::class, [
            'ticketKey' => $ticket->getKey(),
            'direction' => 'desc',
        ])
            ->call('reorderTable', $order);

        $sortByDepartment = pivotSortKeyedByDepartment($ticket);

        $count = count($order);

        foreach ($order as $index => $departmentKey) {
            expect($sortByDepartment[$departmentKey])->toBe($count - $index);
        }
    });

    it('reorders `BelongsToMany` pivot records when `allowDuplicates()` is enabled', function (): void {
        $ticket = Ticket::factory()->create();
        $departments = Department::factory()->count(3)->create();
        attachDepartmentsWithSort($ticket, $departments);

        $pivotKeys = DB::table('department_ticket')
            ->where('ticket_id', $ticket->getKey())
            ->orderBy('sort')
            ->pluck('id')
            ->all();

        $order = array_reverse($pivotKeys);

        livewire(TicketDepartmentsReorderableTable::class, [
            'ticketKey' => $ticket->getKey(),
            'duplicates' => true,
        ])
            ->call('reorderTable', $order);

        $sortByPivotKey = DB::table('department_ticket')
            ->where('ticket_id', $ticket->getKey())
            ->pluck('sort', 'id')
            ->map(static fn ($sort): int => (int) $sort)
            ->all();

        foreach ($order as $index => $pivotKey) {
            expect($sortByPivotKey[$pivotKey])->toBe($index + 1);
        }
    });

    it('reorders `BelongsToMany` pivot records with a `wherePivot()` constraint applied', function (): void {
        $ticket = Ticket::factory()->create();
        $departments = Department::factory()->count(3)->create();
        attachDepartmentsWithSort($ticket, $departments, extraPivotData: ['quantity' => 5]);

        $order = $departments->pluck('id')->reverse()->values()->all();

        livewire(TicketDepartmentsReorderableTable::class, [
            'ticketKey' => $ticket->getKey(),
            'minimumQuantity' => 5,
        ])
            ->call('reorderTable', $order);

        $sortByDepartment = pivotSortKeyedByDepartment($ticket);

        foreach ($order as $index => $departmentKey) {
            expect($sortByDepartment[$departmentKey])->toBe($index + 1);
        }
    });

    it('does not reorder excluded `BelongsToMany` pivot records without a configured pivot key', function (string $constraint): void {
        $ticket = Ticket::factory()->create();
        $excludedDepartment = Department::factory()->create();
        $admittedDepartment = Department::factory()->create();
        $ticket->departments()->attach($excludedDepartment, ['quantity' => 3, 'sort' => 10]);
        $ticket->departments()->attach($admittedDepartment, ['quantity' => 7, 'sort' => 20]);

        $relationship = $ticket->belongsToMany(Department::class)->withPivot(['quantity', 'sort']);

        if ($constraint === 'global scope') {
            $relationship->getQuery()->withGlobalScope('quantity', static fn (Builder $query): Builder => $query->where('department_ticket.quantity', 7));
        }

        Table::configureUsing(
            static fn (Table $table): Table => $table->relationship(static fn (): BelongsToMany => clone $relationship),
            during: static fn () => livewire(ScopedTicketDepartmentsTable::class, [
                'ticketKey' => $ticket->getKey(),
                'constraint' => $constraint,
            ])->call('reorderTable', [$admittedDepartment->getKey(), $excludedDepartment->getKey()]),
        );

        expect(DB::table('department_ticket')->where('ticket_id', $ticket->getKey())->where('department_id', $excludedDepartment->getKey())->value('sort'))->toEqual(10)
            ->and(DB::table('department_ticket')->where('ticket_id', $ticket->getKey())->where('department_id', $admittedDepartment->getKey())->value('sort'))->toEqual(1);
    })->with(['modifyQueryUsing', 'global scope']);

    it("does not reorder another parent's pivot records", function (): void {
        $departments = Department::factory()->count(3)->create();

        $ticket = Ticket::factory()->create();
        attachDepartmentsWithSort($ticket, $departments);

        $otherTicket = Ticket::factory()->create();
        attachDepartmentsWithSort($otherTicket, $departments, sortOffset: 100);

        $otherSortBefore = pivotSortKeyedByDepartment($otherTicket);

        $order = $departments->pluck('id')->reverse()->values()->all();

        livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey()])
            ->call('reorderTable', $order);

        expect(pivotSortKeyedByDepartment($otherTicket))->toEqual($otherSortBefore);
    });

    it('reorders `BelongsToMany` pivot records in a constant number of queries regardless of record count', function (): void {
        $measure = function (int $recordCount): int {
            $ticket = Ticket::factory()->create();
            $departments = Department::factory()->count($recordCount)->create();
            attachDepartmentsWithSort($ticket, $departments);

            $order = $departments->pluck('id')->reverse()->values()->all();

            $component = livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey()]);
            $component->instance()->getTable();

            DB::flushQueryLog();
            DB::enableQueryLog();

            $component->instance()->reorderTable($order);

            $queryCount = count(DB::getQueryLog());

            DB::disableQueryLog();

            return $queryCount;
        };

        expect($measure(20))->toBe($measure(3));
    });

    it('reorders `HasManyThrough` records without ambiguous key columns', function (): void {
        $team = Team::factory()->create();
        $author = User::factory()->for($team)->create();
        $posts = Post::factory()->count(3)->for($author, 'author')->create();
        $otherPost = Post::factory()->create(['sort' => 10]);

        $order = $posts->pluck('id')->reverse()->values()->all();

        livewire(TeamPostsReorderableTable::class, ['teamKey' => $team->getKey()])
            ->call('reorderTable', [...$order, $otherPost->getKey()]);

        foreach ($order as $index => $postKey) {
            expect(postSort($postKey))->toBe($index + 1);
        }

        expect(postSort($otherPost->getKey()))->toBe(10);
    });

    it('reorders records', function (): void {
        $posts = Post::factory()->count(3)->create();

        $order = $posts->pluck('id')->reverse()->values()->all();

        livewire(PostsReorderableTable::class)
            ->call('reorderTable', $order);

        foreach ($order as $index => $postKey) {
            expect(postSort($postKey))->toBe($index + 1);
        }
    });

    it('only moves the records that are shown when the table is filtered or paginated', function (string $direction, string $mode): void {
        $positions = range(1, 8);
        $posts = collect($direction === 'asc' ? $positions : array_reverse($positions))
            ->map(static fn (int $position): Post => Post::factory()->create(['sort' => $position * 10, 'is_published' => ($position % 2) === 0]));

        $component = livewire(PaginatedPostsReorderableTable::class, ['direction' => $direction])
            ->call('toggleTableReordering');

        $mode === 'filtered' ? $component->filterTable('published') : $component->call('gotoPage', 2);

        $shownKeys = $component->instance()->getTableRecords()->modelKeys();
        $component->call('moveTableRecord', (string) $shownKeys[0], 'down');

        $expectedKeys = $posts->map->getKey()->all();
        $firstIndex = array_search($shownKeys[0], $expectedKeys, true);
        $secondIndex = array_search($shownKeys[1], $expectedKeys, true);
        [$expectedKeys[$firstIndex], $expectedKeys[$secondIndex]] = [$expectedKeys[$secondIndex], $expectedKeys[$firstIndex]];

        expect(Post::query()->orderBy('sort', $direction)->pluck('id')->all())->toBe($expectedKeys)
            ->and(Post::query()->orderBy('sort')->pluck('sort')->all())->toEqual([10, 20, 30, 40, 50, 60, 70, 80]);
    })->with(['asc', 'desc'])->with(['filtered', 'paginated']);

    it('rotates non-consecutive positions when a filter queries the same table', function (): void {
        $posts = Post::factory()->count(4)->sequence(['sort' => 4], ['sort' => 6], ['sort' => 8], ['sort' => 12])->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table->filters([
                Filter::make('selected')->query(static fn (Builder $query): Builder => $query->whereIn('id', Post::query()->select('id')->where('sort', '!=', 6))),
            ]),
            during: static fn () => livewire(PostsReorderableTable::class)
                ->filterTable('selected')
                ->call('reorderTable', [$posts[3]->getKey(), $posts[0]->getKey(), $posts[2]->getKey()]),
        );

        expect($posts->map(static fn (Post $post): ?int => postSort($post->getKey()))->all())->toBe([8, 6, 12, 4]);
    });

    it('numbers only the current page when positions are missing or repeated', function (?int $position, string $direction): void {
        $posts = Post::factory()->count(5)->create(['sort' => $position]);

        $component = livewire(PaginatedPostsReorderableTable::class, ['direction' => $direction])
            ->call('toggleTableReordering')
            ->call('gotoPage', 2);

        $shownKeys = $component->instance()->getTableRecords()->modelKeys();
        expect($shownKeys)->toHaveCount(2);

        $component->call('reorderTable', array_reverse($shownKeys));

        expect(array_map(postSort(...), $shownKeys))->toBe($direction === 'asc' ? [2, 1] : [1, 2]);

        foreach (array_diff($posts->modelKeys(), $shownKeys) as $hiddenKey) {
            expect(postSort($hiddenKey))->toBe($position);
        }
    })->with(['null' => null, 'same position' => 0])->with(['asc', 'desc']);

    it('only moves the `BelongsToMany` pivot records that are shown', function (bool $duplicates, bool $hasPositions): void {
        $ticket = Ticket::factory()->create();
        $departments = collect(['Sales A', 'Support', 'Sales B', 'Billing'])
            ->map(static fn (string $name): Department => Department::factory()->create(['name' => $name]));

        foreach ($departments as $index => $department) {
            $ticket->departments()->attach($department, ['sort' => $hasPositions ? (($index + 1) * 10) : 0]);
        }

        $component = livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => $duplicates])
            ->call('toggleTableReordering')
            ->searchTableColumns(['name' => 'Sales']);

        $component->call('moveTableRecord', $component->instance()->getTableRecordKey($component->instance()->getTableRecords()->first()), 'down');

        expect(pivotSortKeyedByDepartment($ticket))->toEqual(array_combine(
            $departments->map->getKey()->all(),
            $hasPositions ? [30, 20, 10, 40] : [2, 0, 1, 0],
        ));
    })->with([false, true])->with([false, true]);

    it('ignores submitted `BelongsToMany` keys excluded by the active search', function (bool $duplicates): void {
        $ticket = Ticket::factory()->create();
        $departments = collect(['Sales A', 'Support', 'Sales B'])
            ->map(static fn (string $name): Department => Department::factory()->create(['name' => $name]));
        Ticket::factory()->create()->departments()->attach($departments[0]);

        foreach ($departments as $index => $department) {
            $ticket->departments()->attach($department, ['sort' => ($index + 1) * 10]);
        }

        $keys = $duplicates
            ? DB::table('department_ticket')->where('ticket_id', $ticket->getKey())->orderBy('id')->pluck('id')->all()
            : $departments->map->getKey()->all();

        livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => $duplicates])
            ->searchTableColumns(['name' => 'Sales'])
            ->call('reorderTable', [$keys[2], $keys[1], $keys[0]])
            ->assertHasNoErrors();

        expect(pivotSortKeyedByDepartment($ticket))->toEqual(array_combine($departments->map->getKey()->all(), [30, 20, 10]));
    })->with([false, true]);

    it('ignores empty excluded missing and repeated keys in a subset reorder payload', function (string $payload): void {
        $posts = Post::factory()->count(3)->sequence(
            ['sort' => 10, 'rating' => 2],
            ['sort' => 20, 'rating' => 1],
            ['sort' => 30, 'rating' => 2],
        )->create();

        $order = match ($payload) {
            'empty' => [],
            'excluded' => [$posts[1]->getKey()],
            'missing' => [PHP_INT_MAX],
            'repeated' => [$posts[0]->getKey(), (string) $posts[0]->getKey()],
        };

        Table::configureUsing(
            static fn (Table $table): Table => $table->modifyQueryUsing(static fn (Builder $query): Builder => $query->where('rating', 2)),
            during: static fn () => livewire(PostsReorderableTable::class)->call('reorderTable', $order)->assertHasNoErrors(),
        );

        expect($posts->map(static fn (Post $post): ?int => postSort($post->getKey()))->all())->toBe([10, 20, 30]);
    })->with(['empty', 'excluded', 'missing', 'repeated']);

    it('preserves the base query changes of `TrashedFilter` when reordering', function (string $source, bool $hasPositions): void {
        $ticket = Ticket::factory()->create();
        $records = ($source === 'model' ? Post::factory() : Department::factory())->count(5)->create();

        foreach ($records as $index => $record) {
            $position = $hasPositions ? (($index + 1) * 10) : 0;

            if ($source === 'model') {
                $record->update(['sort' => $position]);
            } else {
                $ticket->departments()->attach($record, ['sort' => $position]);
            }

            if (($index % 2) === 0) {
                $record->delete();
            }
        }

        $keys = $source === 'duplicate pivot'
            ? DB::table('department_ticket')->where('ticket_id', $ticket->getKey())->orderBy('id')->pluck('id')->all()
            : $records->modelKeys();

        Table::configureUsing(
            static fn (Table $table): Table => $table->filters([TrashedFilter::make()]),
            during: static fn () => livewire(
                $source === 'model' ? PostsReorderableTable::class : TicketDepartmentsReorderableTable::class,
                $source === 'model' ? [] : ['ticketKey' => $ticket->getKey(), 'duplicates' => $source === 'duplicate pivot'],
            )->filterTable('trashed', false)->call('reorderTable', [$keys[4], $keys[0]])->assertHasNoErrors(),
        );

        $positions = $source === 'model'
            ? DB::table('posts')->orderBy('id')->pluck('sort')->all()
            : DB::table('department_ticket')->where('ticket_id', $ticket->getKey())->orderBy('id')->pluck('sort')->all();

        expect($positions)->toEqual($hasPositions ? [50, 20, 30, 40, 10] : [2, 0, 0, 0, 1]);
    })->with(['model', 'pivot', 'duplicate pivot'])->with([false, true]);

    it('normalizes associative reorder payloads before assigning positions', function (): void {
        $posts = Post::factory()->count(2)->create();

        livewire(PostsReorderableTable::class)
            ->call('reorderTable', [98 => $posts[1]->getKey(), 99 => $posts[0]->getKey()]);

        expect(Post::query()->orderBy('sort')->pluck('id')->all())->toBe([
            $posts[1]->getKey(),
            $posts[0]->getKey(),
        ])->and(Post::query()->orderBy('sort')->pluck('sort')->all())->toBe([1, 2]);
    });

    it('reorders records in the `desc` direction', function (): void {
        $posts = Post::factory()->count(3)->create();

        $order = $posts->pluck('id')->values()->all();

        livewire(PostsReorderableTable::class, ['direction' => 'desc'])
            ->call('reorderTable', $order);

        $count = count($order);

        foreach ($order as $index => $postKey) {
            expect(postSort($postKey))->toBe($count - $index);
        }
    });

    it('reorders records in a constant number of queries regardless of record count', function (): void {
        $measure = function (int $recordCount): int {
            Post::query()->forceDelete();

            $posts = Post::factory()->count($recordCount)->sequence(static fn ($sequence): array => ['sort' => $sequence->index + 1])->create();

            $order = $posts->pluck('id')->reverse()->values()->all();

            $component = livewire(PostsReorderableTable::class);
            $component->instance()->getTable();

            DB::flushQueryLog();
            DB::enableQueryLog();

            $component->instance()->reorderTable($order);

            $queryCount = count(DB::getQueryLog());

            DB::disableQueryLog();

            return $queryCount;
        };

        expect($measure(20))->toBe($measure(3));
    });

    it('does not reorder records when the table is not reorderable', function (): void {
        $posts = Post::factory()->count(3)->create();

        $order = $posts->pluck('id')->reverse()->values()->all();

        livewire(PostsReorderableTable::class, ['reorderable' => false])
            ->call('reorderTable', $order);

        foreach ($posts as $post) {
            expect(postSort($post->getKey()))->toBeNull();
        }
    });

    it('calls the `beforeReordering()` and `afterReordering()` callbacks when reordering', function (): void {
        $posts = Post::factory()->count(3)->create();

        $order = $posts->pluck('id')->reverse()->values()->all();

        livewire(PostsReorderableTable::class)
            ->call('reorderTable', $order)
            ->assertSet('beforeReorderingOrder', $order)
            ->assertSet('afterReorderingOrder', $order);
    });
});

describe('configured pivot identity', function (): void {
    it('mutates only the admitted attachment', function (string $constraint, bool $duplicates, string $operation): void {
        $ticket = Ticket::factory()->create();
        $department = Department::factory()->create();
        $ticket->departments()->attach($department, ['quantity' => 3, 'price' => 30, 'sort' => 30]);
        $ticket->departments()->attach($department, ['quantity' => 7, 'price' => 70, 'sort' => 17]);
        $excluded = DB::table('department_ticket')->where('quantity', 3)->first();
        $admitted = DB::table('department_ticket')->where('quantity', 7)->first();
        $recordKey = (string) ($duplicates ? $admitted->id : $department->getKey());
        $component = livewire(ScopedTicketDepartmentsTable::class, ['ticketKey' => $ticket->getKey(), 'constraint' => $constraint, 'duplicates' => $duplicates]);

        if ($operation === 'inline') {
            $component->call('updateTableColumnState', 'price', $recordKey, 99)->assertHasNoErrors();
        } elseif ($operation === 'edit') {
            $component->callAction(TestAction::make('edit')->table($recordKey), ['price' => 99])->assertHasNoErrors();
        } elseif ($operation === 'detach') {
            $component->callAction(TestAction::make(DetachAction::class)->table($recordKey))->assertHasNoErrors();
        } else {
            $component->call('reorderTable', $duplicates ? [(string) $excluded->id, $recordKey] : [$recordKey])->assertHasNoErrors();
        }

        expect(DB::table('department_ticket')->where('id', $excluded->id)->first())->toEqual($excluded);

        if ($operation === 'detach') {
            expect(DB::table('department_ticket')->where('id', $admitted->id)->exists())->toBeFalse();
        } elseif ($operation === 'reorder') {
            expect(DB::table('department_ticket')->where('id', $admitted->id)->value('sort'))->toEqual(1);
        } else {
            expect(DB::table('department_ticket')->where('id', $admitted->id)->value('price'))->toEqual(99);
        }
    })->with(['wherePivot', 'withPivotValue', 'global scope', 'modifyQueryUsing'])->with([false, true])->with(['inline', 'edit', 'detach', 'reorder']);

    it('detaches only the admitted attachment in fetched and unfetched nonduplicate bulk actions', function (bool $fetchSelectedRecords, ?int $chunkSize, bool $usesCustomPivot): void {
        $ticket = Ticket::factory()->create();
        $department = Department::factory()->create();
        $ticket->departments()->attach($department, ['quantity' => 3]);
        $ticket->departments()->attach($department, ['quantity' => 7]);

        $relationship = ($usesCustomPivot ? $ticket->departments() : $ticket->belongsToMany(Department::class))->withPivot(['id', 'quantity']);

        Table::configureUsing(
            static fn (Table $table): Table => $table->relationship(static fn () => clone $relationship),
            during: static fn () => livewire(ScopedTicketDepartmentsTable::class, ['ticketKey' => $ticket->getKey(), 'constraint' => 'modifyQueryUsing', 'fetchSelectedRecords' => $fetchSelectedRecords, 'chunkSize' => $chunkSize])
                ->callTableBulkAction(DetachBulkAction::class, [$department->getKey()])
                ->assertHasNoErrors(),
        );

        expect($ticket->departments()->pluck('quantity')->all())->toEqual([3]);
    })->with([[true, null], [true, 1], [false, null]])->with([false, true]);

    it('identifies records by their primary key when the relationship uses another related key', function (string $operation): void {
        Schema::create('department_name_ticket', static function (Blueprint $table): void {
            $table->unsignedBigInteger('ticket_id');
            $table->string('department_name');
            $table->integer('quantity');
            $table->integer('sort');
        });

        try {
            $ticket = Ticket::factory()->create();
            $excludedDepartment = Department::factory()->create();
            $admittedDepartment = Department::factory()->create(['name' => 'Admitted']);
            // The excluded related key matches the admitted primary key.
            $excludedDepartment->update(['name' => (string) $admittedDepartment->getKey()]);

            $relationship = $ticket->belongsToMany(Department::class, 'department_name_ticket', 'ticket_id', 'department_name', 'id', 'name')
                ->withPivot(['quantity', 'sort']);
            $relationship->attach($excludedDepartment, ['quantity' => 3, 'sort' => 30]);
            $relationship->attach($admittedDepartment, ['quantity' => 7, 'sort' => 17]);
            $relationship->getQuery()->withGlobalScope('quantity', static fn (Builder $query): Builder => $query->where('department_name_ticket.quantity', 7));

            Table::configureUsing(
                static fn (Table $table): Table => $table->relationship(static fn () => clone $relationship),
                during: function () use ($admittedDepartment, $operation, $ticket): void {
                    $component = livewire(ScopedTicketDepartmentsTable::class, ['ticketKey' => $ticket->getKey(), 'fetchSelectedRecords' => $operation !== 'fetched bulk detach']);

                    match ($operation) {
                        'detach' => $component->callAction(TestAction::make(DetachAction::class)->table($admittedDepartment)),
                        'reorder' => $component->call('reorderTable', [(string) $admittedDepartment->getKey()]),
                        default => $component->callTableBulkAction(DetachBulkAction::class, [$admittedDepartment->getKey()]),
                    };

                    $component->assertHasNoErrors();
                },
            );

            $pivotRows = DB::table('department_name_ticket')->orderBy('sort')->pluck('sort', 'department_name')->map(static fn ($sort): int => (int) $sort)->all();

            expect($pivotRows)->toBe([
                ...($operation === 'reorder' ? ['Admitted' => 1] : []),
                $excludedDepartment->name => 30,
            ]);
        } finally {
            Schema::dropIfExists('department_name_ticket');
        }
    })->with(['detach', 'reorder', 'fetched bulk detach', 'unfetched bulk detach']);

    it('preserves a configured nonstandard string pivot key during scoped mutations', function (): void {
        Schema::create('configured_pivot_links', static function (Blueprint $table): void {
            $table->string('attachment_key')->primary();
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedBigInteger('department_id');
            $table->integer('quantity');
            $table->integer('price');
            $table->integer('sort');
        });

        try {
            $ticket = Ticket::factory()->create();
            $department = Department::factory()->create();
            $relationship = $ticket->belongsToMany(Department::class, 'configured_pivot_links', 'ticket_id', 'department_id')
                ->using(ConfiguredStringKeyPivot::class)->withPivot(['attachment_key', 'quantity', 'price', 'sort'])->as('attachment');
            $relationship->attach($department, ['attachment_key' => 'excluded-key', 'quantity' => 3, 'price' => 30, 'sort' => 30]);
            $relationship->attach($department, ['attachment_key' => 'admitted-key', 'quantity' => 7, 'price' => 70, 'sort' => 17]);
            $relationship->getQuery()->withGlobalScope('quantity', static fn (Builder $query): Builder => $query->where('configured_pivot_links.quantity', 7));

            Table::configureUsing(
                static fn (Table $table): Table => $table->relationship(static fn () => clone $relationship),
                during: function () use ($ticket, $department): void {
                    $component = livewire(ScopedTicketDepartmentsTable::class, ['ticketKey' => $ticket->getKey(), 'fetchSelectedRecords' => false]);
                    $record = $component->instance()->getTableRecord((string) $department->getKey());
                    expect($record->attachment)->toBeInstanceOf(ConfiguredStringKeyPivot::class)
                        ->and($record->attachment->getKey())->toBe('admitted-key');

                    $component->call('updateTableColumnState', 'price', (string) $department->getKey(), 89)->assertHasNoErrors();
                    expect(DB::table('configured_pivot_links')->where('attachment_key', 'admitted-key')->value('price'))->toEqual(89);
                    $component->callAction(TestAction::make('edit')->table($department), ['price' => 99])->assertHasNoErrors();
                    expect(DB::table('configured_pivot_links')->where('attachment_key', 'admitted-key')->value('price'))->toEqual(99);
                    $component->call('reorderTable', [(string) $department->getKey()])->assertHasNoErrors();
                    expect(DB::table('configured_pivot_links')->where('attachment_key', 'admitted-key')->value('sort'))->toEqual(1);
                    $component->callTableBulkAction(DetachBulkAction::class, [$department->getKey()])->assertHasNoErrors();
                },
            );

            expect(DB::table('configured_pivot_links')->pluck('attachment_key')->all())->toBe(['excluded-key'])
                ->and(DB::table('configured_pivot_links')->value('price'))->toEqual(30)
                ->and(DB::table('configured_pivot_links')->value('sort'))->toEqual(30);
        } finally {
            Schema::dropIfExists('configured_pivot_links');
        }
    });

    it('keeps `wherePivot()` constraints when writing pivot rows without a configured pivot key', function (string $operation): void {
        $ticket = Ticket::factory()->create();
        $department = Department::factory()->create();
        DB::table('department_ticket')->insert([
            ['ticket_id' => $ticket->getKey(), 'department_id' => $department->getKey(), 'quantity' => 3, 'price' => 30],
            ['ticket_id' => $ticket->getKey(), 'department_id' => $department->getKey(), 'quantity' => 7, 'price' => 70],
        ]);
        $relationship = $ticket->belongsToMany(Department::class)->withPivot(['quantity', 'price'])->wherePivot('quantity', 7);

        Table::configureUsing(
            static fn (Table $table): Table => $table->relationship(static fn () => clone $relationship),
            during: function () use ($department, $operation, $ticket): void {
                $component = livewire(ScopedTicketDepartmentsTable::class, ['ticketKey' => $ticket->getKey(), 'constraint' => 'none', 'fetchSelectedRecords' => $operation !== 'unfetched bulk detach']);

                match ($operation) {
                    'detach' => $component->callAction(TestAction::make(DetachAction::class)->table($department)),
                    'inline' => $component->call('updateTableColumnState', 'price', (string) $department->getKey(), 99),
                    'edit' => $component->callAction(TestAction::make('edit')->table($department), ['price' => 99]),
                    default => $component->callTableBulkAction(DetachBulkAction::class, [$department->getKey()]),
                };

                $component->assertHasNoErrors();
            },
        );

        expect(DB::table('department_ticket')->orderBy('quantity')->pluck('price', 'quantity')->map(static fn ($price): int => (int) $price)->all())
            ->toBe(in_array($operation, ['inline', 'edit'], true) ? [3 => 30, 7 => 99] : [3 => 30]);
    })->with(['detach', 'fetched bulk detach', 'unfetched bulk detach', 'inline', 'edit']);

    it('runs custom pivot model events when writing pivot rows without a configured pivot key', function (): void {
        $ticket = Ticket::factory()->create();
        $department = Department::factory()->create();
        $ticket->departments()->attach($department, ['quantity' => 7, 'price' => 70]);
        $events = new ArrayObject;
        DepartmentTicket::updating(static fn (): string => $events[] = 'updating');
        DepartmentTicket::deleting(static fn (): string => $events[] = 'deleting');
        $relationship = $ticket->belongsToMany(Department::class)->using(DepartmentTicket::class)->withPivot(['quantity', 'price'])->wherePivot('quantity', 7);

        Table::configureUsing(
            static fn (Table $table): Table => $table->relationship(static fn () => clone $relationship),
            during: static fn () => livewire(ScopedTicketDepartmentsTable::class, ['ticketKey' => $ticket->getKey(), 'constraint' => 'none'])
                ->call('updateTableColumnState', 'price', (string) $department->getKey(), 80)
                ->callAction(TestAction::make('edit')->table($department), ['price' => 90])
                ->callTableBulkAction(DetachBulkAction::class, [$department->getKey()])
                ->assertHasNoErrors(),
        );

        expect($events->getArrayCopy())->toBe(['updating', 'updating', 'deleting']);
        expect(DB::table('department_ticket')->count())->toBe(0);
    });

    it('keeps hidden pivot values readable in PHP without serializing them or removing other columns', function (): void {
        $ticket = Ticket::factory()->create();
        $department = Department::factory()->create();
        $ticket->departments()->attach($department, ['quantity' => 7, 'price' => 70, 'sort' => 17]);

        Table::configureUsing(
            static fn (Table $table): Table => $table->relationship(static fn () => $ticket->departments()->using(HiddenDepartmentTicket::class)->withPivot('id')->as('attachment')),
            during: function () use ($ticket, $department): void {
                $component = livewire(ScopedTicketDepartmentsTable::class, ['ticketKey' => $ticket->getKey()])->set('selectedTableRecords', [(string) $department->getKey()]);

                foreach ([
                    $component->instance()->getTableRecords()->first(),
                    $component->instance()->getTableRecord((string) $department->getKey()),
                    $component->instance()->getSelectedTableRecords()->first(),
                    $component->instance()->getSelectedTableRecords(chunkSize: 1)->first(),
                ] as $record) {
                    expect($record->quantity)->toEqual(7)
                        ->and($record->attachment->quantity)->toBe(7)
                        ->and($record->created_at)->not->toBeNull()
                        ->and($record->attributesToArray())->not->toHaveKeys(['quantity', 'pivot_quantity', 'created_at', 'pivot_created_at'])
                        ->and($record->attributesToArray()['price'])->toEqual(70)
                        ->and($record->attributesToArray()['sort'])->toEqual(17);
                }
            },
        );
    });
});

class ConfiguredStringKeyPivot extends DepartmentTicket
{
    protected $primaryKey = 'attachment_key';

    protected $keyType = 'string';

    public $incrementing = false;
}

class AggregateRecordTable extends TicketDepartmentsReorderableTable
{
    public string $recordSource = 'query';

    public function table(Table $table): Table
    {
        $table = parent::table($table);

        if ($this->recordSource === 'query') {
            $table->relationship(null)->query(Department::query());
        }

        return $table
            ->columns([
                TextInputColumn::make('name')
                    ->disabled(static fn (Department $record): bool => $record->related_tickets_count > 1),
                TextColumn::make('tickets_count')
                    ->counts(['tickets', 'tickets as related_tickets_count'])
                    ->toggleable(),
            ])
            ->recordActions([
                Action::make('rename')
                    ->hidden(static fn (Department $record): bool => $record->tickets_count > 1)
                    ->action(static fn (Department $record): bool => $record->update(['name' => 'Updated'])),
            ]);
    }
}
