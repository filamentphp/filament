<?php

use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Support\Authorization\DenyResponse;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Livewire\CustomDataTable;
use Filament\Tests\Fixtures\Livewire\PostsTable;
use Filament\Tests\Fixtures\Livewire\SelectablePostsTable;
use Filament\Tests\Fixtures\Livewire\TicketDepartmentsReorderableTable;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Tables\TestCase;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

use function Filament\Tests\livewire;
use function Pest\Laravel\assertSoftDeleted;

uses(TestCase::class);

describe('action lifecycle and configuration', function (): void {
    it('refreshes cached selected records when the selection changes', function (): void {
        $posts = Post::factory()->count(2)->create();
        $livewire = livewire(PostsTable::class)->instance();

        $livewire->selectedTableRecords = [(string) $posts->first()->getKey()];

        expect($livewire->getSelectedTableRecords()->modelKeys())->toBe([$posts->first()->getKey()]);

        $livewire->selectedTableRecords = [(string) $posts->last()->getKey()];

        expect($livewire->getSelectedTableRecords()->modelKeys())->toBe([$posts->last()->getKey()]);
    });

    it('refreshes cached selected records when the `getSelectedTableRecords()` fetch mode changes', function (): void {
        $post = Post::factory()->create();
        $livewire = livewire(PostsTable::class)->instance();
        $livewire->selectedTableRecords = [(string) $post->getKey()];

        expect($livewire->getSelectedTableRecords(shouldFetchSelectedRecords: false)->map(strval(...))->all())->toBe([(string) $post->getKey()]);
        expect($livewire->getSelectedTableRecords()->modelKeys())->toBe([$post->getKey()]);
    });

    it('refreshes cached selected records before executing a bulk action', function (): void {
        $post = Post::factory()->create(['is_published' => true]);
        $livewire = livewire(QuerySelectablePostsTable::class)->instance();

        $livewire->mountTableBulkAction(DeleteBulkAction::class, [(string) $post->getKey()]);

        expect($livewire->getSelectedTableRecords()->modelKeys())->toBe([$post->getKey()]);

        $post->update(['is_published' => false]);

        $livewire->callMountedTableBulkAction();

        expect($post->fresh()->deleted_at)->toBeNull();
    });

    it('refreshes cached selected records before executing a table action that accesses them', function (): void {
        $post = Post::factory()->create(['is_published' => true]);
        $component = livewire(QuerySelectablePostsTableWithSelectedRecordsAction::class)
            ->set('selectedTableRecords', [(string) $post->getKey()])
            ->call('mountTableAction', 'updateSelectedRecords');

        expect($post->fresh())
            ->is_published->toBeFalse()
            ->deleted_at->toBeNull();
    });

    it('rechecks selected records in a bundled bulk action submission', function (string $condition, bool $isAllowed): void {
        $original = Post::factory()->create(['is_published' => true, 'title' => 'Original']);
        $replacement = Post::factory()->create(['is_published' => $isAllowed, 'title' => 'Replacement']);

        Table::configureUsing(
            static fn (Table $table): Table => $table->toolbarActions([
                BulkAction::make('updateSelected')
                    ->requiresConfirmation()
                    ->{$condition}(static fn (Collection $records): bool => in_array($condition, ['visible', 'authorize'], true) ? $records->every('is_published') : ! $records->every('is_published'))
                    ->before(static fn (PostsTable $livewire) => $livewire->dispatch('before-called'))
                    ->action(static function (Collection $records, array $arguments, PostsTable $livewire): void {
                        $livewire->dispatch('action-called', records: $records->modelKeys(), arguments: $arguments);
                        $records->each->update(['title' => 'Updated']);
                    })
                    ->after(static fn (PostsTable $livewire) => $livewire->dispatch('after-called')),
            ]),
            during: function () use ($original, $replacement, $isAllowed): void {
                $component = livewire(BundledBulkActionsTable::class)
                    ->selectTableRecords([$original])
                    ->mountAction(TestAction::make('updateSelected')->table()->bulk()->arguments(['preserved' => 'mounted']))
                    ->assertActionMounted(TestAction::make('updateSelected')->table()->bulk())
                    ->update(
                        updates: ['selectedTableRecords' => [(string) $replacement->getKey()]],
                        calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
                    )->assertHasNoErrors();

                expect($original->fresh()->title)->toBe('Original')
                    ->and($replacement->fresh()->title)->toBe($isAllowed ? 'Updated' : 'Replacement');

                if ($isAllowed) {
                    $component->assertDispatched('before-called')
                        ->assertDispatched('action-called', records: [$replacement->getKey()], arguments: ['preserved' => 'mounted'])
                        ->assertDispatched('after-called');
                } else {
                    $component->assertNotDispatched('before-called')
                        ->assertNotDispatched('action-called')
                        ->assertNotDispatched('after-called');
                }
            },
        );
    })->with(['authorize', 'visible', 'hidden', 'disabled'])->with([false, true]);

    it('does not render a mounted bulk action modal for a selection that makes it unavailable', function (string $condition): void {
        $original = Post::factory()->create(['is_published' => true, 'title' => 'Original title']);
        $replacement = Post::factory()->create(['is_published' => false, 'title' => 'Replacement title']);

        Table::configureUsing(
            static fn (Table $table): Table => $table->toolbarActions([
                BulkAction::make('updateSelected')
                    ->{$condition}(static fn (Collection $records): bool => in_array($condition, ['visible', 'authorize'], true) ? $records->every('is_published') : ! $records->every('is_published'))
                    ->modalDescription(static fn (Collection $records): string => 'Selected: ' . $records->pluck('title')->implode(', '))
                    ->action(static fn () => null),
            ]),
            during: function () use ($original, $replacement): void {
                $component = livewire(BundledBulkActionsTable::class)
                    ->selectTableRecords([$original])
                    ->mountAction(TestAction::make('updateSelected')->table()->bulk())
                    ->assertMountedActionModalSee('Original title')
                    ->set('selectedTableRecords', [(string) $replacement->getKey()])
                    ->assertSet('mountedActions', []);

                expect(json_encode($component->effects))->not->toContain('Replacement title');
            },
        );
    })->with(['authorize', 'visible', 'hidden', 'disabled']);

    it('does not run mount hooks for a selection made in the same request that makes a bulk action unavailable', function (string $condition, bool $isNested): void {
        $original = Post::factory()->create(['is_published' => true]);
        $replacement = Post::factory()->create(['is_published' => false]);

        Table::configureUsing(
            static fn (Table $table): Table => $table->toolbarActions([
                BulkAction::make('updateSelected')
                    ->requiresConfirmation()
                    ->{$condition}(static fn (Collection $records): bool => in_array($condition, ['visible', 'authorize'], true) ? $records->every('is_published') : ! $records->every('is_published'))
                    ->mountUsing(static fn (PostsTable $livewire) => $livewire->dispatch('parent-mounted'))
                    ->registerModalActions([
                        Action::make('child')
                            ->requiresConfirmation()
                            ->mountUsing(static fn (PostsTable $livewire) => $livewire->dispatch('child-mounted'))
                            ->action(static fn () => null),
                    ])
                    ->action(static fn () => null),
            ]),
            during: function () use ($original, $replacement, $isNested): void {
                $component = livewire(BundledBulkActionsTable::class)
                    ->selectTableRecords([$original])
                    ->mountAction(TestAction::make('updateSelected')->table()->bulk())
                    ->assertActionMounted(TestAction::make('updateSelected')->table()->bulk())
                    ->update(
                        updates: ['selectedTableRecords' => [(string) $replacement->getKey()]],
                        calls: $isNested
                            ? [['method' => 'mountAction', 'params' => ['child'], 'path' => '']]
                            : [
                                ['method' => 'unmountAction', 'params' => [], 'path' => ''],
                                ['method' => 'mountAction', 'params' => ['updateSelected', [], ['table' => true, 'bulk' => true]], 'path' => ''],
                            ],
                    );

                $component
                    ->assertNotDispatched($isNested ? 'child-mounted' : 'parent-mounted')
                    ->assertSet('mountedActions', []);
            },
        );
    })->with(['authorize', 'visible', 'hidden', 'disabled'])->with([
        'nested action' => true,
        'remounted bulk action' => false,
    ]);

    it('authorizes individual records from the final bundled selection', function (): void {
        $original = Post::factory()->create(['is_published' => true, 'title' => 'Original']);
        $allowed = Post::factory()->create(['is_published' => true, 'title' => 'Allowed']);
        $denied = Post::factory()->create(['is_published' => false, 'title' => 'Denied']);

        Table::configureUsing(
            static fn (Table $table): Table => $table->toolbarActions([
                BulkAction::make('updateSelected')
                    ->requiresConfirmation()
                    ->authorizeIndividualRecords(static fn (Post $record): bool => $record->is_published)
                    ->action(static fn (Collection $records) => $records->each->update(['title' => 'Updated'])),
            ]),
            during: static fn () => livewire(BundledBulkActionsTable::class)
                ->selectTableRecords([$original])
                ->mountAction(TestAction::make('updateSelected')->table()->bulk()->arguments(['preserved' => 'mounted']))
                ->update(
                    updates: ['selectedTableRecords' => [(string) $allowed->getKey(), (string) $denied->getKey()]],
                    calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
                )->assertHasNoErrors(),
        );

        expect($original->fresh()->title)->toBe('Original')
            ->and($allowed->fresh()->title)->toBe('Updated')
            ->and($denied->fresh()->title)->toBe('Denied');
    });

    it('can call a bulk action', function (): void {
        $posts = Post::factory()->count(10)->create();

        livewire(PostsTable::class)
            ->selectTableRecords($posts)
            ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

        foreach ($posts as $post) {
            assertSoftDeleted($post);
        }

        $posts = Post::factory()->count(10)->create();

        livewire(PostsTable::class)
            ->callTableBulkAction(DeleteBulkAction::class, $posts);

        foreach ($posts as $post) {
            assertSoftDeleted($post);
        }
    });

    it('passes selected records found by filter base queries with `deselectAllRecordsWhenFiltered(false)`', function (string $mode, ?bool $trashedFilterValueWhenCalling): void {
        $unpublishedPost = Post::factory()->create(['is_published' => false]);
        $trashedPost = Post::factory()->create(['is_published' => true]);
        $trashedPost->delete();
        Post::factory()->create(['is_published' => true]);

        $expectedKeys = [$unpublishedPost->getKey(), $trashedPost->getKey()];
        $receivedKeys = collect();

        Table::configureUsing(
            static fn (Table $table): Table => $table->deselectAllRecordsWhenFiltered(false),
            during: static fn () => BulkAction::configureUsing(
                static fn (BulkAction $action): BulkAction => $action
                    ->fetchSelectedRecords($mode !== 'ids')
                    ->chunkSelectedRecords($mode === 'chunked' ? 1 : null)
                    ->action(function (Collection | LazyCollection $records, BulkAction $action) use ($mode, $receivedKeys): void {
                        $receivedKeys->put('records', ($mode === 'ids') ? $records->all() : $records->pluck('id')->all());
                        $receivedKeys->put('total', $action->getTotalSelectedRecordsCount());
                        $receivedKeys->put('query', $action->getSelectedRecordsQuery()->pluck('posts.id')->all());
                    }),
                during: static fn () => livewire(PostsTable::class)
                    ->filterTable('trashed', true)
                    ->selectTableRecords($expectedKeys)
                    ->filterTable('trashed', $trashedFilterValueWhenCalling)
                    ->filterTable('is_published')
                    ->assertCanNotSeeTableRecords([$unpublishedPost])
                    ->callAction(TestAction::make('exists')->table()->bulk()),
            ),
        );

        expect($receivedKeys->get('records'))->toEqualCanonicalizing($expectedKeys)
            ->and($receivedKeys->get('total'))->toBe(2)
            ->and($receivedKeys->get('query'))->toEqualCanonicalizing($expectedKeys);
    })->with(['eager', 'ids', 'chunked'])->with([
        'with trashed' => [true],
        'without trashed' => [null],
    ]);

    it('can call a bulk action with data', function (): void {
        $posts = Post::factory()->count(10)->create();

        livewire(PostsTable::class)
            ->selectTableRecords($posts)
            ->callAction(TestAction::make('data')->table()->bulk(), data: [
                'payload' => $payload = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('data-called', data: [
                'payload' => $payload,
            ]);

        livewire(PostsTable::class)
            ->callTableBulkAction('data', records: $posts, data: [
                'payload' => $payload = Str::random(),
            ])
            ->assertHasNoTableBulkActionErrors()
            ->assertDispatched('data-called', data: [
                'payload' => $payload,
            ]);
    });

    it("can validate a bulk action's data", function (): void {
        $posts = Post::factory()->count(10)->create();

        livewire(PostsTable::class)
            ->selectTableRecords($posts)
            ->callAction(TestAction::make('data')->table()->bulk(), data: [
                'payload' => null,
            ])
            ->assertHasFormErrors(['payload' => ['required']])
            ->assertNotDispatched('data-called');

        livewire(PostsTable::class)
            ->callTableBulkAction('data', records: $posts, data: [
                'payload' => null,
            ])
            ->assertHasTableBulkActionErrors(['payload' => ['required']])
            ->assertNotDispatched('data-called');
    });

    it('can set default bulk action data when mounted', function (): void {
        $posts = Post::factory()->count(10)->create();

        livewire(PostsTable::class)
            ->selectTableRecords($posts)
            ->mountAction(TestAction::make('data')->table()->bulk())
            ->assertSchemaStateSet([
                'foo' => 'bar',
            ]);

        livewire(PostsTable::class)
            ->mountTableBulkAction('data', records: $posts)
            ->assertTableBulkActionDataSet([
                'foo' => 'bar',
            ])
            ->assertTableBulkActionDataSet(function (array $data): bool {
                return $data['foo'] === 'bar';
            });
    });

    it('can call a bulk action with arguments', function (): void {
        $posts = Post::factory()->count(10)->create();

        livewire(PostsTable::class)
            ->selectTableRecords($posts)
            ->callAction(TestAction::make('arguments')->arguments([
                'payload' => $payload = Str::random(),
            ])->table()->bulk())
            ->assertDispatched('arguments-called', arguments: [
                'payload' => $payload,
            ]);

        livewire(PostsTable::class)
            ->callTableBulkAction('arguments', records: $posts, arguments: [
                'payload' => $payload = Str::random(),
            ])
            ->assertDispatched('arguments-called', arguments: [
                'payload' => $payload,
            ]);
    });

    it('can call a bulk action and halt', function (): void {
        $posts = Post::factory()->count(10)->create();

        livewire(PostsTable::class)
            ->selectTableRecords($posts)
            ->callAction(TestAction::make('halt')->table()->bulk())
            ->assertDispatched('halt-called')
            ->assertActionHalted(TestAction::make('halt')->table()->bulk());

        livewire(PostsTable::class)
            ->callTableBulkAction('halt', records: $posts)
            ->assertDispatched('halt-called')
            ->assertTableBulkActionHalted('halt');
    });

    it('can hide a bulk action', function (): void {
        livewire(PostsTable::class)
            ->assertActionVisible(TestAction::make('visible')->table()->bulk())
            ->assertActionHidden(TestAction::make('hidden')->table()->bulk());

        livewire(PostsTable::class)
            ->assertTableBulkActionVisible('visible')
            ->assertTableBulkActionHidden('hidden');
    });

    it('can disable a bulk action', function (): void {
        livewire(PostsTable::class)
            ->assertActionEnabled(TestAction::make('enabled')->table()->bulk())
            ->assertActionDisabled(TestAction::make('disabled')->table()->bulk());

        livewire(PostsTable::class)
            ->assertTableBulkActionEnabled('enabled')
            ->assertTableBulkActionDisabled('disabled');
    });

    it('can have an icon', function (): void {
        livewire(PostsTable::class)
            ->assertActionHasIcon(TestAction::make('hasIcon')->table()->bulk(), Heroicon::PencilSquare)
            ->assertActionDoesNotHaveIcon(TestAction::make('hasIcon')->table()->bulk(), Heroicon::Trash);

        livewire(PostsTable::class)
            ->assertTableBulkActionHasIcon('hasIcon', Heroicon::PencilSquare)
            ->assertTableBulkActionDoesNotHaveIcon('hasIcon', Heroicon::Trash);
    });

    it('can have a label', function (): void {
        livewire(PostsTable::class)
            ->assertActionHasLabel(TestAction::make('hasLabel')->table()->bulk(), 'My Action')
            ->assertActionDoesNotHaveLabel(TestAction::make('hasLabel')->table()->bulk(), 'My Other Action');

        livewire(PostsTable::class)
            ->assertTableBulkActionHasLabel('hasLabel', 'My Action')
            ->assertTableBulkActionDoesNotHaveLabel('hasLabel', 'My Other Action');
    });

    it('can have a color', function (): void {
        livewire(PostsTable::class)
            ->assertActionHasColor(TestAction::make('hasColor')->table()->bulk(), 'primary')
            ->assertActionDoesNotHaveColor(TestAction::make('hasColor')->table()->bulk(), 'gray');

        livewire(PostsTable::class)
            ->assertTableBulkActionHasColor('hasColor', 'primary')
            ->assertTableBulkActionDoesNotHaveColor('hasColor', 'gray');
    });

    it('can state whether a bulk action exists', function (): void {
        livewire(PostsTable::class)
            ->assertActionExists(TestAction::make('exists')->table()->bulk())
            ->assertActionDoesNotExist(TestAction::make('doesNotExist')->table()->bulk());

        livewire(PostsTable::class)
            ->assertTableBulkActionExists('exists')
            ->assertTableBulkActionDoesNotExist('doesNotExist');
    });

    it('can state whether bulk actions exist in order', function (): void {
        livewire(PostsTable::class)
            ->assertTableBulkActionsExistInOrder(['exists', 'existsInOrder']);
    });
});

describe('selection limits', function (): void {
    it('enforces `maxSelectableRecords()` after applying scopes and reports the bounded total', function (string $mode, bool $tracksDeselectedRecords, ?int $scopeLimit): void {
        $posts = Post::factory()->count(8)->create();
        $expectedKeys = $posts->slice(1, min(3, $scopeLimit ?? 3))->values()->modelKeys();

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->maxSelectableRecords(3)
                ->modifyQueryUsing(static fn (Builder $query): Builder => $query->withGlobalScope(
                    'selection',
                    static fn (Builder $query): Builder => $query->whereKeyNot($posts->first()->getKey())->when(
                        $scopeLimit !== null,
                        static fn (Builder $query): Builder => $query->limit($scopeLimit),
                    ),
                )),
            during: static fn () => BulkAction::configureUsing(
                static fn (BulkAction $action): BulkAction => $action
                    ->fetchSelectedRecords($mode !== 'ids')
                    ->chunkSelectedRecords($mode === 'chunked' ? 2 : null)
                    ->action(function (Collection | LazyCollection $records, BulkAction $action) use ($mode, $expectedKeys): void {
                        expect($mode === 'ids' ? $records->all() : $records->pluck('id')->all())->toEqual($expectedKeys);
                        expect($action->getTotalSelectedRecordsCount())->toBe(count($expectedKeys));
                    }),
                during: function () use ($posts, $tracksDeselectedRecords): void {
                    $component = livewire(PostsTable::class);

                    if ($tracksDeselectedRecords) {
                        $component->set('isTrackingDeselectedTableRecords', true);
                    }

                    $component->callTableBulkAction('exists', $tracksDeselectedRecords ? [] : $posts);
                },
            ),
        );
    })->with(['eager', 'ids', 'chunked'])->with([false, true])->with([null, 2, 7]);

    it('preserves aggregate values and sorting in bounded bulk selections and query writes', function (string $mode, bool $deselectsWhenFiltered, bool $hidesAggregate, bool $sortsByAggregate): void {
        $users = User::factory()->count(4)->create();
        $publishedPostCounts = [0, 2, 1, 3];

        foreach ([1, 5, 2, 4] as $index => $postCount) {
            Post::factory()->count($publishedPostCounts[$index])->create(['author_id' => $users[$index]->getKey(), 'is_published' => true]);
            Post::factory()->count($postCount - $publishedPostCounts[$index])->create(['author_id' => $users[$index]->getKey(), 'is_published' => false]);
        }

        $expectedKeys = $sortsByAggregate ? [$users[1]->getKey(), $users[3]->getKey()] : [$users[0]->getKey(), $users[1]->getKey()];
        $expectedPostCounts = array_combine($expectedKeys, $sortsByAggregate ? [5, 4] : [1, 5]);
        $expectedPublishedPostCounts = array_combine($expectedKeys, $sortsByAggregate ? [2, 3] : [0, 2]);

        Table::configureUsing(
            static fn (Table $table): Table => $table->maxSelectableRecords(2)->defaultSort($sortsByAggregate ? 'posts_count' : 'users.id', $sortsByAggregate ? 'desc' : 'asc')->deselectAllRecordsWhenFiltered($deselectsWhenFiltered),
            during: static fn () => BulkAction::configureUsing(
                static fn (BulkAction $action): BulkAction => $action
                    ->fetchSelectedRecords($mode !== 'ids')
                    ->chunkSelectedRecords($mode === 'chunked' ? 1 : null)
                    ->action(function (Collection | LazyCollection $records, BulkAction $action) use ($mode, $expectedKeys, $expectedPostCounts, $expectedPublishedPostCounts): void {
                        expect($mode === 'ids' ? $records->all() : $records->pluck('id')->all())->toEqualCanonicalizing($expectedKeys);

                        if ($mode !== 'ids') {
                            expect($records->pluck('posts_count', 'id')->all())->toEqual($expectedPostCounts);
                            expect($records->pluck('published_posts_count', 'id')->all())->toEqual($expectedPublishedPostCounts);
                        }

                        expect($action->getTotalSelectedRecordsCount())->toBe(2);
                        expect($action->getSelectedRecordsQuery()->update(['name' => 'Selected']))->toBe(2);
                    }),
                during: static fn () => livewire(AggregateBulkSelectionTable::class, ['hidesAggregate' => $hidesAggregate])
                    ->set('isTrackingDeselectedTableRecords', true)
                    ->callTableBulkAction('inspect', []),
            ),
        );

        expect(User::query()->where('name', 'Selected')->pluck('id')->all())->toEqualCanonicalizing($expectedKeys);
    })->with(['eager', 'ids', 'chunked'])->with([false, true])->with([false, true])->with([false, true]);

    it('only selects each aggregate once when default sorting a toggled-hidden column in bulk selections', function (bool $isAggregateColumnSortable, bool $shouldFetchSelectedRecords): void {
        $users = User::factory()->count(3)->create();
        Post::factory()->count(2)->for($users[1], 'author')->create();
        Post::factory()->for($users[2], 'author')->create();

        $component = livewire(AggregateBulkSelectionTable::class, [
            'hidesAggregate' => true,
            'isAggregateColumnSortable' => $isAggregateColumnSortable,
        ])->set('isTrackingDeselectedTableRecords', true)->instance();

        $component->getTable()
            ->defaultSort('posts_count', 'desc')
            ->maxSelectableRecords(1)
            ->deselectAllRecordsWhenFiltered();

        $query = $component->getSelectedTableRecordsQuery($shouldFetchSelectedRecords);

        foreach (['posts_count', 'published_posts_count'] as $aggregate) {
            expect(substr_count($query->toSql(), ' as ' . $query->getQuery()->getGrammar()->wrap($aggregate)))->toBe(1);
        }

        expect($query->get()->modelKeys())->toBe([$users[1]->getKey()]);
    })->with([false, true])->with([false, true]);

    it('only selects record keys for unbounded selections when not fetching records', function (bool $sortsByAggregate, bool $tracksDeselectedRecords): void {
        $users = User::factory()->count(3)->create();
        Post::factory()->count(2)->create(['author_id' => $users[1]->getKey()]);
        $queries = new ArrayObject;
        $actionRan = new ArrayObject;

        Table::configureUsing(
            static fn (Table $table): Table => $table->defaultSort($sortsByAggregate ? 'posts_count' : 'users.id', 'desc'),
            during: static fn () => BulkAction::configureUsing(
                static fn (BulkAction $action): BulkAction => $action
                    ->fetchSelectedRecords(false)
                    ->action(function (Collection $records, BulkAction $action) use ($users, $actionRan): void {
                        $actionRan[] = true;
                        expect($records->all())->toEqualCanonicalizing($users->modelKeys());
                        expect($action->getTotalSelectedRecordsCount())->toBe(3);
                    }),
                during: function () use ($users, $tracksDeselectedRecords, $queries): void {
                    $component = livewire(AggregateBulkSelectionTable::class)
                        ->set('isTrackingDeselectedTableRecords', $tracksDeselectedRecords);

                    DB::listen(function ($query) use ($queries): void {
                        $queries[] = $query->sql;
                    });

                    $component->callTableBulkAction('inspect', $tracksDeselectedRecords ? [] : $users);
                },
            ),
        );

        $queries = $queries->getArrayCopy();
        $keyOnlyQueries = array_filter($queries, static fn (string $sql): bool => preg_match('/^select (?:"filament_record_key"|["`\[]?users["`\]]?\.["`\[]?id["`\]]?) from /i', $sql) === 1);
        $unboundedFullRowQueries = array_filter($queries, static fn (string $sql): bool => preg_match('/^select ["`\[]?users["`\]]?\.\*/i', $sql) === 1 && ! preg_match('/\b(limit|top|fetch)\b/i', $sql));

        expect($actionRan)->toHaveCount(1);
        expect($keyOnlyQueries)->toHaveCount(1);
        expect($unboundedFullRowQueries)->toBeEmpty();
    })->with([false, true])->with([false, true]);

    it('preserves aggregates in nested `getFilteredTableQuery()` calls and after sorting fails', function (): void {
        $user = User::factory()->create();
        Post::factory()->count(3)->create(['author_id' => $user->getKey()]);
        $component = livewire(AggregateBulkSelectionTable::class)->set('isTrackingDeselectedTableRecords', true)->instance();

        $component->getTable()->defaultSort(function (Builder $query) use ($component): Builder {
            expect($component->getFilteredTableQuery()->first()->posts_count)->toEqual(3);

            return (clone $query)->addSelect('users.*')->selectRaw('? as selection_marker', ['kept'])->orderBy('users.id');
        });

        $record = $component->getSelectedTableRecordsQuery()->first();
        expect($record->posts_count)->toEqual(3);
        expect($record->selection_marker)->toBe('kept');

        $component->getTable()->defaultSort(static function (): never {
            throw new LogicException('Expected sort failure');
        });

        expect(fn () => $component->getSelectedTableRecordsQuery())->toThrow(LogicException::class, 'Expected sort failure');
        $component->getTable()->defaultSort('users.id');
        expect($component->getFilteredTableQuery()->first()->posts_count)->toEqual(3);
    });

    it('preserves descending bounded selection membership and totals when chunking', function (bool $usesScopeOrder, int $offset): void {
        $posts = Post::factory()->count(8)->create();
        $minimumKey = $posts[5]->getKey();
        $expectedKeys = $posts->reverse()->slice($offset, 3)->filter(static fn (Post $post): bool => $post->getKey() >= $minimumKey)->values()->modelKeys();

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->maxSelectableRecords(3)
                ->defaultSort('id', 'desc')
                ->modifyQueryUsing(static fn (Builder $query): Builder => $query->withGlobalScope(
                    'selection',
                    static fn (Builder $query): Builder => $query->limit(7)->offset($offset)->when($usesScopeOrder, static fn (Builder $query): Builder => $query->reorder('id', 'desc')),
                ))
                ->checkIfRecordIsSelectableUsing(static fn (Post $record): bool => $record->getKey() >= $minimumKey),
            during: static fn () => BulkAction::configureUsing(
                static fn (BulkAction $action): BulkAction => $action->chunkSelectedRecords(2)
                    ->action(function (LazyCollection $records, BulkAction $action) use ($expectedKeys): void {
                        expect($records->pluck('id')->all())->toEqualCanonicalizing($expectedKeys);
                        expect($action->getTotalSelectedRecordsCount())->toBe(count($expectedKeys));
                    }),
                during: static fn () => livewire(PostsTable::class)
                    ->set('isTrackingDeselectedTableRecords', true)
                    ->callTableBulkAction('exists', []),
            ),
        );
    })->with([false, true])->with([0, 1]);

    it('bounds joined bulk writes by selected keys while preserving relationship constraints', function (string $operation, bool $duplicates, bool $fetchesRecords, ?int $scopeLimit): void {
        $ticket = Ticket::factory()->create();
        $otherTicket = Ticket::factory()->create();
        $departments = Department::factory()->count(8)->create(['name' => 'Original']);
        $ticket->departments()->attach($departments->modelKeys());
        $otherTicket->departments()->attach(Department::factory()->create(['name' => 'Other']));
        $ticket->departments()->attach(Department::factory()->create(['name' => 'Trashed', 'deleted_at' => now()]));
        $expectedKeys = $departments->slice(1, 3)->values()->modelKeys();

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->maxSelectableRecords(3)
                ->defaultSort('departments.id')
                ->modifyQueryUsing(static fn (Builder $query): Builder => $query->withGlobalScope(
                    'selection',
                    static fn (Builder $query): Builder => $query->where('departments.id', '!=', $departments->first()->getKey())->when(
                        $scopeLimit !== null,
                        static fn (Builder $query): Builder => $query->limit($scopeLimit),
                    ),
                )),
            during: static fn () => BulkAction::configureUsing(
                static fn (BulkAction $action): BulkAction => $action
                    ->fetchSelectedRecords($fetchesRecords)
                    ->after(function (BulkAction $action) use ($operation): void {
                        $query = $action->getSelectedRecordsQuery();
                        $affected = $operation === 'update'
                            ? $query->update(['name' => 'Updated'])
                            : $query->toBase()->delete();

                        expect($affected)->toBe(3);
                    }),
                during: static fn () => livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => $duplicates])
                    ->set('isTrackingDeselectedTableRecords', true)
                    ->callTableBulkAction('customBulk', []),
            ),
        );

        if ($operation === 'update') {
            expect(Department::query()->where('name', 'Updated')->orderBy('id')->pluck('id')->all())->toBe($expectedKeys);
        } else {
            expect(Department::query()->whereKey($expectedKeys)->count())->toBe(0);
        }

        expect(Department::query()->where('name', 'Original')->orderBy('id')->pluck('id')->all())
            ->toBe(array_values(array_diff($departments->modelKeys(), $expectedKeys)));
        expect(Department::query()->where('name', 'Other')->count())->toBe(1);
        expect(Department::onlyTrashed()->where('name', 'Trashed')->count())->toBe(1);
    })->with(['update', 'delete'])->with([false, true])->with([false, true])->with([null, 7]);

    it('keeps query-based bulk writes within the `GROUP BY` and `HAVING` clauses of the table query', function (string $restriction, bool $tracksDeselectedRecords): void {
        if (in_array(DB::connection()->getDriverName(), ['mariadb', 'sqlsrv'], true)) {
            $this->markTestSkipped('MariaDB and SQL Server require every selected column to be grouped.');
        }

        $listedPosts = Post::factory()->count(3)->create(['rating' => 1]);
        $excludedPost = Post::factory()->create(['rating' => 5]);

        Table::configureUsing(
            static fn (Table $table): Table => $table->modifyQueryUsing(
                static fn (Builder $query): Builder => match ($restriction) {
                    'raw' => $query->groupBy('posts.id')->havingRaw('max(posts.rating) < 5'),
                    'joined' => $query->select('posts.*')->join('users', 'users.id', '=', 'posts.author_id')->groupBy('posts.id')->havingRaw('max(posts.rating) < 5'),
                },
            ),
            during: static fn () => DeleteBulkAction::configureUsing(
                static fn (DeleteBulkAction $action): DeleteBulkAction => $action->fetchSelectedRecords(false),
                during: static fn () => livewire(PostsTable::class)
                    ->assertCanSeeTableRecords($listedPosts)
                    ->assertCanNotSeeTableRecords([$excludedPost])
                    ->set('isTrackingDeselectedTableRecords', $tracksDeselectedRecords)
                    ->callTableBulkAction(DeleteBulkAction::class, $tracksDeselectedRecords ? [] : [...$listedPosts, $excludedPost]),
            ),
        );

        expect(Post::onlyTrashed()->orderBy('id')->pluck('id')->all())->toBe($listedPosts->modelKeys());
        expect($excludedPost->refresh()->trashed())->toBeFalse();
    })->with(['raw', 'joined'])->with([false, true]);

    it('processes bounded string-key selections beyond SQL Server parameter limits', function (bool $pivotKeys, bool $checksSelectability, int $limit): void {
        if (DB::connection()->getDriverName() !== 'sqlsrv') {
            $this->markTestSkipped('SQL Server parameter limit regression.');
        }

        $keys = ['000-leading-zero', "漢字Ω'O'Reilly", "key') OR 1=1 --", ...array_map(static fn (int $index): string => sprintf('00000000-0000-4000-8000-%012d', $index), range(1, $limit - 1))];

        foreach (array_chunk($keys, 200) as $batch) {
            DB::table('departments')->insert(array_map(static fn (string $key): array => ['name' => $key], $batch));
        }

        $expectedKeys = array_values(array_filter(array_slice($keys, 0, $limit), static fn (string $key): bool => (! $checksSelectability) || ($key !== $keys[3])));
        $relationship = null;
        $ticket = null;

        if ($pivotKeys) {
            Schema::create('bulk_selection_links', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->unsignedBigInteger('ticket_id');
                $table->unsignedBigInteger('department_id');
                $table->unsignedInteger('sort');
            });

            $ticket = Ticket::factory()->create();
            $departments = DB::table('departments')->orderBy('id')->get();

            foreach ($departments->chunk(200) as $batch) {
                DB::table('bulk_selection_links')->insert($batch->map(static fn (object $department): array => [
                    'id' => $department->name,
                    'ticket_id' => $ticket->getKey(),
                    'department_id' => $department->id,
                    'sort' => $department->id,
                ])->all());
            }

            $relationship = $ticket->belongsToMany(Department::class, 'bulk_selection_links', 'ticket_id', 'department_id')
                ->using(StringKeyBulkSelectionPivot::class)
                ->withPivot(['id', 'sort']);
        }

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->maxSelectableRecords($limit)
                ->relationship($relationship ? static fn () => $relationship : null)
                ->defaultSort($pivotKeys ? 'bulk_selection_links.sort' : 'departments.id')
                ->checkIfRecordIsSelectableUsing($checksSelectability ? static fn (Department $record): bool => $record->name !== $keys[3] : null),
            during: function () use ($pivotKeys, $ticket, $keys, $expectedKeys): void {
                foreach ([false, true] as $fetchesRecords) {
                    $component = livewire(
                        $pivotKeys ? TicketDepartmentsReorderableTable::class : StringKeyBulkSelectionTable::class,
                        $pivotKeys ? ['ticketKey' => $ticket->getKey(), 'duplicates' => true, 'isPaginated' => true] : [],
                    )->set('isTrackingDeselectedTableRecords', true)->instance();

                    expect($component->getSelectedTableRecords($fetchesRecords, $fetchesRecords ? 1000 : null)->count())->toBe(count($expectedKeys));
                    expect($component->getSelectedTableRecordsQuery(false)->update(['updated_at' => '2020-01-01 00:00:00']))->toBe(count($expectedKeys));
                    expect(DB::table('departments')->where('updated_at', '2020-01-01 00:00:00')->orderBy('id')->pluck('name')->all())->toBe($expectedKeys);
                }

                expect($component->getSelectedTableRecordsQuery(false)->toBase()->delete())->toBe(count($expectedKeys));
                expect(Department::query()->orderBy('id')->pluck('name')->all())->toBe(array_values(array_diff($keys, $expectedKeys)));
            },
        );
    })->with([false, true])->with([false, true])->with([2101, 10000]);

    it('respects `maxSelectableRecords()` when chunking selected records', function (bool $tracksDeselectedRecords, bool $checksSelectability): void {
        $posts = Post::factory()->count(7)->create();
        $nonSelectableKey = $posts[2]->getKey();
        $expectedDeletedKeys = $checksSelectability ? [$posts[1]->getKey(), $posts[3]->getKey()] : [$posts[1]->getKey(), $posts[2]->getKey(), $posts[3]->getKey()];

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->maxSelectableRecords(3)
                ->checkIfRecordIsSelectableUsing($checksSelectability ? static fn (Post $record): bool => $record->getKey() !== $nonSelectableKey : null),
            during: static fn () => DeleteBulkAction::configureUsing(
                static fn (DeleteBulkAction $action): DeleteBulkAction => $action
                    ->chunkSelectedRecords(2)
                    ->after(static fn (DeleteBulkAction $action) => expect($action->getTotalSelectedRecordsCount())->toBe(count($expectedDeletedKeys))),
                during: function () use ($posts, $tracksDeselectedRecords): void {
                    $component = livewire(PostsTable::class);

                    if ($tracksDeselectedRecords) {
                        $component
                            ->set('isTrackingDeselectedTableRecords', true)
                            ->set('deselectedTableRecords', [$posts->first()->getKey()]);
                    }

                    $component->callTableBulkAction(DeleteBulkAction::class, $tracksDeselectedRecords ? [] : $posts->slice(1));
                },
            ),
        );

        expect(Post::onlyTrashed()->orderBy('id')->pluck('id')->all())->toBe($expectedDeletedKeys);
        expect(Post::query()->orderBy('id')->pluck('id')->all())->toBe(array_values(array_diff($posts->modelKeys(), $expectedDeletedKeys)));
    })->with([false, true])->with([false, true]);
});

describe('duplicate relationship selection', function (): void {
    it('only deletes search matches when selecting all relationship records with `allowDuplicates()`', function (bool $duplicates, string $action): void {
        $ticket = Ticket::factory()->create();
        $matchingDepartments = Department::factory()->count(3)->create(['name' => 'Sales']);
        $otherDepartments = Department::factory()->count(2)->create(['name' => 'Engineering']);
        $ticket->departments()->attach($matchingDepartments->merge($otherDepartments)->modelKeys());

        livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => $duplicates])
            ->searchTable('Sales')
            ->set('isTrackingDeselectedTableRecords', true)
            ->callTableBulkAction($action, []);

        foreach ($matchingDepartments as $department) {
            assertSoftDeleted($department);
        }

        expect(Department::query()->whereIn('id', $otherDepartments->modelKeys())->count())->toBe(2);
    })->with([false, true])->with(['delete', 'queryBulkDelete']);

    it('can detach selected duplicates with `allowDuplicates()`', function (?int $chunkSize, bool $shouldFetchSelectedRecords): void {
        $ticket = Ticket::factory()->create();
        $otherTicket = Ticket::factory()->create();
        $department = Department::factory()->create();
        $otherTicket->departments()->attach($department, ['quantity' => 99]);
        $ticket->departments()->attach($department, ['quantity' => 3]);
        $ticket->departments()->attach($department, ['quantity' => 7]);
        $ticket->departments()->attach($department, ['quantity' => 9]);
        $pivotKeys = DB::table('department_ticket')->where('ticket_id', $ticket->getKey())->whereIn('quantity', [3, 9])->pluck('id')->all();

        livewire(new class extends TicketDepartmentsReorderableTable
        {
            public ?int $chunkSize = null;

            public bool $shouldFetchSelectedRecords = true;

            public function table(Table $table): Table
            {
                return parent::table($table)
                    ->checkIfRecordIsSelectableUsing(static fn (Department $record): bool => $record->pivot->quantity > 0)
                    ->toolbarActions([
                        DetachBulkAction::make()
                            ->chunkSelectedRecords($this->chunkSize)
                            ->fetchSelectedRecords($this->shouldFetchSelectedRecords),
                    ]);
            }
        }, ['ticketKey' => $ticket->getKey(), 'duplicates' => true, 'chunkSize' => $chunkSize, 'shouldFetchSelectedRecords' => $shouldFetchSelectedRecords])
            ->callTableBulkAction(DetachBulkAction::class, $pivotKeys)
            ->assertNotified();

        expect($ticket->departments()->pluck('quantity')->all())->toEqual([7])
            ->and($otherTicket->departments()->pluck('quantity')->all())->toEqual([99])
            ->and(Department::find($department->getKey()))->not->toBeNull();
    })->with([null, 1])->with([true, false]);

    it('respects search filters scopes and exclusions when selecting all with `allowDuplicates()`', function (string $constraint, string $action): void {
        $ticket = Ticket::factory()->create();
        $sales = Department::factory()->create(['name' => 'Sales']);
        $engineering = Department::factory()->create(['name' => 'Engineering']);

        foreach ([1, 5, 7, 9] as $quantity) {
            $ticket->departments()->attach($sales, ['quantity' => $quantity]);
        }
        $ticket->departments()->attach($engineering, ['quantity' => 1]);
        $ticket->departments()->attach(Department::factory()->create(['name' => 'Sales', 'deleted_at' => now()]), ['quantity' => 11]);
        $excludedKeys = DB::table('department_ticket')->whereIn('quantity', [1, 7])->where('department_id', $sales->getKey())->pluck('id')->all();
        $expectedQuantities = match ($constraint) {
            'max', 'scopeLimit', 'globalScopeLimit', 'largerGlobalScopeLimit' => [9],
            'scopeOffset', 'globalScopeOffset' => [5],
            default => [5, 9],
        };

        Table::configureUsing(
            static function (Table $table) use ($constraint): void {
                if ($constraint === 'filter') {
                    $table->filters([
                        Filter::make('quantity')->query(static fn (Builder $query): Builder => $query->where('department_ticket.quantity', '>', 1)),
                    ])->deferFilters(false);
                } elseif ($constraint === 'scope') {
                    $table->modifyQueryUsing(static fn (Builder $query): Builder => (clone $query)->where('department_ticket.quantity', '>', 1));
                } elseif (in_array($constraint, ['max', 'scopeLimit', 'scopeOffset', 'globalScopeLimit', 'globalScopeOffset', 'largerGlobalScopeLimit'], true)) {
                    $table
                        ->maxSelectableRecords(3)
                        ->defaultSort('department_ticket.quantity', 'desc')
                        ->checkIfRecordIsSelectableUsing(static fn (): bool => true)
                        ->modifyQueryUsing(static fn (Builder $query): Builder => $query->where('department_ticket.quantity', '>', 1));

                    if ($constraint === 'max') {
                        $table->maxSelectableRecords(1);
                    } elseif ($constraint === 'largerGlobalScopeLimit') {
                        $table->maxSelectableRecords(1)
                            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->withGlobalScope(
                                'selectionLimit',
                                static fn (Builder $query): Builder => $query->limit(7),
                            ));
                    } elseif ($constraint === 'scopeLimit') {
                        $table->modifyQueryUsing(static fn (Builder $query): Builder => $query->limit(1));
                    } elseif ($constraint === 'globalScopeLimit') {
                        $table->modifyQueryUsing(static fn (Builder $query): Builder => $query->withGlobalScope(
                            'selectionLimit',
                            static fn (Builder $query): Builder => $query->limit(1),
                        ));
                    } elseif ($constraint === 'globalScopeOffset') {
                        $table->modifyQueryUsing(static fn (Builder $query): Builder => $query->withGlobalScope(
                            'selectionOffset',
                            static fn (Builder $query): Builder => $query->limit(1)->offset(1),
                        ));
                    } else {
                        $table->modifyQueryUsing(static fn (Builder $query): Builder => $query->limit(1)->offset(1));
                    }
                }
            },
            during: function () use ($ticket, $constraint, $action, $excludedKeys, $expectedQuantities): void {
                $component = livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => true]);

                if ($constraint === 'search') {
                    $component->searchTable('Sales');
                } elseif ($constraint === 'columnSearch') {
                    $component->searchTableColumns(['name' => 'Sales']);
                } elseif ($constraint === 'filter') {
                    $component->filterTable('quantity');
                }

                BulkAction::configureUsing(
                    static fn (BulkAction $bulkAction) => $bulkAction->chunkSelectedRecords($action === 'chunked' ? 1 : null),
                    during: static fn () => $component
                        ->set('isTrackingDeselectedTableRecords', true)
                        ->set('deselectedTableRecords', $excludedKeys)
                        ->callTableBulkAction($action === 'chunked' ? 'customBulk' : $action, [])
                        ->assertDispatched('customBulk-called', function (string $name, array $parameters) use ($expectedQuantities): bool {
                            expect($parameters['quantities'])->toEqualCanonicalizing($expectedQuantities);

                            return true;
                        }),
                );
            },
        );
    })->with(['search', 'columnSearch', 'filter', 'scope', 'max', 'scopeLimit', 'scopeOffset', 'globalScopeLimit', 'globalScopeOffset', 'largerGlobalScopeLimit'])->with(['customBulk', 'queryBulk', 'chunked']);

    it('checks selectability per pivot row when selecting all with `allowDuplicates()`', function (string $action, bool $crossesBatchBoundary): void {
        $ticket = Ticket::factory()->create();
        $department = Department::factory()->create();
        $quantities = $crossesBatchBoundary ? [3, ...array_fill(0, 998, 5), 7, 5, 11] : [3, 5, 7];

        foreach ($quantities as $quantity) {
            $ticket->departments()->attach($department, ['quantity' => $quantity]);
        }

        Table::configureUsing(
            static fn (Table $table): Table => $table->checkIfRecordIsSelectableUsing(static fn (Department $record): bool => $record->quantity !== 5),
            during: static fn () => BulkAction::configureUsing(
                static fn (BulkAction $bulkAction) => $bulkAction->chunkSelectedRecords($action === 'chunked' ? 1 : null),
                during: static fn () => livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => true])
                    ->set('isTrackingDeselectedTableRecords', true)
                    ->callTableBulkAction($action === 'chunked' ? 'customBulk' : $action, [])
                    ->assertDispatched('customBulk-called', function (string $name, array $parameters) use ($crossesBatchBoundary): bool {
                        expect($parameters['quantities'])->toEqualCanonicalizing($crossesBatchBoundary ? [3, 7, 11] : [3, 7]);

                        return true;
                    }),
            ),
        );
    })->with([
        'fetched' => ['customBulk', false],
        'query' => ['queryBulk', false],
        'chunked' => ['chunked', false],
        'query across batch boundary' => ['queryBulk', true],
    ]);

    it('uses pivot keys for explicit selection with `allowDuplicates()`', function (string $selection, bool $checksSelectability, string $action): void {
        $ticket = Ticket::factory()->create();
        $otherTicket = Ticket::factory()->create();
        $sales = Department::factory()->create(['name' => 'Sales']);
        $engineering = Department::factory()->create(['name' => 'Engineering']);
        $otherTicket->departments()->attach($sales);
        $otherTicket->departments()->attach($sales);
        $ticket->departments()->attach($sales, ['quantity' => 3]);
        $ticket->departments()->attach($sales, ['quantity' => 7]);
        $ticket->departments()->attach($engineering, ['quantity' => 9]);
        $selectsCurrentPageOnly = in_array($selection, ['page', 'groupPage'], true);

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->deselectAllRecordsWhenFiltered(false)
                ->selectCurrentPageOnly($selectsCurrentPageOnly)
                ->paginationPageOptions($selectsCurrentPageOnly ? [1] : null)
                ->defaultSort('department_ticket.id')
                ->groups([Group::make('name')])
                ->modifyQueryUsing(static fn (Builder $query): Builder => $query->withGlobalScope(
                    'projection',
                    static fn (Builder $query): Builder => $query->select('departments.*')->withCount('tickets'),
                ))
                ->checkIfRecordIsSelectableUsing($checksSelectability ? static fn (Department $record): bool => $record->quantity !== 7 : null),
            during: function () use ($ticket, $selection, $selectsCurrentPageOnly, $action, $checksSelectability): void {
                $component = livewire(TicketDepartmentsReorderableTable::class, [
                    'ticketKey' => $ticket->getKey(),
                    'duplicates' => true,
                    'isPaginated' => $selectsCurrentPageOnly,
                ])->searchTable('Sales');

                if (in_array($selection, ['group', 'groupPage'], true)) {
                    $component->set('tableGrouping', 'name:asc');
                }

                $keys = in_array($selection, ['group', 'groupPage'], true) ?
                    $component->instance()->getGroupedSelectableTableRecordKeys('Sales') :
                    $component->instance()->getAllSelectableTableRecordKeys();

                BulkAction::configureUsing(
                    static fn (BulkAction $bulkAction) => $bulkAction->chunkSelectedRecords($action === 'chunked' ? 1 : null),
                    during: static fn () => $component->searchTable('Engineering')
                        ->callTableBulkAction($action === 'chunked' ? 'customBulk' : $action, $keys)
                        ->assertDispatched('customBulk-called', quantities: ($selectsCurrentPageOnly || $checksSelectability) ? [3] : [3, 7]),
                );
            },
        );
    })->with(['all', 'page', 'group', 'groupPage'])->with([false, true])->with(['customBulk', 'queryBulk', 'chunked']);
});

describe('selectability and individual authorization', function (): void {
    it('does not receive non-selectable records when using select all', function (): void {
        // 2 published (selectable) and 1 unpublished (non-selectable)
        $publishedPosts = Post::factory()->count(2)->create(['is_published' => true]);
        Post::factory()->create(['is_published' => false]);

        livewire(SelectablePostsTable::class)
            ->set('isTrackingDeselectedTableRecords', true)
            ->set('deselectedTableRecords', [])
            ->callTableBulkAction('customBulk', [])
            ->assertDispatched('customBulk-called', records: $publishedPosts->pluck('id')->toArray());
    });

    it('does not delete non-selectable records when using select all with a query-based action', function (): void {
        // 2 published (selectable) and 1 unpublished (non-selectable)
        $publishedPosts = Post::factory()->count(2)->create(['is_published' => true]);
        $unpublishedPost = Post::factory()->create(['is_published' => false]);

        livewire(SelectablePostsTable::class)
            ->set('isTrackingDeselectedTableRecords', true)
            ->set('deselectedTableRecords', [])
            ->callTableBulkAction('queryBulkDelete', []);

        foreach ($publishedPosts as $post) {
            assertSoftDeleted($post);
        }

        $this->assertDatabaseHas('posts', [
            'id' => $unpublishedPost->id,
            'deleted_at' => null,
        ]);
    });

    it('deletes every record when all are selectable using a query-based action', function (): void {
        $publishedPosts = Post::factory()->count(3)->create(['is_published' => true]);

        livewire(SelectablePostsTable::class)
            ->set('isTrackingDeselectedTableRecords', true)
            ->set('deselectedTableRecords', [])
            ->callTableBulkAction('queryBulkDelete', []);

        foreach ($publishedPosts as $post) {
            assertSoftDeleted($post);
        }
    });

    it('does not receive non-selectable records when selecting specific records', function (): void {
        // 2 published (selectable) and 1 unpublished (non-selectable)
        $publishedPosts = Post::factory()->count(2)->create(['is_published' => true]);
        $unpublishedPost = Post::factory()->create(['is_published' => false]);

        livewire(SelectablePostsTable::class)
            ->callTableBulkAction('customBulk', [$publishedPosts->first(), $publishedPosts->last(), $unpublishedPost])
            ->assertDispatched('customBulk-called', records: $publishedPosts->pluck('id')->toArray());
    });

    it('respects both deselection and selectability when using select all', function (): void {
        // 2 published (selectable) and 1 unpublished (non-selectable)
        $publishedPosts = Post::factory()->count(2)->create(['is_published' => true]);
        Post::factory()->create(['is_published' => false]);

        livewire(SelectablePostsTable::class)
            ->set('isTrackingDeselectedTableRecords', true)
            ->set('deselectedTableRecords', [$publishedPosts->first()->getKey()])
            ->callTableBulkAction('customBulk', [])
            ->assertDispatched('customBulk-called', records: [$publishedPosts->last()->id]);
    });

    it('does not delete non-selectable records when selecting specific records with a query-based action', function (): void {
        // 2 published (selectable) and 1 unpublished (non-selectable)
        $publishedPosts = Post::factory()->count(2)->create(['is_published' => true]);
        $unpublishedPost = Post::factory()->create(['is_published' => false]);

        livewire(SelectablePostsTable::class)
            ->callTableBulkAction('queryBulkDelete', [$publishedPosts->first(), $publishedPosts->last(), $unpublishedPost]);

        foreach ($publishedPosts as $post) {
            assertSoftDeleted($post);
        }

        $this->assertDatabaseHas('posts', [
            'id' => $unpublishedPost->id,
            'deleted_at' => null,
        ]);
    });

    it('returns `false` from `checksIfRecordIsSelectable()` when no selectability closure is set', function (): void {
        $table = livewire(PostsTable::class)->instance()->getTable();

        expect($table->checksIfRecordIsSelectable())->toBeFalse();
    });

    it('returns `true` from `isRecordSelectable()` for any record when no selectability closure is set', function (): void {
        $post = Post::factory()->create(['is_published' => false]);

        $table = livewire(PostsTable::class)->instance()->getTable();

        expect($table->isRecordSelectable($post))->toBeTrue();
    });

    it('only passes records that pass `authorizeIndividualRecords()` to the action body for a mixed selection', function (): void {
        $posts = Post::factory()->count(4)->create();

        $authorizedPosts = $posts->take(2);

        PostsTable::$authorizedRecordKeys = $authorizedPosts->pluck('id')->all();

        livewire(PostsTable::class)
            ->callTableBulkAction('individuallyAuthorized', $posts)
            ->assertDispatched('individually-authorized-processed', keys: $authorizedPosts->pluck('id')->toArray())
            ->assertNotDispatched('individually-authorized-processed', keys: $posts->pluck('id')->toArray());

        PostsTable::$authorizedRecordKeys = [];
    });

    it('passes no records to the action body when every record fails `authorizeIndividualRecords()`', function (): void {
        $posts = Post::factory()->count(3)->create();

        PostsTable::$authorizedRecordKeys = [];

        livewire(PostsTable::class)
            ->callTableBulkAction('individuallyAuthorized', $posts)
            ->assertDispatched('individually-authorized-processed', keys: []);
    });

    it('passes every record to the action body when all records pass `authorizeIndividualRecords()`', function (): void {
        $posts = Post::factory()->count(3)->create();

        PostsTable::$authorizedRecordKeys = $posts->pluck('id')->all();

        livewire(PostsTable::class)
            ->callTableBulkAction('individuallyAuthorized', $posts)
            ->assertDispatched('individually-authorized-processed', keys: $posts->pluck('id')->toArray());

        PostsTable::$authorizedRecordKeys = [];
    });

    it('keeps distinct numeric authorization messages while grouping identical messages', function (): void {
        $posts = Post::factory()->count(3)->sequence(['title' => '01'], ['title' => '1'], ['title' => '01'])->create();
        $messages = collect();

        DeleteBulkAction::configureUsing(
            static fn (DeleteBulkAction $action): DeleteBulkAction => $action
                ->authorizeIndividualRecords(static fn (Post $record): Response => Response::deny($record->title))
                ->failureNotificationTitle(static function (array $authorizationFailureMessages) use ($messages): string {
                    $messages->push(...$authorizationFailureMessages);

                    return 'Deletion denied';
                }),
            during: static fn () => livewire(PostsTable::class)->callTableBulkAction(DeleteBulkAction::class, $posts),
        );

        expect($messages->all())->toBe(['01', '1'])
            ->and(Post::count())->toBe(3);
    });

    it('keeps plain authorization messages separate from keyed response counts', function (): void {
        $posts = Post::factory()->count(3)->sequence(['title' => 'Keyed'], ['title' => 'Keyed'], ['title' => 'Plain'])->create();
        $messages = collect();

        DeleteBulkAction::configureUsing(
            static fn (DeleteBulkAction $action): DeleteBulkAction => $action
                ->authorizeIndividualRecords(static fn (Post $record): Response => $record->title === 'Plain'
                    ? Response::deny('Denied 1')
                    : DenyResponse::make('policy', static fn (int $count): string => "Denied {$count}"))
                ->failureNotificationTitle(static function (array $authorizationFailureMessages) use ($messages): string {
                    $messages->push(...$authorizationFailureMessages);

                    return 'Deletion denied';
                }),
            during: static fn () => livewire(PostsTable::class)->callTableBulkAction(DeleteBulkAction::class, $posts),
        );

        expect($messages->all())->toBe(['Denied 2', 'Denied 1'])
            ->and(Post::count())->toBe(3);
    });

    it('returns `true` from `checksIfRecordIsSelectable()` when a selectability closure is set', function (): void {
        $table = livewire(SelectablePostsTable::class)->instance()->getTable();

        expect($table->checksIfRecordIsSelectable())->toBeTrue();
    });

    it('evaluates the selectability closure per record in `isRecordSelectable()`', function (): void {
        $publishedPost = Post::factory()->create(['is_published' => true]);
        $unpublishedPost = Post::factory()->create(['is_published' => false]);

        $table = livewire(SelectablePostsTable::class)->instance()->getTable();

        expect($table->isRecordSelectable($publishedPost))->toBeTrue()
            ->and($table->isRecordSelectable($unpublishedPost))->toBeFalse();
    });

    it('can still track deselected records when a selectability closure is set', function (): void {
        $table = livewire(SelectablePostsTable::class)->instance()->getTable();

        expect($table->canTrackDeselectedRecords())->toBeTrue();
    });

    it('only includes selectable records in `getAllSelectableTableRecordKeys()`', function (): void {
        // 2 published (selectable) and 1 unpublished (non-selectable)
        $publishedPosts = Post::factory()->count(2)->create(['is_published' => true]);
        Post::factory()->create(['is_published' => false]);

        $keys = livewire(SelectablePostsTable::class)->instance()->getAllSelectableTableRecordKeys();

        expect($keys)->toEqualCanonicalizing(
            $publishedPosts->pluck('id')->map(fn (int $id): string => (string) $id)->all(),
        );
    });

    it('includes every record in `getAllSelectableTableRecordKeys()` when no selectability closure is set', function (): void {
        $posts = Post::factory()->count(3)->create(['is_published' => false]);

        $keys = livewire(PostsTable::class)->instance()->getAllSelectableTableRecordKeys();

        expect($keys)->toEqualCanonicalizing(
            $posts->pluck('id')->map(fn (int $id): string => (string) $id)->all(),
        );
    });

    it('returns string keys from `getAllSelectableTableRecordKeys()` for custom data', function (): void {
        $keys = livewire(CustomDataTable::class)->instance()->getAllSelectableTableRecordKeys();

        expect($keys)->toBe(['1', '2', '3']);
    });

    it('only counts selectable records in `getAllSelectableTableRecordsCount()`', function (): void {
        // 2 published (selectable) and 1 unpublished (non-selectable)
        Post::factory()->count(2)->create(['is_published' => true]);
        Post::factory()->create(['is_published' => false]);

        expect(livewire(SelectablePostsTable::class)->instance()->getAllSelectableTableRecordsCount())->toBe(2);
    });

    it('counts every record in `getAllSelectableTableRecordsCount()` when no selectability closure is set', function (): void {
        Post::factory()->count(3)->create();

        expect(livewire(PostsTable::class)->instance()->getAllSelectableTableRecordsCount())->toBe(3);
    });
});

describe('selectable records query', function (): void {
    beforeEach(function (): void {
        $this->selectablePosts = Post::factory()->count(2)->create(['is_published' => true, 'rating' => 8]);
        $this->lowRatedPost = Post::factory()->create(['is_published' => true, 'rating' => 2]);
        $this->unpublishedPosts = Post::factory()->count(2)->create(['is_published' => false, 'rating' => 8]);
        $this->publishedKeys = [...$this->selectablePosts->modelKeys(), $this->lowRatedPost->getKey()];
    });

    it('reports whether a selectable records query is set', function (): void {
        expect(livewire(QuerySelectablePostsTable::class)->instance()->getTable()->hasSelectableRecordsQuery())->toBeTrue()
            ->and(livewire(PostsTable::class)->instance()->getTable()->hasSelectableRecordsQuery())->toBeFalse();
    });

    it('returns the query untouched from `modifySelectableRecordsQuery()` when no selectable records query is set', function (): void {
        $query = Post::query();

        expect(livewire(PostsTable::class)->instance()->getTable()->modifySelectableRecordsQuery($query))->toBe($query);
    });

    it('falls back to the original query when the selectable records query callback returns nothing', function (): void {
        $table = livewire(PostsTable::class)->instance()->getTable()
            ->selectableRecordsQuery(static function (Builder $query): void {
                $query->where('is_published', true);
            });

        expect($table->modifySelectableRecordsQuery(Post::query())->pluck('id')->all())
            ->toEqualCanonicalizing($this->publishedKeys);
    });

    it('uses a query returned from the selectable records query callback', function (): void {
        $table = livewire(PostsTable::class)->instance()->getTable()
            ->selectableRecordsQuery(static fn (Builder $query): Builder => $query->clone()->where('is_published', true)->orWhere('rating', '<', 5));

        expect($table->modifySelectableRecordsQuery(Post::query()->where('rating', '>=', 5))->pluck('id')->all())
            ->toEqualCanonicalizing($this->selectablePosts->modelKeys());
    });

    it('keeps disjunctive selectability within table and selection constraints', function (bool $selectsAll, string $action): void {
        $excludedPost = $this->unpublishedPosts->last();
        $ineligiblePost = Post::factory()->create(['is_published' => false, 'rating' => 1]);
        $expectedKeys = $selectsAll
            ? [$this->selectablePosts->last()->getKey(), $this->lowRatedPost->getKey(), $this->unpublishedPosts->first()->getKey()]
            : [$this->selectablePosts->first()->getKey(), $this->unpublishedPosts->first()->getKey()];

        Table::configureUsing(
            static fn (Table $table): Table => $table->modifyQueryUsing(
                static fn (Builder $query): Builder => $query->whereKeyNot($excludedPost->getKey()),
            ),
            during: function () use ($selectsAll, $action, $excludedPost, $ineligiblePost, $expectedKeys): void {
                $component = livewire(QuerySelectablePostsTable::class, ['shouldUseDisjunction' => true]);

                if ($selectsAll) {
                    $component
                        ->set('isTrackingDeselectedTableRecords', true)
                        ->set('deselectedTableRecords', [(string) $this->selectablePosts->first()->getKey()]);
                }

                $component->callTableBulkAction($action, $selectsAll ? [] : [
                    $this->selectablePosts->first(),
                    $this->unpublishedPosts->first(),
                    $excludedPost,
                    $ineligiblePost,
                ]);

                if ($action === 'customBulk') {
                    $component->assertDispatched('customBulk-called', fn (string $name, array $parameters): bool => collect($parameters['records'])->map(intval(...))->sort()->values()->all() === collect($expectedKeys)->sort()->values()->all());

                    return;
                }

                expect(Post::onlyTrashed()->pluck('id')->all())->toEqualCanonicalizing($expectedKeys);
            },
        );
    })->with([false, true])->with(['customBulk', 'queryBulkDelete']);

    it('counts selectable records in a grouped base query', function (): void {
        Table::configureUsing(
            static fn (Table $table): Table => $table->modifyQueryUsing(
                static fn (Builder $query): Builder => $query->select('posts.id')->groupBy('posts.id'),
            ),
            during: function (): void {
                $component = livewire(QuerySelectablePostsTable::class)->instance();

                expect($component->getAllSelectableTableRecordsCount())->toBe(3)
                    ->and($component->getAllSelectableTableRecordKeys())->toEqualCanonicalizing(array_map(strval(...), $this->publishedKeys));
            },
        );
    });

    it('does not treat a selectable records query as a selectability callback', function (): void {
        $table = livewire(QuerySelectablePostsTable::class)->instance()->getTable();

        expect($table->checksIfRecordIsSelectable())->toBeFalse()
            ->and($table->isRecordSelectableUsingCallback($this->unpublishedPosts->first()))->toBeTrue();
    });

    it('only counts records matching the query in `getAllSelectableTableRecordsCount()`', function (bool $shouldSelectCurrentPageOnly, bool $shouldCheckSelectabilityUsingCallback): void {
        $component = livewire(QuerySelectablePostsTable::class, [
            'shouldSelectCurrentPageOnly' => $shouldSelectCurrentPageOnly,
            'shouldCheckSelectabilityUsingCallback' => $shouldCheckSelectabilityUsingCallback,
        ])->instance();

        expect($component->getAllSelectableTableRecordsCount())->toBe($shouldCheckSelectabilityUsingCallback ? 2 : 3);
    })->with([false, true])->with([false, true]);

    it('counts selectable records without loading any models', function (): void {
        $component = livewire(QuerySelectablePostsTable::class)->instance();

        $retrievedCount = 0;
        Post::retrieved(function () use (&$retrievedCount): void {
            $retrievedCount++;
        });

        expect($component->getAllSelectableTableRecordsCount())->toBe(3)
            ->and($retrievedCount)->toBe(0);
    });

    it('only includes records matching the query in `getAllSelectableTableRecordKeys()`', function (bool $shouldSelectCurrentPageOnly, bool $shouldCheckSelectabilityUsingCallback): void {
        $keys = livewire(QuerySelectablePostsTable::class, [
            'shouldSelectCurrentPageOnly' => $shouldSelectCurrentPageOnly,
            'shouldCheckSelectabilityUsingCallback' => $shouldCheckSelectabilityUsingCallback,
        ])->instance()->getAllSelectableTableRecordKeys();

        $expectedKeys = $shouldCheckSelectabilityUsingCallback ? $this->selectablePosts->modelKeys() : $this->publishedKeys;

        expect($keys)->toEqualCanonicalizing(array_map(strval(...), $expectedKeys));
    })->with([false, true])->with([false, true]);

    it('only includes records matching the query in `getGroupedSelectableTableRecordKeys()`', function (bool $shouldSelectCurrentPageOnly): void {
        Table::configureUsing(
            static fn (Table $table): Table => $table->groups([Group::make('rating')]),
            during: function () use ($shouldSelectCurrentPageOnly): void {
                $keys = livewire(QuerySelectablePostsTable::class, ['shouldSelectCurrentPageOnly' => $shouldSelectCurrentPageOnly])
                    ->set('tableGrouping', 'rating:asc')
                    ->instance()
                    ->getGroupedSelectableTableRecordKeys('8');

                expect($keys)->toEqualCanonicalizing(array_map(strval(...), $this->selectablePosts->modelKeys()));
            },
        );
    })->with([false, true]);

    it('evaluates the query per record in `isRecordSelectable()`', function (): void {
        $table = livewire(QuerySelectablePostsTable::class)->instance()->getTable();

        expect($table->isRecordSelectable($this->selectablePosts->first()))->toBeTrue()
            ->and($table->isRecordSelectable($this->lowRatedPost))->toBeTrue()
            ->and($table->isRecordSelectable($this->unpublishedPosts->first()))->toBeFalse();
    });

    it('can select eligible records exposed by `TrashedFilter`', function (): void {
        $post = $this->selectablePosts->first();
        $post->delete();

        Table::configureUsing(
            static fn (Table $table): Table => $table->filters([TrashedFilter::make()])->deferFilters(false),
            during: function () use ($post): void {
                $component = livewire(QuerySelectablePostsTable::class)->filterTable('trashed', false)->instance();

                expect($component->getTable()->isRecordSelectable($component->getTableRecords()->first()))->toBeTrue()
                    ->and($component->getAllSelectableTableRecordKeys())->toBe([(string) $post->getKey()]);
            },
        );
    });

    it('does not apply the base query offset twice when checking visible records', function (bool $shouldUseGlobalScope): void {
        $scope = static fn (Builder $query): Builder => $query->reorder('posts.id')->offset(1)->limit(4);

        Table::configureUsing(
            static fn (Table $table): Table => $table->paginated(false)->modifyQueryUsing(
                $shouldUseGlobalScope ? static fn (Builder $query): Builder => $query->withGlobalScope('bounded', $scope) : $scope,
            ),
            during: function (): void {
                $component = livewire(QuerySelectablePostsTable::class)->instance();
                $records = $component->getTableRecords();

                expect($records->modelKeys())->toBe([
                    $this->selectablePosts->last()->getKey(),
                    $this->lowRatedPost->getKey(),
                    ...$this->unpublishedPosts->modelKeys(),
                ])
                    ->and($records->map(fn (Post $record): bool => $component->getTable()->isRecordSelectable($record))->all())->toBe([true, true, false, false]);
            },
        );
    })->with([false, true]);

    it('requires records to satisfy both the query and the callback in `isRecordSelectable()`', function (): void {
        $table = livewire(QuerySelectablePostsTable::class, ['shouldCheckSelectabilityUsingCallback' => true])->instance()->getTable();

        expect($table->isRecordSelectable($this->selectablePosts->first()))->toBeTrue()
            ->and($table->isRecordSelectable($this->lowRatedPost))->toBeFalse()
            ->and($table->isRecordSelectable($this->unpublishedPosts->first()))->toBeFalse();
    });

    it('checks every record on the current page with a single query', function (): void {
        $component = livewire(QuerySelectablePostsTable::class)->instance();
        $component->flushCachedTableRecords();
        $records = $component->getTableRecords();

        DB::enableQueryLog();
        DB::flushQueryLog();

        $results = $records->map(fn (Post $record): bool => $component->getTable()->isRecordSelectable($record))->all();

        expect(count(DB::getQueryLog()))->toBe(1)
            ->and(array_values(array_filter($results)))->toHaveCount(3);

        DB::disableQueryLog();
    });

    it('caches query selectability until the table records are flushed', function (): void {
        $component = livewire(QuerySelectablePostsTable::class)->instance();
        $post = $this->selectablePosts->first();

        expect($component->isTableRecordSelectableUsingQuery($post))->toBeTrue();

        $post->update(['is_published' => false]);

        expect($component->isTableRecordSelectableUsingQuery($post))->toBeTrue();

        $component->flushCachedTableRecords();

        expect($component->isTableRecordSelectableUsingQuery($post))->toBeFalse();
    });

    it('returns `true` from `isTableRecordSelectableUsingQuery()` when no selectable records query is set', function (): void {
        expect(livewire(PostsTable::class)->instance()->isTableRecordSelectableUsingQuery($this->unpublishedPosts->first()))->toBeTrue();
    });

    it('does not receive records excluded by the query when using select all', function (bool $shouldSelectCurrentPageOnly, bool $shouldCheckSelectabilityUsingCallback): void {
        $expectedKeys = $shouldCheckSelectabilityUsingCallback ? $this->selectablePosts->modelKeys() : $this->publishedKeys;

        livewire(QuerySelectablePostsTable::class, [
            'shouldSelectCurrentPageOnly' => $shouldSelectCurrentPageOnly,
            'shouldCheckSelectabilityUsingCallback' => $shouldCheckSelectabilityUsingCallback,
        ])
            ->set('isTrackingDeselectedTableRecords', true)
            ->set('deselectedTableRecords', [])
            ->callTableBulkAction('customBulk', [])
            ->assertDispatched('customBulk-called', fn (string $name, array $parameters): bool => collect($parameters['records'])->map(intval(...))->sort()->values()->all() === collect($expectedKeys)->sort()->values()->all());
    })->with([false, true])->with([false, true]);

    it('does not receive records excluded by the query when selecting specific records', function (): void {
        $expectedKeys = $this->selectablePosts->modelKeys();

        livewire(QuerySelectablePostsTable::class)
            ->callTableBulkAction('customBulk', [...$this->selectablePosts, $this->unpublishedPosts->first()])
            ->assertDispatched('customBulk-called', fn (string $name, array $parameters): bool => collect($parameters['records'])->map(intval(...))->sort()->values()->all() === collect($expectedKeys)->sort()->values()->all());
    });

    it('does not delete records excluded by the query with a query-based action', function (bool $selectsAll): void {
        $component = livewire(QuerySelectablePostsTable::class);

        if ($selectsAll) {
            $component
                ->set('isTrackingDeselectedTableRecords', true)
                ->set('deselectedTableRecords', []);
        }

        $component->callTableBulkAction('queryBulkDelete', $selectsAll ? [] : [...$this->selectablePosts, ...$this->unpublishedPosts]);

        foreach ($this->selectablePosts as $post) {
            assertSoftDeleted($post);
        }

        foreach ($this->unpublishedPosts as $post) {
            $this->assertDatabaseHas('posts', [
                'id' => $post->getKey(),
                'deleted_at' => null,
            ]);
        }
    })->with([false, true]);

    it('respects the query together with `maxSelectableRecords()`', function (): void {
        $expectedKeys = [$this->selectablePosts->last()->getKey(), $this->lowRatedPost->getKey()];

        Table::configureUsing(
            static fn (Table $table): Table => $table->maxSelectableRecords(2)->defaultSort('id', 'desc'),
            during: static fn () => livewire(QuerySelectablePostsTable::class)
                ->set('isTrackingDeselectedTableRecords', true)
                ->callTableBulkAction('customBulk', [])
                ->assertDispatched('customBulk-called', fn (string $name, array $parameters): bool => collect($parameters['records'])->map(intval(...))->sort()->values()->all() === collect($expectedKeys)->sort()->values()->all()),
        );
    });

    it('counts records matching the query across every page', function (): void {
        Table::configureUsing(
            static fn (Table $table): Table => $table->paginationPageOptions([1])->defaultSort('id'),
            during: function (): void {
                $component = livewire(QuerySelectablePostsTable::class)->instance();

                expect($component->getTableRecords())->toHaveCount(1)
                    ->and($component->getAllSelectableTableRecordsCount())->toBe(3)
                    ->and($component->getAllSelectableTableRecordKeys())->toEqualCanonicalizing(array_map(strval(...), $this->publishedKeys));
            },
        );
    });

    it('only counts the current page when selecting the current page only', function (): void {
        Table::configureUsing(
            static fn (Table $table): Table => $table->paginationPageOptions([4])->defaultSort('id'),
            during: function (): void {
                $component = livewire(QuerySelectablePostsTable::class, ['shouldSelectCurrentPageOnly' => true])->instance();

                expect($component->getTableRecords())->toHaveCount(4)
                    ->and($component->getAllSelectableTableRecordsCount())->toBe(3)
                    ->and($component->getAllSelectableTableRecordKeys())->toEqualCanonicalizing(array_map(strval(...), $this->publishedKeys));
            },
        );
    });

    it('checks records outside of the current page with `isTableRecordSelectableUsingQuery()`', function (): void {
        Table::configureUsing(
            static fn (Table $table): Table => $table->paginationPageOptions([1])->defaultSort('id'),
            during: function (): void {
                $component = livewire(QuerySelectablePostsTable::class)->instance();
                $component->getTableRecords();

                expect($component->isTableRecordSelectableUsingQuery($this->lowRatedPost))->toBeTrue()
                    ->and($component->isTableRecordSelectableUsingQuery($this->unpublishedPosts->first()))->toBeFalse()
                    ->and($component->isTableRecordSelectableUsingQuery($this->unpublishedPosts->last()))->toBeFalse()
                    ->and($component->getTable()->isRecordSelectable($this->selectablePosts->last()))->toBeTrue();
            },
        );
    });

    it('combines the query with table filters when counting and selecting all', function (): void {
        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->filters([
                    Filter::make('highRated')->query(static fn (Builder $query): Builder => $query->where('rating', '>=', 5)),
                ])
                ->deferFilters(false),
            during: function (): void {
                $component = livewire(QuerySelectablePostsTable::class)->filterTable('highRated');

                expect($component->instance()->getAllSelectableTableRecordsCount())->toBe(2);

                $expectedKeys = $this->selectablePosts->modelKeys();

                $component
                    ->set('isTrackingDeselectedTableRecords', true)
                    ->set('deselectedTableRecords', [])
                    ->callTableBulkAction('customBulk', [])
                    ->assertDispatched('customBulk-called', fn (string $name, array $parameters): bool => collect($parameters['records'])->map(intval(...))->sort()->values()->all() === collect($expectedKeys)->sort()->values()->all());
            },
        );
    });

    it('applies the query to pivot rows with `allowDuplicates()`', function (string $action): void {
        $ticket = Ticket::factory()->create();
        Department::factory()->count(5)->create();
        $department = Department::factory()->create();

        foreach ([3, 5, 7] as $quantity) {
            $ticket->departments()->attach($department, ['quantity' => $quantity]);
        }

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->modifyQueryUsing(static fn (Builder $query): Builder => $query->select('departments.*'))
                ->selectableRecordsQuery(
                    static fn (Builder $query): Builder => $query->where('department_ticket.quantity', '!=', 5),
                ),
            during: static function () use ($ticket, $action): void {
                $component = livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => true]);

                expect($component->instance()->getAllSelectableTableRecordsCount())->toBe(2)
                    ->and($component->instance()->getAllSelectableTableRecordKeys())->toHaveCount(2)
                    ->and($component->instance()->getTableRecords())->toHaveCount(3)
                    ->and($component->instance()->getTableRecords()->mapWithKeys(fn (Department $record): array => [$record->quantity => $component->instance()->getTable()->isRecordSelectable($record)])->all())->toEqual([3 => true, 5 => false, 7 => true]);

                BulkAction::configureUsing(
                    static fn (BulkAction $bulkAction) => $bulkAction->chunkSelectedRecords($action === 'chunked' ? 1 : null),
                    during: static fn () => $component
                        ->set('isTrackingDeselectedTableRecords', true)
                        ->callTableBulkAction($action === 'chunked' ? 'customBulk' : $action, [])
                        ->assertDispatched('customBulk-called', function (string $name, array $parameters): bool {
                            expect($parameters['quantities'])->toEqualCanonicalizing([3, 7]);

                            return true;
                        }),
                );
            },
        );
    })->with(['customBulk', 'queryBulk', 'chunked']);
});

class BundledBulkActionsTable extends PostsTable
{
    public function table(Table $table): Table
    {
        return $table->query(Post::query());
    }
}

class QuerySelectablePostsTable extends SelectablePostsTable
{
    public bool $shouldCheckSelectabilityUsingCallback = false;

    public bool $shouldSelectCurrentPageOnly = false;

    public bool $shouldUseDisjunction = false;

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->checkIfRecordIsSelectableUsing($this->shouldCheckSelectabilityUsingCallback ? static fn (Post $record): bool => $record->rating >= 5 : null)
            ->selectableRecordsQuery(fn (Builder $query): Builder => $query
                ->where('is_published', true)
                ->when($this->shouldUseDisjunction, static fn (Builder $query): Builder => $query->orWhere('rating', '>=', 5)))
            ->selectCurrentPageOnly($this->shouldSelectCurrentPageOnly);
    }
}

class QuerySelectablePostsTableWithSelectedRecordsAction extends QuerySelectablePostsTable
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->headerActions([
                Action::make('updateSelectedRecords')
                    ->accessSelectedRecords()
                    ->mountUsing(static fn (Collection $selectedRecords) => $selectedRecords->each->update(['is_published' => false]))
                    ->action(static fn (Collection $selectedRecords) => $selectedRecords->each->delete()),
            ]);
    }
}

class StringKeyBulkSelectionDepartment extends Department
{
    protected $table = 'departments';

    protected $primaryKey = 'name';

    protected $keyType = 'string';

    public $incrementing = false;
}

class StringKeyBulkSelectionPivot extends Pivot
{
    protected $keyType = 'string';
}

class StringKeyBulkSelectionTable extends PostsTable
{
    public function table(Table $table): Table
    {
        return $table
            ->query(StringKeyBulkSelectionDepartment::query())
            ->columns([TextColumn::make('name')])
            ->selectable();
    }
}

class AggregateBulkSelectionTable extends PostsTable
{
    public bool $hidesAggregate = false;

    public bool $isAggregateColumnSortable = true;

    public function table(Table $table): Table
    {
        return $table
            ->query(User::query())
            ->columns([
                TextColumn::make('posts_count')
                    ->counts(['posts', 'posts as published_posts_count' => static fn (Builder $query): Builder => $query->where('is_published', true)])
                    ->when($this->isAggregateColumnSortable, static fn (TextColumn $column): TextColumn => $column->sortable())
                    ->toggleable(isToggledHiddenByDefault: $this->hidesAggregate),
            ])
            ->toolbarActions([BulkAction::make('inspect')]);
    }
}
