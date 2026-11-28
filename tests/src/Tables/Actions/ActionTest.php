<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\AttachAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DetachAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Livewire\PostsTable;
use Filament\Tests\Fixtures\Livewire\PostsTableWithGroupedRecordActions;
use Filament\Tests\Fixtures\Livewire\PostsTableWithToggleableRecordActions;
use Filament\Tests\Fixtures\Livewire\TicketDepartmentsReorderableTable;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Tables\TestCase;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertSoftDeleted;

uses(TestCase::class);

describe('calling actions', function (): void {
    it('can call action', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($post));

        assertSoftDeleted($post);

        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callTableAction(DeleteAction::class, $post);

        assertSoftDeleted($post);
    });

    it('can call an action with data', function (): void {
        livewire(PostsTable::class)
            ->callAction(TestAction::make('data')->table(), data: [
                'payload' => $payload = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('data-called', data: [
                'payload' => $payload,
            ]);

        livewire(PostsTable::class)
            ->callTableAction('data', data: [
                'payload' => $payload = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('data-called', data: [
                'payload' => $payload,
            ]);
    });

    it('can call action inside group', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction(TestAction::make('groupedDelete')->table($post));

        assertSoftDeleted($post);

        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callTableAction('groupedDelete', $post);

        assertSoftDeleted($post);
    });

    it('can detach duplicate records sequentially with `allowDuplicates()`', function (): void {
        $ticket = Ticket::factory()->create();
        $otherTicket = Ticket::factory()->create();
        $department = Department::factory()->create();
        $otherTicket->departments()->attach($department, ['quantity' => 99]);
        $ticket->departments()->attach($department, ['quantity' => 3]);
        $ticket->departments()->attach($department, ['quantity' => 7]);
        $pivotKeys = DB::table('department_ticket')->where('ticket_id', $ticket->getKey())->orderBy('id')->pluck('id')->all();

        Table::configureUsing(
            static fn (Table $table): Table => $table->defaultSort('department_ticket.id')->recordActions([DetachAction::make()]),
            during: function () use ($ticket, $pivotKeys): void {
                $component = livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => true]);

                foreach ($pivotKeys as $index => $pivotKey) {
                    $table = $component->instance()->getTable();
                    $record = $component->instance()->getTableRecords()->first();
                    $context = $table->getAction('detach')->record($record)->getContext();

                    expect($context['recordKey'])->toBe((string) $pivotKey);

                    $component->call('mountAction', 'detach', [], $context)->callMountedAction()->assertNotified();

                    expect(DB::table('department_ticket')->where('ticket_id', $ticket->getKey())->pluck('quantity')->all())->toEqual($index === 0 ? [7] : []);
                }
            },
        );

        expect($otherTicket->departments()->pluck('quantity')->all())->toEqual([99]);
    });

    it('can validate an action\'s data', function (): void {
        livewire(PostsTable::class)
            ->callAction(TestAction::make('data')->table(), data: [
                'payload' => null,
            ])
            ->assertHasFormErrors(['payload' => ['required']])
            ->assertNotDispatched('data-called');

        livewire(PostsTable::class)
            ->callTableAction('data', data: [
                'payload' => null,
            ])
            ->assertHasFormErrors(['payload' => ['required']])
            ->assertNotDispatched('data-called');
    });

    it('can set default action data when mounted', function (): void {
        livewire(PostsTable::class)
            ->mountAction(TestAction::make('data')->table())
            ->assertSchemaStateSet([
                'foo' => 'bar',
            ]);

        livewire(PostsTable::class)
            ->mountTableAction('data')
            ->assertSchemaStateSet([
                'foo' => 'bar',
            ])
            ->assertSchemaStateSet(function (array $data): bool {
                return $data['foo'] === 'bar';
            });
    });
});

describe('replacing mounted actions', function (): void {
    it('replaces the stack and schemas with the requested table record and arguments', function (bool $usesDeprecatedWrapper): void {
        $original = Post::factory()->create(['title' => 'Original']);
        $replacement = Post::factory()->create(['title' => 'Replacement']);

        Table::configureUsing(
            static fn (Table $table): Table => $table->recordActions([
                Action::make('original')
                    ->schema([TextInput::make('old')->default('Old schema')])
                    ->extraModalFooterActions([
                        Action::make('child')->schema([TextInput::make('nested')->default('Nested schema')]),
                    ]),
                Action::make('replacement')
                    ->schema([
                        TextInput::make('title')->default(static fn (Post $record): string => $record->title),
                    ])
                    ->action(static function (Post $record, array $arguments, array $data, MountedActionArgumentsTable $livewire): void {
                        $livewire->dispatch('replacement-called', recordKey: $record->getKey(), arguments: $arguments, data: $data);
                    }),
            ]),
            during: function () use ($original, $replacement, $usesDeprecatedWrapper): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('original')->table($original))
                    ->mountAction('child')
                    ->assertCount('mountedActions', 2);

                if ($usesDeprecatedWrapper) {
                    $component->call('replaceMountedTableAction', 'replacement', (string) $replacement->getKey(), ['payload' => 'replacement']);
                } else {
                    $component->call('replaceMountedAction', 'replacement', ['payload' => 'replacement'], ['table' => true, 'recordKey' => (string) $replacement->getKey()]);
                }

                $component->assertCount('mountedActions', 1)
                    ->assertSet('mountedActions.0.name', 'replacement')
                    ->assertSet('mountedActions.0.data', ['title' => 'Replacement']);

                expect($component->instance()->getSchema('mountedActionSchema1'))->toBeNull()
                    ->and($component->instance()->getMountedActions())->toHaveCount(1)
                    ->and($component->instance()->getMountedAction()->getRecord()->is($replacement))->toBeTrue()
                    ->and($component->instance()->getMountedAction()->getArguments())->toBe(['payload' => 'replacement']);

                $component->call('callMountedAction')
                    ->assertHasNoErrors()
                    ->assertSet('mountedActions', [])
                    ->assertDispatched('replacement-called', recordKey: $replacement->getKey(), arguments: ['payload' => 'replacement'], data: ['title' => 'Replacement']);
            },
        );
    })->with([false, true]);
});

describe('nested actions', function (): void {
    it('can call a nested action registered in the modal footer', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('parent')->table($post),
                TestAction::make('footer'),
            ], [
                'bar' => $bar = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('nested-called', bar: $bar, recordKey: $post->getKey())
            ->fillForm([
                'foo' => $foo = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('parent-called', foo: $foo, recordKey: $post->getKey());
    });

    it('can call a manually modal registered nested action', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('parent')->table($post),
                TestAction::make('manuallyRegisteredModal'),
            ], [
                'bar' => $bar = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('nested-called', bar: $bar, recordKey: $post->getKey())
            ->fillForm([
                'foo' => $foo = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('parent-called', foo: $foo, recordKey: $post->getKey());
    });

    it('can call a nested action registered on a schema component', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('parent')->table($post),
                TestAction::make('nested')->schemaComponent('foo'),
            ], [
                'bar' => $bar = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('nested-called', bar: $bar, recordKey: $post->getKey())
            ->fillForm([
                'foo' => $foo = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('parent-called', foo: $foo, recordKey: $post->getKey());
    });

    it('can cancel a parent action when calling a nested action', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('parent')->table($post),
                TestAction::make('cancelParent')->schemaComponent('foo'),
            ], [
                'bar' => $bar = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('nested-called', bar: $bar, recordKey: $post->getKey())
            ->assertActionNotMounted()
            ->assertNotDispatched('parent-called');
    });

    it('can call a grouped nested action registered in the modal footer', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('groupedParent')->table($post),
                TestAction::make('footer'),
            ], [
                'bar' => $bar = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('nested-called', bar: $bar, recordKey: $post->getKey())
            ->fillForm([
                'foo' => $foo = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('grouped-parent-called', foo: $foo, recordKey: $post->getKey());
    });

    it('can call a grouped manually modal registered nested action', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('groupedParent')->table($post),
                TestAction::make('manuallyRegisteredModal'),
            ], [
                'bar' => $bar = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('nested-called', bar: $bar, recordKey: $post->getKey())
            ->fillForm([
                'foo' => $foo = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('grouped-parent-called', foo: $foo, recordKey: $post->getKey());
    });

    it('can call a grouped nested action registered on a schema component', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('groupedParent')->table($post),
                TestAction::make('nested')->schemaComponent('foo'),
            ], [
                'bar' => $bar = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('nested-called', bar: $bar, recordKey: $post->getKey())
            ->fillForm([
                'foo' => $foo = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('grouped-parent-called', foo: $foo, recordKey: $post->getKey());
    });

    it('can cancel a grouped parent action when calling a nested action', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('groupedParent')->table($post),
                TestAction::make('cancelParent')->schemaComponent('foo'),
            ], [
                'bar' => $bar = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('nested-called', bar: $bar, recordKey: $post->getKey())
            ->assertActionNotMounted()
            ->assertNotDispatched('grouped-parent-called');
    });

    it('can call a nested action with its own record when `allowDuplicates()` is enabled', function (): void {
        $ticket = Ticket::factory()->create();
        $department = Department::factory()->create();
        $ticket->departments()->attach($department);
        $pivotKey = DB::table('department_ticket')->value('id');
        $otherDepartment = Department::make(['uuid' => (string) Str::uuid()])->setKeyName('uuid')->setKeyType('string');

        Table::configureUsing(
            static fn (Table $table): Table => $table->recordActions([
                Action::make('parent')
                    ->requiresConfirmation()
                    ->extraModalFooterActions([
                        Action::make('child')
                            ->record($otherDepartment)
                            ->action(function (Department $record, TicketDepartmentsReorderableTable $livewire): void {
                                $livewire->dispatch('child-called', recordKey: $record->getKey());
                            }),
                    ]),
            ]),
            during: static fn () => livewire(TicketDepartmentsReorderableTable::class, ['ticketKey' => $ticket->getKey(), 'duplicates' => true])
                ->callAction([
                    TestAction::make('parent')->table($pivotKey),
                    TestAction::make('child'),
                ])
                ->assertDispatched('child-called', recordKey: $otherDepartment->getKey()),
        );
    });
});

describe('arguments and halting', function (): void {
    it('rechecks final Livewire state before submitting a restored table action', function (string $condition, bool $isAllowed): void {
        $post = Post::factory()->create();
        $callbacks = [];

        Table::configureUsing(
            static function (Table $table) use ($condition, &$callbacks): Table {
                return $table->recordActions([
                    Action::make('available')
                        ->schema([TextInput::make('title')->required()])
                        ->{$condition}(static fn (MountedActionArgumentsTable $livewire): bool => in_array($condition, ['visible', 'authorize']) ? $livewire->isAllowed : ! $livewire->isAllowed)
                        ->beforeFormFilled(function () use (&$callbacks): void {
                            $callbacks[] = 'beforeFormFilled';
                        })
                        ->afterFormFilled(function () use (&$callbacks): void {
                            $callbacks[] = 'afterFormFilled';
                        })
                        ->beforeFormValidated(function () use (&$callbacks): void {
                            $callbacks[] = 'beforeFormValidated';
                        })
                        ->afterFormValidated(function () use (&$callbacks): void {
                            $callbacks[] = 'afterFormValidated';
                        })
                        ->before(function () use (&$callbacks): void {
                            $callbacks[] = 'before';
                        })
                        ->action(function (array $arguments, array $data, Post $record, MountedActionArgumentsTable $livewire) use (&$callbacks): void {
                            $callbacks[] = ['action', $arguments, $livewire->isAllowed];
                            $record->update(['title' => $data['title']]);
                        })
                        ->after(function () use (&$callbacks): void {
                            $callbacks[] = 'after';
                        }),
                ]);
            },
            during: function () use ($post, $isAllowed, &$callbacks): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('available')->table($post)->arguments(['preserved' => 'mounted']))
                    ->assertActionMounted(TestAction::make('available')->table($post));

                expect($callbacks)->toBe(['beforeFormFilled', 'afterFormFilled']);
                $callbacks = [];

                $component->update(
                    updates: ['isAllowed' => $isAllowed, 'mountedActions.0.data.title' => 'Updated'],
                    calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
                )->assertHasNoErrors();

                expect($post->fresh()->title)->toBe($isAllowed ? 'Updated' : $post->title)
                    ->and($callbacks)->toBe($isAllowed ? [
                        'beforeFormValidated', 'afterFormValidated', 'before',
                        ['action', ['preserved' => 'mounted'], true], 'after',
                    ] : []);
            },
        );
    })->with(['authorize', 'visible', 'hidden', 'disabled'])->with([false, true]);

    it('resolves mounted table records against final bundled filters', function (string $filterBehavior, bool $isNested, string $placement): void {
        $post = Post::factory()->create(['is_published' => false, 'title' => 'Original']);
        $callbacks = [];

        Table::configureUsing(
            static function (Table $table) use ($filterBehavior, $placement, &$callbacks): Table {
                $makeAction = static function (string $name) use (&$callbacks): Action {
                    return Action::make($name)
                        ->schema([TextInput::make('title')->default('Original')->required()])
                        ->beforeFormFilled(function () use (&$callbacks): void {
                            $callbacks[] = 'beforeFormFilled';
                        })
                        ->afterFormFilled(function () use (&$callbacks): void {
                            $callbacks[] = 'afterFormFilled';
                        })
                        ->beforeFormValidated(function () use (&$callbacks): void {
                            $callbacks[] = 'beforeFormValidated';
                        })
                        ->before(function () use (&$callbacks): void {
                            $callbacks[] = 'before';
                        })
                        ->action(function (Post $record, array $arguments) use (&$callbacks): void {
                            $callbacks[] = ['action', $arguments];
                            $record->update(['title' => 'Updated']);
                        })
                        ->after(function () use (&$callbacks): void {
                            $callbacks[] = 'after';
                        });
                };

                $action = $makeAction('available')->extraModalFooterActions([$makeAction('child')]);

                return $table->deferFilters(false)
                    ->filters([
                        Filter::make('published')
                            ->query(static fn (Builder $query): Builder => $query->where('is_published', true))
                            ->excludeWhenResolvingRecord($filterBehavior === 'exclude only from display'),
                    ])
                    ->columns($placement === 'column' ? [TextColumn::make('title')->action($action)] : [])
                    ->recordActions(match ($placement) {
                        'group' => [ActionGroup::make([$action])],
                        'column' => [],
                        default => [$action],
                    });
            },
            during: function () use ($post, $filterBehavior, $isNested, &$callbacks): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('available')->table($post)->arguments(['preserved' => 'mounted']));

                if ($isNested) {
                    $component->call('mountAction', 'child', ['preserved' => 'mounted']);
                }

                $callbacks = [];

                $component->update(
                    updates: ['tableFilters.published.isActive' => $filterBehavior !== 'retain record'],
                    calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
                )->assertHasNoErrors();

                $isExcluded = $filterBehavior === 'exclude record';

                expect($post->fresh()->title)->toBe($isExcluded ? 'Original' : 'Updated')
                    ->and($callbacks)->toBe($isExcluded ? [] : [
                        'beforeFormValidated', 'before', ['action', ['preserved' => 'mounted']], 'after',
                    ]);

                if ($isExcluded) {
                    $component->assertSet('mountedActions', []);

                    expect($component->instance()->getSchema('mountedActionSchema0'))->toBeNull()
                        ->and($component->instance()->getSchema('mountedActionSchema1'))->toBeNull();
                } elseif ($isNested) {
                    $component->assertSet('mountedActions.0.data.title', 'Original');
                }
            },
        );
    })->with(['exclude record', 'retain record', 'exclude only from display'])->with([false, true])->with(['record', 'group', 'column']);

    it('uses the freshly resolved table record for availability and execution', function (bool $isNested, bool $isGrouped): void {
        $post = Post::factory()->create();

        Table::configureUsing(
            static function (Table $table) use ($isGrouped): Table {
                $makeAction = static fn (string $name): Action => Action::make($name)
                    ->requiresConfirmation()
                    ->authorize(static fn (Post $record, MountedActionArgumentsTable $livewire): bool => $record->request_state === ($livewire->isAllowed ? 'original' : 'updated'))
                    ->action(static fn (Post $record, MountedActionArgumentsTable $livewire) => $livewire->dispatch('fresh-record-called', state: $record->request_state));

                $child = $makeAction('child');
                $action = $makeAction('available')->extraModalFooterActions([
                    $isGrouped ? ActionGroup::make([
                        ActionGroup::make([$child])
                            ->hidden(static fn (Post $record, MountedActionArgumentsTable $livewire): bool => $record->request_state !== ($livewire->isAllowed ? 'original' : 'updated')),
                    ]) : $child,
                ]);

                return $table->modifyQueryUsing(static fn (Builder $query, MountedActionArgumentsTable $livewire): Builder => $query
                    ->select('posts.*')
                    ->selectRaw('? as request_state', [$livewire->isAllowed ? 'original' : 'updated']))
                    ->recordActions([$isGrouped ? ActionGroup::make([$action])
                        ->hidden(static fn (Post $record, MountedActionArgumentsTable $livewire): bool => $record->request_state !== ($livewire->isAllowed ? 'original' : 'updated')) : $action]);
            },
            during: function () use ($post, $isNested): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('available')->table($post)->arguments(['preserved' => 'mounted']));

                if ($isNested) {
                    $component->call('mountAction', 'child');
                }

                $component->update(
                    updates: ['isAllowed' => false],
                    calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
                )->assertDispatched('fresh-record-called', state: 'updated');
            },
        );
    })->with([false, true])->with([false, true]);

    it('resolves custom table records after bundled updates', function (bool $isRemoved, bool $isNested): void {
        Table::configureUsing(
            static function (Table $table) use ($isRemoved): Table {
                $makeAction = static fn (string $name): Action => Action::make($name)
                    ->requiresConfirmation()
                    ->before(static fn (MountedActionArgumentsTable $livewire) => $livewire->dispatch('custom-record-before'))
                    ->action(static fn (array $record, MountedActionArgumentsTable $livewire) => $livewire->dispatch('custom-record-called', title: $record['title']));

                return $table
                    ->records(static fn (MountedActionArgumentsTable $livewire): array => (! $livewire->isAllowed && $isRemoved) ? [] : [
                        'item' => ['title' => $livewire->isAllowed ? 'Original' : 'Updated'],
                    ])
                    ->recordActions([$makeAction('available')->extraModalFooterActions([$makeAction('child')])]);
            },
            during: function () use ($isRemoved, $isNested): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('available')->table('item'));

                if ($isNested) {
                    $component->call('mountAction', 'child');
                }

                $component->update(
                    updates: ['isAllowed' => false],
                    calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
                )->assertHasNoErrors();

                if ($isRemoved) {
                    $component->assertNotDispatched('custom-record-before')
                        ->assertNotDispatched('custom-record-called')
                        ->assertSet('mountedActions', []);
                } else {
                    $component->assertDispatched('custom-record-before')
                        ->assertDispatched('custom-record-called', title: 'Updated');
                }
            },
        );
    })->with([false, true])->with([false, true]);

    it('rejects changes to a mounted table record key before submission', function (string $keyUpdate, bool $isCustomRecords, bool $isNested): void {
        $post = Post::factory()->create(['title' => 'Original']);
        $otherPost = Post::factory()->create(['title' => 'Other']);
        $recordKey = $isCustomRecords ? 'original' : (string) $post->getKey();
        $otherRecordKey = $isCustomRecords ? 'other' : (string) $otherPost->getKey();

        Table::configureUsing(
            static function (Table $table) use ($isCustomRecords): Table {
                $makeAction = static fn (string $name): Action => Action::make($name)
                    ->schema([TextInput::make('title')->required()])
                    ->fillForm(static fn (Post | array $record): array => ['title' => $record['title']])
                    ->beforeFormValidated(static fn (MountedActionArgumentsTable $livewire) => $livewire->dispatch('record-key-before-validation'))
                    ->before(static fn (MountedActionArgumentsTable $livewire) => $livewire->dispatch('record-key-before'))
                    ->action(static fn (Post | array $record, array $data, MountedActionArgumentsTable $livewire) => $livewire->dispatch('record-key-called', recordKey: $livewire->getTableRecordKey($record), title: $data['title']));

                return $table
                    ->when($isCustomRecords, static fn (Table $table): Table => $table->records(static fn (): array => [
                        'original' => ['title' => 'Original'],
                        'other' => ['title' => 'Other'],
                    ]))
                    ->recordActions([$makeAction('parent')->extraModalFooterActions([$makeAction('child')])]);
            },
            during: function () use ($keyUpdate, $isNested, $recordKey, $otherRecordKey): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('parent')->table($recordKey));

                if ($isNested) {
                    $component->call('mountAction', 'child');
                }

                $component->update(
                    updates: ['mountedActions.0.context.recordKey' => match ($keyUpdate) {
                        'different' => $otherRecordKey,
                        'null' => null,
                        'array' => [$recordKey],
                        'boolean' => true,
                        'normalized' => is_numeric($recordKey) ? (int) $recordKey : $recordKey,
                        default => $recordKey,
                    }],
                    calls: [
                        ...(($keyUpdate === 'replace') ? [[
                            'method' => 'replaceMountedAction',
                            'params' => ['parent', [], ['table' => true, 'recordKey' => $otherRecordKey]],
                            'path' => '',
                        ]] : []),
                        ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
                    ],
                )->assertSuccessful()->assertHasNoErrors();

                if ($keyUpdate === 'replace') {
                    $component->assertDispatched('record-key-called', recordKey: $otherRecordKey, title: 'Other');
                } elseif (in_array($keyUpdate, ['unchanged', 'normalized'])) {
                    $component->assertDispatched('record-key-called', recordKey: $recordKey, title: 'Original');
                } else {
                    $component->assertNotDispatched('record-key-before-validation')
                        ->assertNotDispatched('record-key-before')
                        ->assertNotDispatched('record-key-called')
                        ->assertSet('mountedActions', []);

                    expect($component->instance()->getSchema('mountedActionSchema0'))->toBeNull()
                        ->and($component->instance()->getSchema('mountedActionSchema1'))->toBeNull();
                }
            },
        );
    })->with(['different', 'null', 'array', 'boolean', 'unchanged', 'normalized', 'replace'])->with([false, true])->with([false, true]);

    it('refreshes the record exposed to a mounted schema component action', function (bool $isAllowed, bool $hasAlternativeRecord, bool $usesRecordClosure): void {
        $post = Post::factory()->create();
        $alternativeRecord = Post::factory()->create();
        $alternativeRecord->setAttribute('request_state', 'alternative');

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->modifyQueryUsing(static fn (Builder $query, MountedActionArgumentsTable $livewire): Builder => $query
                    ->select('posts.*')
                    ->selectRaw('? as request_state', [$livewire->isAllowed ? 'original' : 'updated']))
                ->recordActions([
                    Action::make('parent')
                        ->schema(static fn (Post $record): array => [
                            Section::make()
                                ->model($usesRecordClosure ? static fn (): Post => $hasAlternativeRecord ? $alternativeRecord : $record : ($hasAlternativeRecord ? $alternativeRecord : $record))
                                ->schema([
                                    TextInput::make('title')
                                        ->default('Preserved')
                                        ->hidden(static fn (Post $record): bool => $record->request_state === 'updated')
                                        ->registerActions([
                                            Action::make('child')
                                                ->requiresConfirmation()
                                                ->before(static fn (MountedActionArgumentsTable $livewire) => $livewire->dispatch('schema-record-before'))
                                                ->action(static fn (Post $record, MountedActionArgumentsTable $livewire) => $livewire->dispatch('schema-record-called', state: $record->request_state)),
                                        ]),
                                ]),
                        ]),
                ]),
            during: function () use ($post, $isAllowed, $hasAlternativeRecord): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('parent')->table($post))
                    ->mountAction(TestAction::make('child')->schemaComponent('title'))
                    ->update(
                        updates: ['isAllowed' => $isAllowed, 'mountedActions.0.data.title' => 'Edited'],
                        calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
                    )->assertSuccessful()->assertHasNoErrors();

                if ($isAllowed || $hasAlternativeRecord) {
                    $component->assertDispatched('schema-record-before')
                        ->assertDispatched('schema-record-called', state: $hasAlternativeRecord ? 'alternative' : 'original')
                        ->assertSet('mountedActions.0.data.title', 'Edited');
                } else {
                    $component->assertNotDispatched('schema-record-before')
                        ->assertNotDispatched('schema-record-called');
                }
            },
        );
    })->with([false, true])->with([false, true])->with([false, true]);

    it('validates mounted modal state against the freshly resolved record', function (bool $isAllowed, string $recordConfiguration, bool $appliesDeferredFilters): void {
        $post = Post::factory()->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->deferFilters()
                ->filters([Filter::make('fresh')->query(static fn (Builder $query): Builder => $query)])
                ->modifyQueryUsing(static fn (Builder $query, MountedActionArgumentsTable $livewire): Builder => $query
                    ->select('posts.*')
                    ->selectRaw('? as request_state', [($appliesDeferredFilters ? ! ($livewire->tableFilters['fresh']['isActive'] ?? false) : $livewire->isAllowed) ? 'original' : 'updated']))
                ->recordActions([
                    Action::make('parent')
                        ->schema(static function (Post $record) use ($recordConfiguration, $appliesDeferredFilters): array {
                            $model = str_ends_with($recordConfiguration, '-closure') ? static fn (): Post => $record : $record;
                            $fields = [
                                TextInput::make('title')
                                    ->required(static fn (Post $record): bool => $record->request_state === 'updated'),
                            ];

                            return [
                                TextInput::make('preserved')->default('Original'),
                                Section::make()
                                    ->hidden(static fn (MountedActionArgumentsTable $livewire): bool => $appliesDeferredFilters ? ! ($livewire->tableFilters['fresh']['isActive'] ?? false) : $livewire->isAllowed)
                                    ->schema(str_starts_with($recordConfiguration, 'schema')
                                        ? Schema::make()->model($model)->components($fields)
                                        : [Section::make()->model($model)->schema($fields)]),
                            ];
                        })
                        ->action(static fn (array $data, MountedActionArgumentsTable $livewire) => $livewire->dispatch('validated-record-called', preserved: $data['preserved'])),
                ]),
            during: function () use ($post, $isAllowed, $appliesDeferredFilters): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('parent')->table($post))
                    ->update(
                        updates: [
                            ...($appliesDeferredFilters ? ['tableDeferredFilters.fresh.isActive' => ! $isAllowed] : ['isAllowed' => $isAllowed]),
                            'mountedActions.0.data.preserved' => 'Edited',
                        ],
                        calls: [
                            ...($appliesDeferredFilters ? [['method' => 'applyTableFilters', 'params' => [], 'path' => '']] : []),
                            ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
                        ],
                    )->assertSuccessful();

                if ($isAllowed) {
                    $component->assertHasNoFormErrors()->assertDispatched('validated-record-called', preserved: 'Edited');
                } else {
                    $component->assertHasFormErrors(['title' => 'required'])
                        ->assertNotDispatched('validated-record-called')
                        ->assertSet('mountedActions.0.data.preserved', 'Edited');
                }
            },
        );
    })->with([false, true])->with(['component', 'schema', 'component-closure', 'schema-closure'])->with([false, true]);

    it('preserves record callbacks that select an alternative from call-time arguments', function (bool $usesAlternative, bool $isGrouped): void {
        $post = Post::factory()->create();
        $alternativeRecord = Post::factory()->create();
        $alternativeRecord->setAttribute('request_state', 'alternative');

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->modifyQueryUsing(static fn (Builder $query, MountedActionArgumentsTable $livewire): Builder => $query
                    ->select('posts.*')
                    ->selectRaw('? as request_state', [$livewire->isAllowed ? 'original' : 'updated']))
                ->recordActions([
                    Action::make('parent')
                        ->requiresConfirmation()
                        ->extraModalFooterActions(static function (Post $record) use ($alternativeRecord, $isGrouped): array {
                            $child = Action::make('child')
                                ->record(static fn (array $arguments): Post => ($arguments['alternative'] ?? false) ? $alternativeRecord : $record)
                                ->requiresConfirmation()
                                ->before(static fn (Post $record, MountedActionArgumentsTable $livewire) => $livewire->dispatch('record-callback-before', state: $record->request_state))
                                ->action(static fn (Post $record, MountedActionArgumentsTable $livewire) => $livewire->dispatch('record-callback-called', state: $record->request_state));

                            return [$isGrouped
                                ? ActionGroup::make([$child])
                                    ->record(static fn (MountedActionArgumentsTable $livewire): Post => ($livewire->getMountedAction()->getArguments()['alternative'] ?? false) ? $alternativeRecord : $record)
                                    ->hidden(static fn (Post $record, MountedActionArgumentsTable $livewire): bool => ($record->request_state === 'alternative') !== ($livewire->getMountedAction()->getArguments()['alternative'] ?? false))
                                : $child];
                        }),
                ]),
            during: static fn () => livewire(MountedActionArgumentsTable::class)
                ->mountAction(TestAction::make('parent')->table($post))
                ->call('mountAction', 'child')
                ->update(
                    updates: ['isAllowed' => false],
                    calls: [['method' => 'callMountedAction', 'params' => [['alternative' => $usesAlternative]], 'path' => '']],
                )
                ->assertSuccessful()
                ->assertHasNoErrors()
                ->assertDispatched('record-callback-before', state: $usesAlternative ? 'alternative' : 'updated')
                ->assertDispatched('record-callback-called', state: $usesAlternative ? 'alternative' : 'updated'),
        );
    })->with([false, true])->with([false, true]);

    it('preserves an explicitly configured record when refreshing the table context', function (bool $isGroupedRoot): void {
        $post = Post::factory()->create();
        $childRecord = Post::factory()->create();

        Table::configureUsing(
            static function (Table $table) use ($childRecord, $isGroupedRoot): Table {
                $parent = Action::make('parent')
                    ->when($isGroupedRoot, static fn (Action $action): Action => $action->record($childRecord))
                    ->requiresConfirmation()
                    ->extraModalFooterActions([
                        Action::make('child')
                            ->when(! $isGroupedRoot, static fn (Action $action): Action => $action->record($childRecord))
                            ->requiresConfirmation()
                            ->action(static fn (Post $record, MountedActionArgumentsTable $livewire) => $livewire->dispatch('child-record-called', recordKey: $record->getKey())),
                    ]);

                return $table->recordActions([$isGroupedRoot ? ActionGroup::make([$parent]) : $parent]);
            },
            during: static fn () => livewire(MountedActionArgumentsTable::class)
                ->mountAction(TestAction::make('parent')->table($post))
                ->call('mountAction', 'child')
                ->update(
                    updates: ['isAllowed' => false],
                    calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
                )->assertDispatched('child-record-called', recordKey: $childRecord->getKey()),
        );
    })->with([false, true]);

    it('rechecks a table column before submitting its mounted action', function (bool $isAllowed): void {
        $post = Post::factory()->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table->columns([
                TextColumn::make('title')
                    ->hidden(static fn (MountedActionArgumentsTable $livewire, ?Post $record): bool => (! $livewire->isAllowed) && ($record?->is($post) ?? false))
                    ->action(Action::make('column')
                        ->requiresConfirmation()
                        ->before(static fn (MountedActionArgumentsTable $livewire) => $livewire->dispatch('before-called'))
                        ->action(static fn (MountedActionArgumentsTable $livewire) => $livewire->dispatch('action-called'))
                        ->after(static fn (MountedActionArgumentsTable $livewire) => $livewire->dispatch('after-called'))),
            ]),
            during: function () use ($post, $isAllowed): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('column')->table($post)->arguments(['preserved' => 'mounted']))
                    ->assertActionMounted(TestAction::make('column')->table($post))
                    ->update(
                        updates: ['isAllowed' => $isAllowed],
                        calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
                    )->assertHasNoErrors();

                foreach (['before-called', 'action-called', 'after-called'] as $event) {
                    $isAllowed ? $component->assertDispatched($event) : $component->assertNotDispatched($event);
                }
            },
        );
    })->with([false, true]);

    it('authorizes the final merged modal arguments before running lifecycle callbacks', function (?string $feedback, bool $isAllowed): void {
        $row = Post::factory()->create();
        $originalTarget = Post::factory()->create(['is_published' => true, 'title' => 'Original']);
        $target = Post::factory()->create(['is_published' => $isAllowed, 'title' => 'Unchanged']);
        $authorizationArguments = [];
        $callbacks = [];

        Table::configureUsing(
            function (Table $table) use ($feedback, &$authorizationArguments, &$callbacks): Table {
                $action = Action::make('updateTarget')
                    ->schema([TextInput::make('title')->default('Updated')->required()])
                    ->authorize(function (array $arguments) use (&$authorizationArguments): Response {
                        $authorizationArguments[] = $arguments;

                        return (empty($arguments['target_id']) || Post::findOrFail($arguments['target_id'])->is_published)
                            ? Response::allow()
                            : Response::deny('Target is forbidden.');
                    })
                    ->beforeFormValidated(function () use (&$callbacks): void {
                        $callbacks[] = 'beforeFormValidated';
                    })
                    ->afterFormValidated(function () use (&$callbacks): void {
                        $callbacks[] = 'afterFormValidated';
                    })
                    ->before(function () use (&$callbacks): void {
                        $callbacks[] = 'before';
                    })
                    ->action(function (array $arguments, array $data) use (&$callbacks): void {
                        $callbacks[] = 'action';
                        Post::findOrFail($arguments['target_id'])->update(['title' => $data['title']]);
                    })
                    ->after(function () use (&$callbacks): void {
                        $callbacks[] = 'after';
                    });

                if ($feedback) {
                    $action->{$feedback}();
                }

                return $table->recordActions([$action]);
            },
            during: function () use ($row, $originalTarget, $target, $isAllowed, &$authorizationArguments, &$callbacks): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('updateTarget')->table($row)->arguments([
                        'target_id' => $originalTarget->getKey(),
                        'preserved' => 'mounted',
                    ]))
                    ->assertActionMounted(TestAction::make('updateTarget')->table($row));

                $component->call('callMountedAction', ['target_id' => $target->getKey()])->assertHasNoErrors();

                expect($target->refresh()->title)->toBe($isAllowed ? 'Updated' : 'Unchanged')
                    ->and($originalTarget->refresh()->title)->toBe('Original')
                    ->and($authorizationArguments)->toContain([
                        'target_id' => $target->getKey(),
                        'preserved' => 'mounted',
                    ])
                    ->and($callbacks)->toBe($isAllowed ? ['beforeFormValidated', 'afterFormValidated', 'before', 'action', 'after'] : []);

                if (! $isAllowed) {
                    expect($component->instance()->getMountedAction()->getArguments())->toBe([
                        'target_id' => $originalTarget->getKey(),
                        'preserved' => 'mounted',
                    ]);

                    $component->call('callMountedAction')->assertHasNoErrors();

                    expect($originalTarget->refresh()->title)->toBe('Updated')
                        ->and($target->refresh()->title)->toBe('Unchanged');
                }
            },
        );
    })->with([null, 'authorizationNotification', 'authorizationTooltip'])->with([false, true]);

    it('reevaluates argument-dependent availability before submitting a modal', function (string $condition): void {
        $row = Post::factory()->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table->recordActions([
                Action::make('available')
                    ->requiresConfirmation()
                    ->{$condition}(static fn (array $arguments): bool => ($condition === 'visible') ? ($arguments['allowed'] ?? true) : ! ($arguments['allowed'] ?? true))
                    ->before(static fn (PostsTable $livewire) => $livewire->dispatch('before-called'))
                    ->action(static fn (PostsTable $livewire) => $livewire->dispatch('action-called'))
                    ->after(static fn (PostsTable $livewire) => $livewire->dispatch('after-called')),
            ]),
            during: static fn () => livewire(MountedActionArgumentsTable::class)
                ->mountAction(TestAction::make('available')->table($row)->arguments(['allowed' => true]))
                ->assertActionMounted(TestAction::make('available')->table($row))
                ->call('callMountedAction', ['allowed' => false])
                ->assertNotDispatched('before-called')
                ->assertNotDispatched('action-called')
                ->assertNotDispatched('after-called'),
        );
    })->with(['hidden', 'visible', 'disabled']);

    it('reevaluates group visibility before submitting a modal', function (bool $isNested, bool $usesLivewireState): void {
        $row = Post::factory()->create();

        Table::configureUsing(
            static function (Table $table) use ($isNested, $usesLivewireState): Table {
                $action = Action::make('grouped')
                    ->requiresConfirmation()
                    ->before(static fn (PostsTable $livewire) => $livewire->dispatch('before-called'))
                    ->action(static fn (PostsTable $livewire) => $livewire->dispatch('action-called'))
                    ->after(static fn (PostsTable $livewire) => $livewire->dispatch('after-called'));
                $group = ActionGroup::make([$action])
                    ->hidden(static fn (MountedActionArgumentsTable $livewire): bool => $usesLivewireState ? ! $livewire->isAllowed : ! ($action->getArguments()['allowed'] ?? true));

                return $table->recordActions([$isNested ? ActionGroup::make([$group]) : $group]);
            },
            during: static fn () => livewire(MountedActionArgumentsTable::class)
                ->mountAction(TestAction::make('grouped')->table($row)->arguments(['allowed' => true]))
                ->assertActionMounted(TestAction::make('grouped')->table($row))
                ->update(
                    updates: $usesLivewireState ? ['isAllowed' => false] : [],
                    calls: [['method' => 'callMountedAction', 'params' => $usesLivewireState ? [] : [['allowed' => false]], 'path' => '']],
                )
                ->assertNotDispatched('before-called')
                ->assertNotDispatched('action-called')
                ->assertNotDispatched('after-called'),
        );
    })->with([false, true])->with([false, true]);

    it('preserves explicit mounted argument updates without retaining temporary call arguments', function (string $outcome): void {
        $row = Post::factory()->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table->recordActions([
                Action::make('persist')
                    ->arguments(['configured' => 'keep'])
                    ->bootUsing(static fn (Action $action) => $action->mergeArguments(['preserved' => 'normalized']))
                    ->requiresConfirmation()
                    ->before(static function (Action $action, PostsTable $livewire) use ($outcome): void {
                        $livewire->mergeMountedActionArguments(['preserved' => 'mounted', 'confirmed' => true]);

                        if ($outcome === 'validation') {
                            throw ValidationException::withMessages(['title' => 'Invalid.']);
                        }

                        match ($outcome) {
                            'halt' => $action->halt(),
                            'cancel' => $action->cancel(),
                            default => null,
                        };
                    }),
            ]),
            during: function () use ($row, $outcome): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('persist')->table($row)->arguments(['preserved' => 'mounted']));
                $instance = $component->instance();
                $action = $instance->getMountedAction();

                if ($outcome === 'validation') {
                    expect(fn () => $instance->callMountedAction(['temporary' => true]))->toThrow(ValidationException::class);
                } else {
                    $instance->callMountedAction(['temporary' => true]);
                }

                if (in_array($outcome, ['success', 'cancel'])) {
                    expect($instance->mountedActions)->toBe([])
                        ->and($action->getArguments())->toBe(['configured' => 'keep', 'preserved' => 'normalized']);
                } else {
                    expect($instance->mountedActions[0]['arguments'])->toBe(['preserved' => 'mounted', 'confirmed' => true])
                        ->and($action->getArguments())->toBe(['configured' => 'keep', 'preserved' => 'mounted', 'confirmed' => true]);
                }
            },
        );
    })->with(['halt', 'validation', 'success', 'cancel']);

    it('restores modal arguments and availability after submission exits', function (string $outcome): void {
        $row = Post::factory()->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table->recordActions([
                Action::make('restore')
                    ->arguments(['configured' => 'keep'])
                    ->bootUsing(static fn (Action $action) => $action->mergeArguments(['preserved' => 'normalized']))
                    ->schema([TextInput::make('title')->required()])
                    ->authorize(static function (array $arguments): bool {
                        if (($arguments['outcome'] ?? null) === 'authorizationException') {
                            throw new RuntimeException('Authorization failed.');
                        }

                        return ($arguments['outcome'] ?? null) !== 'denied';
                    })
                    ->disabled(static fn (array $arguments): bool => ($arguments['outcome'] ?? null) === 'disabled')
                    ->action(static function (Action $action, array $arguments, PostsTable $livewire): void {
                        match ($arguments['outcome']) {
                            'halt' => $action->halt(),
                            'cancel' => $action->cancel(),
                            'exception' => throw new RuntimeException('Action failed.'),
                            'redirect' => $livewire->redirect('/finished'),
                            default => null,
                        };
                    }),
            ]),
            during: function () use ($row, $outcome): void {
                $component = livewire(MountedActionArgumentsTable::class)
                    ->mountAction(TestAction::make('restore')->table($row)->arguments(['preserved' => 'mounted']))
                    ->fillForm(['title' => ($outcome === 'validation') ? null : 'Updated']);
                $instance = $component->instance();
                $action = $instance->getMountedAction();

                expect($action->getArguments())->toBe(['configured' => 'keep', 'preserved' => 'normalized']);

                if ($outcome === 'validation') {
                    expect(fn () => $instance->callMountedAction(['outcome' => $outcome]))
                        ->toThrow(ValidationException::class);
                } elseif (in_array($outcome, ['exception', 'authorizationException'], true)) {
                    expect(fn () => $instance->callMountedAction(['outcome' => $outcome]))
                        ->toThrow(RuntimeException::class, $outcome === 'authorizationException' ? 'Authorization failed.' : 'Action failed.');
                } else {
                    $instance->callMountedAction(['outcome' => $outcome]);
                }

                expect($action->getArguments())->toBe(['configured' => 'keep', 'preserved' => 'normalized'])
                    ->and($action->isAuthorized())->toBeTrue()
                    ->and($action->isDisabled())->toBeFalse();
            },
        );
    })->with(['denied', 'disabled', 'halt', 'cancel', 'validation', 'exception', 'authorizationException', 'success', 'redirect']);

    it('can call an action with arguments', function (): void {
        livewire(PostsTable::class)
            ->callAction(TestAction::make('arguments')->table()->arguments([
                'payload' => $payload = Str::random(),
            ]))
            ->assertDispatched('arguments-called', arguments: [
                'payload' => $payload,
            ]);

        livewire(PostsTable::class)
            ->callTableAction('arguments', arguments: [
                'payload' => $payload = Str::random(),
            ])
            ->assertDispatched('arguments-called', arguments: [
                'payload' => $payload,
            ]);
    });

    it('can call an action and halt', function (): void {
        livewire(PostsTable::class)
            ->callAction(TestAction::make('halt')->table())
            ->assertDispatched('halt-called')
            ->assertActionHalted(TestAction::make('halt')->table());

        livewire(PostsTable::class)
            ->callTableAction('halt')
            ->assertDispatched('halt-called')
            ->assertActionHalted(TestAction::make('halt')->table());
    });
});

describe('visibility and properties', function (): void {
    it('can hide an action', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->assertActionVisible(TestAction::make('visible')->table())
            ->assertActionHidden(TestAction::make('hidden')->table())
            ->assertActionExists(TestAction::make('visible')->table(), fn (Action $action): bool => $action->isVisible())
            ->assertActionExists(TestAction::make('hidden')->table(), fn (Action $action): bool => $action->isHidden())
            ->assertActionDoesNotExist(TestAction::make('visible')->table(), fn (Action $action): bool => $action->isHidden())
            ->assertActionDoesNotExist(TestAction::make('hidden')->table(), fn (Action $action): bool => $action->isVisible());

        livewire(PostsTable::class)
            ->assertActionVisible(TestAction::make('visible')->table())
            ->assertActionHidden(TestAction::make('hidden')->table())
            ->assertActionVisible(TestAction::make('groupedWithVisibleGroupCondition')->table($post))
            ->assertActionHidden(TestAction::make('groupedWithHiddenGroupCondition')->table($post))
            ->assertActionExists(TestAction::make('visible')->table(), fn (Action $action): bool => $action->isVisible())
            ->assertActionExists(TestAction::make('hidden')->table(), fn (Action $action): bool => $action->isHidden())
            ->assertActionDoesNotExist(TestAction::make('visible')->table(), fn (Action $action): bool => $action->isHidden())
            ->assertActionDoesNotExist(TestAction::make('hidden')->table(), fn (Action $action): bool => $action->isVisible())
            ->assertActionExists(TestAction::make('groupedWithVisibleGroupCondition')->table($post), fn (Action $action): bool => $action->isVisible())
            ->assertActionExists(TestAction::make('groupedWithHiddenGroupCondition')->table($post), fn (Action $action): bool => $action->isHidden())
            ->assertActionDoesNotExist(TestAction::make('groupedWithVisibleGroupCondition')->table($post), fn (Action $action): bool => $action->isHidden())
            ->assertActionDoesNotExist(TestAction::make('groupedWithHiddenGroupCondition')->table($post), fn (Action $action): bool => $action->isVisible());
    });

    it('can disable an action', function (): void {
        livewire(PostsTable::class)
            ->assertActionEnabled(TestAction::make('enabled')->table())
            ->assertActionDisabled(TestAction::make('disabled')->table());

        livewire(PostsTable::class)
            ->assertActionEnabled(TestAction::make('enabled')->table())
            ->assertActionDisabled(TestAction::make('disabled')->table());
    });

    it('can have an icon', function (): void {
        livewire(PostsTable::class)
            ->assertActionHasIcon(TestAction::make('hasIcon')->table(), Heroicon::PencilSquare)
            ->assertActionDoesNotHaveIcon(TestAction::make('hasIcon')->table(), Heroicon::Trash);

        livewire(PostsTable::class)
            ->assertActionHasIcon(TestAction::make('hasIcon')->table(), Heroicon::PencilSquare)
            ->assertActionDoesNotHaveIcon(TestAction::make('hasIcon')->table(), Heroicon::Trash);
    });

    it('can have a label', function (): void {
        livewire(PostsTable::class)
            ->assertActionHasLabel(TestAction::make('hasLabel')->table(), 'My Action')
            ->assertActionDoesNotHaveLabel(TestAction::make('hasLabel')->table(), 'My Other Action');

        livewire(PostsTable::class)
            ->assertActionHasLabel(TestAction::make('hasLabel')->table(), 'My Action')
            ->assertActionDoesNotHaveLabel(TestAction::make('hasLabel')->table(), 'My Other Action');
    });

    it('can have a color', function (): void {
        livewire(PostsTable::class)
            ->assertActionHasColor(TestAction::make('hasColor')->table(), 'primary')
            ->assertActionDoesNotHaveColor(TestAction::make('hasColor')->table(), 'gray');

        livewire(PostsTable::class)
            ->assertActionHasColor(TestAction::make('hasColor')->table(), 'primary')
            ->assertActionDoesNotHaveColor(TestAction::make('hasColor')->table(), 'gray');
    });

    it('can have a URL', function (): void {
        livewire(PostsTable::class)
            ->assertActionHasUrl(TestAction::make('url')->table(), 'https://filamentphp.com')
            ->assertActionDoesNotHaveUrl(TestAction::make('url')->table(), 'https://google.com');

        livewire(PostsTable::class)
            ->assertActionHasUrl(TestAction::make('url')->table(), 'https://filamentphp.com')
            ->assertActionDoesNotHaveUrl(TestAction::make('url')->table(), 'https://google.com');
    });

    it('can open a URL in a new tab', function (): void {
        livewire(PostsTable::class)
            ->assertActionShouldOpenUrlInNewTab(TestAction::make('urlInNewTab')->table())
            ->assertActionShouldNotOpenUrlInNewTab(TestAction::make('urlNotInNewTab')->table());

        livewire(PostsTable::class)
            ->assertActionShouldOpenUrlInNewTab(TestAction::make('urlInNewTab')->table())
            ->assertActionShouldNotOpenUrlInNewTab(TestAction::make('urlNotInNewTab')->table());
    });

    it('can state whether a table action exists', function (): void {
        livewire(PostsTable::class)
            ->assertActionExists(TestAction::make('exists')->table())
            ->assertActionDoesNotExist(TestAction::make('doesNotExist')->table());

        livewire(PostsTable::class)
            ->assertActionExists(TestAction::make('exists')->table())
            ->assertActionDoesNotExist(TestAction::make('doesNotExist')->table());
    });

    it('can state whether table actions exist in order', function (): void {
        livewire(PostsTable::class)
            ->assertTableRecordActionsExistInOrder(['edit', 'delete'])
            ->assertTableHeaderActionsExistInOrder(['exists', 'existsInOrder'])
            ->assertTableEmptyStateActionsExistInOrder(['emptyExists', 'emptyExistsInOrder']);
    });

    it('can state whether a table action exists with a given configuration', function (): void {
        livewire(PostsTable::class)
            ->assertActionExists(TestAction::make('attachMultiple')->table(), fn (AttachAction $action) => $action->isMultiple())
            ->assertActionDoesNotExist(TestAction::make(AttachAction::class)->table(), fn (AttachAction $action) => $action->isMultiple());

        livewire(PostsTable::class)
            ->assertActionExists(TestAction::make('attachMultiple')->table(), fn (AttachAction $action) => $action->isMultiple())
            ->assertActionDoesNotExist(TestAction::make(AttachAction::class)->table(), fn (AttachAction $action) => $action->isMultiple());
    });
});

describe('replication', function (): void {
    it('can replicate a record', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->assertActionExists(TestAction::make('replicate')->table())
            ->callTableAction('replicate', $post)
            ->callMountedTableAction()
            ->assertHasNoFormErrors();

        assertDatabaseHas('posts', [
            'title' => $post->title . ' (Copy)',
        ]);
    });
});

describe('extra modal footer actions', function (): void {
    it('can call an action registered alongside a group in `extraModalFooterActions()`', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('withGroupedExtraActions')->table($post),
                TestAction::make('simpleExtra'),
            ])
            ->assertDispatched('simple-extra-called', recordKey: $post->getKey());
    });

    it('can call an action with data registered in a group in `extraModalFooterActions()`', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('withGroupedExtraActions')->table($post),
                TestAction::make('option3'),
            ], [
                'value' => $value = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('option3-called', value: $value, recordKey: $post->getKey());
    });

    it('can mount an action that has a group in `extraModalFooterActions()`', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->mountTableAction('withGroupedExtraActions', $post)
            ->assertActionMounted(TestAction::make('withGroupedExtraActions')->table((string) $post->getKey()));
    });

    it('can call multiple actions registered in a group in `extraModalFooterActions()`', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('withGroupedExtraActions')->table($post),
                TestAction::make('option1'),
            ])
            ->assertDispatched('option1-called', recordKey: $post->getKey());

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('withGroupedExtraActions')->table($post),
                TestAction::make('option2'),
            ])
            ->assertDispatched('option2-called', recordKey: $post->getKey());
    });

    it('can submit parent action after calling an action registered in a group in `extraModalFooterActions()`', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callAction([
                TestAction::make('withGroupedExtraActions')->table($post),
                TestAction::make('option1'),
            ])
            ->assertDispatched('option1-called', recordKey: $post->getKey())
            ->fillForm([
                'content' => $content = Str::random(),
            ])
            ->callMountedTableAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('grouped-extra-actions-called', content: $content, recordKey: $post->getKey());
    });
});

describe('record actions column visibility', function (): void {
    it('renders the record actions column when a record has a visible record action', function (): void {
        $posts = Post::factory()->count(3)->create();

        livewire(PostsTableWithToggleableRecordActions::class, ['hasVisibleRecordActions' => true])
            ->assertActionVisible(TestAction::make('test')->table($posts->first()))
            ->assertSeeHtml('fi-ta-actions-header-cell');
    });

    it('does not render the record actions column when no record has a visible record action', function (): void {
        $posts = Post::factory()->count(3)->create();

        livewire(PostsTableWithToggleableRecordActions::class, ['hasVisibleRecordActions' => false])
            ->assertActionHidden(TestAction::make('test')->table($posts->first()))
            ->assertDontSeeHtml('fi-ta-actions-header-cell');
    });

    it('avoids redundant grouped authorization when resolving resource record URLs', function (bool $hasColumnsLayout): void {
        $posts = Post::factory()->count(5)->create();

        PostsTableWithGroupedRecordActions::$authorizationChecks = [];

        livewire(PostsTableWithGroupedRecordActions::class, ['hasColumnsLayout' => $hasColumnsLayout])
            ->assertSuccessful();

        // Each record is authorized for its row URL and its rendered action group.
        // Resolving an unused record action must not add further checks.
        $expected = $posts->mapWithKeys(fn (Post $post): array => [$post->getKey() => 2])->all();

        expect(PostsTableWithGroupedRecordActions::$authorizationChecks['edit'])->toEqual($expected);
    })->with([false, true]);

    it('does not reuse a modal row record for grouped actions on a linked row', function (bool $hasColumnsLayout): void {
        $modalRecord = Post::factory()->create(['is_published' => true]);
        $linkedRecord = Post::factory()->create(['is_published' => false]);
        $table = livewire(PostsTableWithGroupedRecordActions::class, ['hasColumnsLayout' => $hasColumnsLayout])
            ->instance()
            ->getTable();

        $table->recordUrl(static fn (Post $record): ?string => $record->is_published ? null : '/posts/' . $record->getKey());

        foreach ($table->getFlatRecordActions() as $action) {
            $action->url(null)->authorize(static fn (Post $record): bool => $record->is_published);
        }

        expect($table->getRecordAction($modalRecord))->toBe('edit')
            ->and($table->getRecordUrl($linkedRecord))->toBe('/posts/' . $linkedRecord->getKey())
            ->and($table->getRecordActions()[0]->getClone()->record($linkedRecord)->isHidden())->toBeTrue();
    })->with([false, true]);

    it('hides an action group after calling an action that hides every action in it', function (): void {
        PostsTableWithGroupedRecordActions::$isPublished = false;

        livewire(PostsTableWithGroupedRecordActions::class)
            ->assertSee('Draft')
            ->callAction(TestAction::make('discard')->table())
            ->assertDontSee('Draft');
    });

    it('does not render the record actions column when every record in a large result set has no visible record action', function (): void {
        // Guards the full-scan branch: the column visibility check must walk every
        // record without accumulating their cloned actions in memory.
        Post::factory()->count(100)->create();

        livewire(PostsTableWithToggleableRecordActions::class, ['hasVisibleRecordActions' => false])
            ->assertDontSeeHtml('fi-ta-actions-header-cell');
    });

    it('renders the record actions column when only a later record has a visible record action', function (): void {
        // Guards the prefix-scan branch: the check must walk past the leading records
        // whose actions are hidden until it finds the one visible action.
        $posts = Post::factory()->count(5)->create();

        livewire(PostsTableWithToggleableRecordActions::class, [
            'hasVisibleRecordActions' => true,
            'visibleRecordActionForKey' => $posts->last()->getKey(),
        ])
            ->assertActionHidden(TestAction::make('test')->table($posts->first()))
            ->assertActionVisible(TestAction::make('test')->table($posts->last()))
            ->assertSeeHtml('fi-ta-actions-header-cell');
    });
});

class MountedActionArgumentsTable extends PostsTable
{
    public bool $isAllowed = true;

    public function table(Table $table): Table
    {
        return $table->query(Post::query());
    }
}
