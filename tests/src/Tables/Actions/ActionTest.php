<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\AttachAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DetachAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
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

    it('reevaluates argument-dependent group visibility before submitting a modal', function (bool $isNested): void {
        $row = Post::factory()->create();

        Table::configureUsing(
            static function (Table $table) use ($isNested): Table {
                $action = Action::make('grouped')
                    ->requiresConfirmation()
                    ->before(static fn (PostsTable $livewire) => $livewire->dispatch('before-called'))
                    ->action(static fn (PostsTable $livewire) => $livewire->dispatch('action-called'))
                    ->after(static fn (PostsTable $livewire) => $livewire->dispatch('after-called'));
                $group = ActionGroup::make([$action])
                    ->hidden(static fn (): bool => ! ($action->getArguments()['allowed'] ?? true));

                return $table->recordActions([$isNested ? ActionGroup::make([$group]) : $group]);
            },
            during: static fn () => livewire(MountedActionArgumentsTable::class)
                ->mountAction(TestAction::make('grouped')->table($row)->arguments(['allowed' => true]))
                ->assertActionMounted(TestAction::make('grouped')->table($row))
                ->call('callMountedAction', ['allowed' => false])
                ->assertNotDispatched('before-called')
                ->assertNotDispatched('action-called')
                ->assertNotDispatched('after-called'),
        );
    })->with([false, true]);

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

                if (in_array($outcome, ['exception', 'authorizationException', 'validation'])) {
                    expect(fn () => $instance->callMountedAction(['outcome' => $outcome]))
                        ->toThrow(($outcome === 'validation') ? ValidationException::class : RuntimeException::class);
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
    public function table(Table $table): Table
    {
        return $table->query(Post::query());
    }
}
