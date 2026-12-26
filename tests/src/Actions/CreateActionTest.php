<?php

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\PostMetadata;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Resources\Posts\Pages\EditPost;
use Filament\Tests\Fixtures\Resources\Posts\Pages\ViewPost;
use Filament\Tests\Fixtures\Resources\Posts\Pages\ViewPostWithCreateInInfolist;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\EditTicket;
use Filament\Tests\Fixtures\Resources\Tickets\RelationManagers\DepartmentsRelationManager;
use Filament\Tests\Fixtures\Resources\Tickets\RelationManagers\DepartmentsRelationManagerWithPreservation;
use Filament\Tests\Fixtures\Resources\Users\Pages\EditUser;
use Filament\Tests\Fixtures\Resources\Users\RelationManagers\PostsWithCreateAndMetadataRelationManager;
use Filament\Tests\Fixtures\Resources\Users\RelationManagers\PostsWithCreateAndPreserveRepeaterRelationManager;
use Filament\Tests\Fixtures\Resources\Users\RelationManagers\PostsWithCreateAndPreserveRepeaterWithDefaultRelationManager;
use Filament\Tests\Panels\Resources\TestCase;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;
use function Pest\Laravel\assertDatabaseHas;

uses(TestCase::class);

describe('creating records', function (): void {
    it('can render `CreateAction`', function (): void {
        $ticket = Ticket::factory()->create();

        livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->assertActionExists(TestAction::make(CreateAction::class)->table());
    });

    it('can mount `CreateAction` modal', function (): void {
        $ticket = Ticket::factory()->create();

        livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->mountAction(TestAction::make(CreateAction::class)->table())
            ->assertActionMounted(TestAction::make(CreateAction::class)->table());
    });

    it('can fill form data in `CreateAction`', function (): void {
        $ticket = Ticket::factory()->create();

        livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->mountAction(TestAction::make(CreateAction::class)->table())
            ->fillForm([
                'name' => 'Test Department',
            ])
            ->assertSchemaStateSet([
                'name' => 'Test Department',
            ]);
    });

    it('can create a record using `CreateAction`', function (): void {
        $ticket = Ticket::factory()->create();

        livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->callAction(TestAction::make(CreateAction::class)->table(), [
                'name' => $name = Str::random(),
            ])
            ->assertHasNoFormErrors();

        assertDatabaseHas(Department::class, ['name' => $name]);
    });

    it('can show success notification after creating a record', function (): void {
        $ticket = Ticket::factory()->create();

        livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->callAction(TestAction::make(CreateAction::class)->table(), [
                'name' => Str::random(),
            ])
            ->assertNotified();
    });

    it('attaches created record to relationship', function (): void {
        $ticket = Ticket::factory()->create();

        livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->callAction(TestAction::make(CreateAction::class)->table(), [
                'name' => $name = Str::random(),
            ]);

        $ticket->refresh();

        expect($ticket->departments)->toHaveCount(1);
        expect($ticket->departments->first()->name)->toBe($name);
    });

    it('can validate form data in `CreateAction`', function (): void {
        $ticket = Ticket::factory()->create();

        livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->callAction(TestAction::make(CreateAction::class)->table(), [
                'name' => null,
            ])
            ->assertHasFormErrors(['name' => ['required']]);
    });

    it('shows validation errors thrown after a `CreateAction` record is created in a rolled back transaction', function (): void {
        livewire(EditPostWithRolledBackCreateAction::class, ['record' => Post::factory()->create()->getKey()])
            ->callAction('createPost', [
                'title' => $title = Str::random(),
            ])
            ->assertHasFormErrors(['title' => 'Rejected.']);

        expect(Post::query()->where('title', $title)->exists())->toBeFalse();
    });

    it('can cancel `CreateAction` without creating record', function (): void {
        $ticket = Ticket::factory()->create();
        $initialCount = Department::count();

        livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->mountAction(TestAction::make(CreateAction::class)->table())
            ->fillForm([
                'name' => Str::random(),
            ])
            ->unmountAction()
            ->assertActionNotMounted();

        expect(Department::count())->toBe($initialCount);
    });

    it('does not mount a header `CreateAction` with a table record', function (): void {
        $user = User::factory()->create();
        $post = Post::factory()->for($user, 'author')->create();

        livewire(PostsWithCreateAndMetadataRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
            ->mountAction(TestAction::make(CreateAction::class)->table($post))
            ->assertActionNotMounted();
    });

    it('does not save relationships to a table record denied `update()` when using `CreateAction`', function (): void {
        Gate::policy(Post::class, CreateActionPostPolicy::class);

        $user = User::factory()->create();
        $post = Post::factory()->for($user, 'author')->create();
        $metadata = PostMetadata::factory()->for($post)->create(['seo_title' => 'original']);

        expect(Gate::allows('create', Post::class))->toBeTrue();
        expect(Gate::allows('update', $post))->toBeFalse();

        livewire(PostsWithCreateAndMetadataRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
            ->mountAction(TestAction::make(EditAction::class)->table($post))
            ->assertActionNotMounted();

        livewire(PostsWithCreateAndMetadataRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
            ->callAction(TestAction::make('createFromRecord')->table($post), [
                'title' => $title = Str::random(),
                'rating' => 5,
                'metadata' => ['seo_title' => $seoTitle = Str::random()],
            ])
            ->assertHasNoFormErrors();

        expect($metadata->refresh()->seo_title)->toBe('original');
        expect(Post::query()->where('title', $title)->first()?->metadata?->seo_title)->toBe($seoTitle);
    });

    it('does not save relationships to the page record when using `CreateAction`', function (): void {
        $post = Post::factory()->create();
        $metadata = PostMetadata::factory()->for($post)->create(['seo_title' => 'original']);

        livewire(ViewPost::class, ['record' => $post->getKey()])
            ->callAction('createWithMetadata', [
                'title' => $title = Str::random(),
                'rating' => 5,
                'metadata' => ['seo_title' => $seoTitle = Str::random()],
            ])
            ->assertHasNoFormErrors();

        expect($metadata->refresh()->seo_title)->toBe('original');
        expect(Post::query()->where('title', $title)->first()?->metadata?->seo_title)->toBe($seoTitle);
    });

    it('does not save relationships to a schema component record when using `CreateAction`', function (): void {
        $post = Post::factory()->create();
        $metadata = PostMetadata::factory()->for($post)->create(['seo_title' => 'original']);

        livewire(ViewPostWithCreateInInfolist::class, ['record' => $post->getKey()])
            ->callAction(TestAction::make('createFromInfolist')->schemaComponent('postSection', 'infolist'), [
                'title' => $title = Str::random(),
                'rating' => 5,
                'metadata' => ['seo_title' => $seoTitle = Str::random()],
            ])
            ->assertHasNoFormErrors();

        expect($metadata->refresh()->seo_title)->toBe('original');
        expect(Post::query()->where('title', $title)->first()?->metadata?->seo_title)->toBe($seoTitle);
    });
});

describe('create another', function (): void {
    it('can create another record using `CreateAction`', function (): void {
        $ticket = Ticket::factory()->create();

        livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->mountAction(TestAction::make(CreateAction::class)->table(), ['another' => true])
            ->fillForm([
                'name' => $firstName = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        assertDatabaseHas(Department::class, ['name' => $firstName]);
    });

    it('dispatches `reset-schema-component-state` after `create another` so `autofocus()` fields refocus', function (): void {
        $ticket = Ticket::factory()->create();

        $component = livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->mountAction(TestAction::make(CreateAction::class)->table(), ['another' => true])
            ->fillForm([
                'name' => Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $component->assertDispatched('reset-schema-component-state', livewireId: $component->instance()->getId());
    });

    it('can create another record and preserve data using `CreateAction`', function (): void {
        $ticket = Ticket::factory()->create();

        livewire(DepartmentsRelationManagerWithPreservation::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->mountAction(TestAction::make(CreateAction::class)->table(), ['another' => true])
            ->fillForm([
                'name' => $firstName = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertSchemaStateSet([
                'name' => $firstName,
            ])
            ->fillForm([
                'name' => $secondName = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        assertDatabaseHas(Department::class, ['name' => $firstName]);
        assertDatabaseHas(Department::class, ['name' => $secondName]);
    });

    it('can create another record and preserve repeater data using `CreateAction`', function (): void {
        $undoRepeaterFake = Repeater::fake();

        $user = User::factory()->create();

        $repeaterItems = [
            ['name' => 'First Item', 'email' => 'first@example.com'],
            ['name' => 'Second Item', 'email' => 'second@example.com'],
        ];

        livewire(PostsWithCreateAndPreserveRepeaterRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
            ->mountAction(TestAction::make(CreateAction::class)->table(), ['another' => true])
            ->fillForm([
                'title' => $firstTitle = Str::random(),
                'rating' => 5,
                'json_array_of_objects' => $repeaterItems,
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->fillForm([
                'title' => $secondTitle = Str::random(),
                'rating' => 3,
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $record = Post::query()->where('title', $firstTitle)->first();

        expect($record)->not->toBeNull();
        expect($record->json_array_of_objects)->toBe($repeaterItems);

        $record2 = Post::query()->where('title', $secondTitle)->first();

        expect($record2)->not->toBeNull();
        expect($record2->json_array_of_objects)->toBe($repeaterItems);

        $undoRepeaterFake();
    });

    it('can create another record and preserve repeater data with `default()` values using `CreateAction`', function (): void {
        $undoRepeaterFake = Repeater::fake();

        $user = User::factory()->create();

        $repeaterItems = [
            ['name' => 'Custom A', 'email' => 'a@example.com'],
            ['name' => 'Custom B', 'email' => 'b@example.com'],
            ['name' => 'Custom C', 'email' => 'c@example.com'],
        ];

        livewire(PostsWithCreateAndPreserveRepeaterWithDefaultRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
            ->mountAction(TestAction::make(CreateAction::class)->table(), ['another' => true])
            ->fillForm([
                'title' => $firstTitle = Str::random(),
                'rating' => 5,
                'json_array_of_objects' => $repeaterItems,
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->fillForm([
                'title' => $secondTitle = Str::random(),
                'rating' => 3,
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $record = Post::query()->where('title', $firstTitle)->first();

        expect($record)->not->toBeNull();
        expect($record->json_array_of_objects)->toBe($repeaterItems);

        $record2 = Post::query()->where('title', $secondTitle)->first();

        expect($record2)->not->toBeNull();
        expect($record2->json_array_of_objects)->toBe($repeaterItems);

        $undoRepeaterFake();
    });
});

it('can disable `createAnother()` via `disableCreateAnother()`', function (): void {
    $action = CreateAction::make();

    expect($action->canCreateAnother())->toBeTrue();

    $action->disableCreateAnother();

    expect($action->canCreateAnother())->toBeFalse();
});

it('can set `forceRenderAfterCreateAnother()`', function (): void {
    $action = CreateAction::make();

    expect($action->shouldForceRenderAfterCreateAnother())->toBeFalse();

    $action->forceRenderAfterCreateAnother();

    expect($action->shouldForceRenderAfterCreateAnother())->toBeTrue();
});

it('has `create` as default name', function (): void {
    expect(CreateAction::getDefaultName())->toBe('create');
});

it('can enable and disable `createAnother()` directly', function (): void {
    $action = CreateAction::make();

    expect($action->canCreateAnother())->toBeTrue();

    $action->createAnother(false);

    expect($action->canCreateAnother())->toBeFalse();

    $action->createAnother(true);

    expect($action->canCreateAnother())->toBeTrue();
});

it('can set `createAnother()` with a `Closure`', function (): void {
    $action = CreateAction::make()
        ->createAnother(static fn (): bool => false);

    expect($action->canCreateAnother())->toBeFalse();
});

it('can set `forceRenderAfterCreateAnother()` with a `Closure`', function (): void {
    $action = CreateAction::make()
        ->forceRenderAfterCreateAnother(static fn (): bool => true);

    expect($action->shouldForceRenderAfterCreateAnother())->toBeTrue();
});

it('returns `true` from `shouldClearRecordAfter()`', function (): void {
    $action = CreateAction::make();

    expect($action->shouldClearRecordAfter())->toBeTrue();
});

it('can modify the create another action via `createAnotherAction()`', function (): void {
    $action = CreateAction::make()
        ->createAnotherAction(static fn ($action) => $action->label('Save & New'));

    $createAnotherAction = $action->getCreateAnotherAction();

    expect($createAnotherAction->getLabel())->toBe('Save & New');
});

it('returns a create another action with default label from `getCreateAnotherAction()`', function (): void {
    $action = CreateAction::make();

    $createAnotherAction = $action->getCreateAnotherAction();

    expect($createAnotherAction)->toBeInstanceOf(Action::class);
    expect($createAnotherAction->getLabel())->toBeString();
    expect($createAnotherAction->getLabel())->not->toBeEmpty();
});

it('can set `preserveFormDataWhenCreatingAnother()` with an array', function (): void {
    $action = CreateAction::make()
        ->preserveFormDataWhenCreatingAnother(['title', 'category']);

    expect($action)->toBeInstanceOf(CreateAction::class);
});

it('can set `preserveFormDataWhenCreatingAnother()` with a `Closure`', function (): void {
    $action = CreateAction::make()
        ->preserveFormDataWhenCreatingAnother(static fn (): array => ['title']);

    expect($action)->toBeInstanceOf(CreateAction::class);
});

it('can clear `preserveFormDataWhenCreatingAnother()` with `null`', function (): void {
    $action = CreateAction::make()
        ->preserveFormDataWhenCreatingAnother(['title'])
        ->preserveFormDataWhenCreatingAnother(null);

    expect($action)->toBeInstanceOf(CreateAction::class);
});

it('can set `relationship()` callback', function (): void {
    $action = CreateAction::make()
        ->relationship(static fn () => null);

    expect($action->getRelationship())->toBeNull();
});

it('returns `null` from `getRelationship()` by default', function (): void {
    $action = CreateAction::make();

    expect($action->getRelationship())->toBeNull();
});

it("only inherits a table relationship for records of the relationship's model", function (): void {
    $table = livewire(DepartmentsRelationManager::class, ['ownerRecord' => Ticket::factory()->create(), 'pageClass' => EditTicket::class])
        ->instance()
        ->getTable();

    expect(CreateAction::make()->table($table)->getRelationship())->toBeInstanceOf(BelongsToMany::class)
        ->and(CreateAction::make()->model(Department::class)->table($table)->getRelationship())->toBeInstanceOf(BelongsToMany::class)
        ->and(CreateAction::make()->model(Post::class)->table($table)->getRelationship())->toBeNull();
});

it('can set `disableCreateAnother()` with a `Closure`', function (): void {
    $action = CreateAction::make()
        ->disableCreateAnother(static fn (): bool => true);

    expect($action->canCreateAnother())->toBeFalse();
});

class CreateActionPostPolicy
{
    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Post $post): bool
    {
        return false;
    }
}

class EditPostWithRolledBackCreateAction extends EditPost
{
    /**
     * @return array<CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make('createPost')
                ->modal()
                ->schema([
                    TextInput::make('title'),
                ])
                ->databaseTransaction()
                ->after(function (Post $record): never {
                    $record->update(['title2' => 'Updated after creation']);

                    throw ValidationException::withMessages(['mountedActions.0.data.title' => 'Rejected.']);
                }),
        ];
    }
}
