<?php

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Events\RecordSaved;
use Filament\Resources\Events\RecordUpdated;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\PostMetadata;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\TicketMessage;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Policies\TicketPolicy;
use Filament\Tests\Fixtures\Resources\Posts\Pages\EditPost;
use Filament\Tests\Fixtures\Resources\Posts\PostResource;
use Filament\Tests\Fixtures\Resources\TicketMessages\TicketMessageResource;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\EditTicket;
use Filament\Tests\Fixtures\Resources\Tickets\TicketResource;
use Filament\Tests\Fixtures\Resources\Users\Pages\EditUser;
use Filament\Tests\Panels\Resources\TestCase;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;
use function Pest\Laravel\assertSoftDeleted;

uses(TestCase::class);

it('can render page', function (): void {
    $this->get(PostResource::getUrl('edit', [
        'record' => Post::factory()->create(),
    ]))->assertSuccessful();
});

it('can retrieve data', function (): void {
    $post = Post::factory()->create();

    livewire(EditPost::class, [
        'record' => $post->getKey(),
    ])
        ->assertSchemaStateSet([
            'author_id' => $post->author->getKey(),
            'content' => $post->content,
            'tags' => $post->tags,
            'title' => $post->title,
            'rating' => $post->rating,
        ]);
});

it('can save', function (): void {
    Event::fake([
        RecordUpdated::class,
        RecordSaved::class,
    ]);

    $post = Post::factory()->create();
    $newData = Post::factory()->make();

    livewire(EditPost::class, [
        'record' => $post->getKey(),
    ])
        ->fillForm([
            'author_id' => $newData->author->getKey(),
            'content' => $newData->content,
            'tags' => $newData->tags,
            'title' => $newData->title,
            'rating' => $newData->rating,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($post->refresh())
        ->author->toBeSameModel($newData->author)
        ->content->toBe($newData->content)
        ->tags->toBe($newData->tags)
        ->title->toBe($newData->title);

    Event::assertDispatched(RecordUpdated::class);
    Event::assertDispatched(RecordSaved::class);
});

it('can validate input', function (): void {
    $post = Post::factory()->create();

    livewire(EditPost::class, [
        'record' => $post->getKey(),
    ])
        ->fillForm([
            'title' => null,
        ])
        ->call('save')
        ->assertHasFormErrors(['title' => 'required']);
});

it('does not keep attributes on the record that were not saved', function (string $pageClass, ?Closure $rejectUpdate): void {
    $post = Post::factory()->create(['title' => 'Original title']);

    if ($rejectUpdate instanceof Closure) {
        Post::updating($rejectUpdate);
    }

    $page = livewire($pageClass, [
        'record' => $post->getKey(),
    ])
        ->fillForm([
            'title' => 'Rejected title',
        ])
        ->call('save');

    expect($page->instance()->getRecord())
        ->title->toBe('Original title')
        ->isDirty()->toBeFalse()
        ->and($post->refresh()->title)->toBe('Original title');
})->with([
    'model event throws a validation exception' => [EditPost::class, static fn (): never => throw ValidationException::withMessages(['data.title' => 'Rejected.'])],
    'model event cancels the update' => [EditPost::class, static fn (): bool => false],
    'hook rolls back the database transaction' => [EditPostWithRolledBackSave::class, null],
    'app rolls back its own database transaction' => [EditPostWithOwnRolledBackTransaction::class, null],
]);

it('keeps attributes that are not columns when discarding attributes that were not saved', function (): void {
    $post = Post::factory()->create(['title' => 'Original title']);

    Post::updating(static fn (): bool => false);

    $page = livewire(EditPostWithComputedAttribute::class, [
        'record' => $post->getKey(),
    ])
        ->fillForm([
            'title' => 'Rejected title',
        ])
        ->call('save');

    expect($page->instance()->getRecord())
        ->title->toBe('Original title')
        ->computed_attribute->toBe('Computed value');
});

it('does not reload the record when a save or action is stopped before anything is written', function (Closure $call): void {
    $post = Post::factory()->create();
    $page = livewire(EditPostWithHaltingAction::class, ['record' => $post->getKey()])->instance();

    DB::connection()->forgetRecordModificationState();

    $retrievedCount = 0;
    Post::retrieved(function () use (&$retrievedCount): void {
        $retrievedCount++;
    });

    $call($page);

    expect($retrievedCount)->toBe(0);
})->with([
    'invalid form data' => static function (EditPost $page): void {
        $page->data['title'] = null;

        expect(fn () => $page->save())->toThrow(ValidationException::class);
    },
    'halted in `action()`' => static function (EditPost $page): void {
        $page->mountAction('halt');
        $page->callMountedAction();
    },
]);

it('uses stored attributes for actions called after `save()` is rejected in the same request', function (): void {
    Gate::policy(Post::class, PostPolicyWithAuthorOnlyDeletion::class);

    $post = Post::factory()->create();

    Post::updating(static fn (): never => throw ValidationException::withMessages(['data.author_id' => 'Rejected.']));

    livewire(EditPost::class, [
        'record' => $post->getKey(),
    ])
        ->update(
            calls: [
                ['method' => 'save', 'params' => [], 'path' => ''],
                ['method' => 'mountAction', 'params' => ['delete'], 'path' => ''],
                ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
            ],
            updates: ['data.author_id' => auth()->id()],
        );

    expect($post->refresh())
        ->trashed()->toBeFalse()
        ->author_id->not->toBe(auth()->id());
});

it('uses stored related record attributes for actions called after `save()` is rejected in the same request', function (Closure $rejectUpdate): void {
    Gate::policy(Post::class, PostPolicyAllowingDeletionByMetadata::class);

    $post = Post::factory()->create();
    PostMetadata::factory()->for($post)->create(['seo_title' => 'Original SEO title']);

    PostMetadata::updating($rejectUpdate);

    livewire(EditPostWithLoadedMetadata::class, [
        'record' => $post->getKey(),
    ])
        ->update(
            calls: [
                ['method' => 'save', 'params' => [], 'path' => ''],
                ['method' => 'mountAction', 'params' => ['delete'], 'path' => ''],
                ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
            ],
            updates: ['data.metadata.seo_title' => 'Deletable'],
        );

    expect($post->refresh())
        ->trashed()->toBeFalse()
        ->metadata->seo_title->toBe('Original SEO title');
})->with([
    'model event throws a validation exception' => static fn (): never => throw ValidationException::withMessages(['data.metadata.seo_title' => 'Rejected.']),
    'model event cancels the update' => static fn (): bool => false,
]);

it('uses stored related records for actions called after `save()` is rolled back in the same request', function (): void {
    Gate::policy(User::class, UserPolicyAllowingDeletionWithoutPosts::class);

    $user = User::factory()->create();
    Post::factory()->for($user, 'author')->count(2)->create();

    livewire(EditUserWithRolledBackPosts::class, [
        'record' => $user->getKey(),
    ])
        ->update(
            calls: [
                ['method' => 'save', 'params' => [], 'path' => ''],
                ['method' => 'mountAction', 'params' => ['delete'], 'path' => ''],
                ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
            ],
            updates: ['data.posts' => []],
        );

    expect(User::query()->whereKey($user->getKey())->exists())->toBeTrue()
        ->and(Post::query()->where('author_id', $user->getKey())->count())->toBe(2);
});

it('does not keep related records on the record that were rolled back by a form component action', function (): void {
    $user = User::factory()->create();
    Post::factory()->for($user, 'author')->count(2)->create();

    $page = livewire(EditUserWithPostsFormAction::class, [
        'record' => $user->getKey(),
    ])
        ->fillForm(['posts' => []])
        ->callAction(TestAction::make('submit')->schemaComponent('postsForm'), ['reason' => null])
        ->assertHasActionErrors(['reason' => 'required']);

    expect($page->instance()->getRecord()->posts)->toHaveCount(2)
        ->and(Post::query()->where('author_id', $user->getKey())->count())->toBe(2);
});

it('does not save relationships when saving is halted', function (?string $haltIn, bool $isPartial): void {
    $post = Post::factory()->create(['title' => 'Original title']);
    $metadata = PostMetadata::factory()->for($post)->create(['seo_title' => 'Original SEO title']);
    $page = livewire(EditPostWithHaltingSave::class, ['record' => $post->getKey()])->instance();
    $page->haltIn = $haltIn;
    $page->data['title'] = 'Changed title';
    $page->data['metadata']['seo_title'] = 'Changed SEO title';

    $isPartial
        ? $page->saveFormComponentOnly($page->form->getComponent('details'))
        : $page->save(shouldRedirect: false, shouldSendSavedNotification: false);

    expect($post->refresh()->title)->toBe(filled($haltIn) ? 'Original title' : 'Changed title')
        ->and($metadata->refresh()->seo_title)->toBe(filled($haltIn) ? 'Original SEO title' : 'Changed SEO title');
})->with([
    'not halted' => [null],
    'halted in `afterValidate()`' => ['afterValidate'],
    'halted in `beforeSave()`' => ['beforeSave'],
    'halted in `mutateFormDataBeforeSave()`' => ['mutateFormDataBeforeSave'],
])->with([
    'save' => [false],
    'partial save' => [true],
]);

it('does not save relationships of a `Form` when its action is not called', function (?string $reason, ?string $stopIn): void {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    livewire(EditUserWithTeamsFormAction::class, ['record' => $user->getKey()])
        ->set('stopIn', $stopIn)
        ->fillForm(['teams' => [(string) $team->getKey()]])
        ->callAction(TestAction::make('submit')->schemaComponent('teamsForm'), ['reason' => $reason]);

    expect($user->teams()->count())->toBe(0);
})->with([
    'invalid action data' => [null, null],
    'halted in `before()`' => ['Reason', 'halt'],
    'cancelled in `before()`' => ['Reason', 'cancel'],
]);

it('saves relationships of a `Form` when its action is called', function (): void {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    livewire(EditUserWithTeamsFormAction::class, ['record' => $user->getKey()])
        ->fillForm(['teams' => [(string) $team->getKey()]])
        ->callAction(TestAction::make('submit')->schemaComponent('teamsForm'), ['reason' => 'Reason'])
        ->assertHasNoActionErrors();

    expect($user->teams()->pluck('teams.id')->all())->toBe([$team->getKey()]);
});

describe('partial saving', function (): void {
    it('does not save a field excluded by an ancestor', function (Closure $layout): void {
        $post = Post::factory()->create(['title' => 'Original title']);
        $page = livewire(EditPost::class, ['record' => $post->getKey()])->instance();
        $page->form->components([$layout(TextInput::make('title'))]);

        $field = $page->form->getComponentByStatePath('title', withHidden: true);
        $page->data['title'] = 'Changed title';

        $page->saveFormComponentOnly($field);

        expect($post->refresh()->title)->toBe('Original title');
    })->with([
        'group' => [static fn (Component $component): Group => Group::make([$component])->disabled()],
        'tab' => [static fn (Component $component): Tabs => Tabs::make('Details')->tabs([
            Tab::make('Read only')->disabled()->schema([Section::make()->schema([$component])]),
        ])],
        'unsaved group' => [static fn (Component $component): Group => Group::make([$component])->saved(false)],
        'hidden section' => [static fn (Component $component): Section => Section::make()->hidden()->schema([$component])],
    ]);

    it('saves the whole repeater or builder with its rules when saving a section inside an item', function (string $field, string $savedItemKey): void {
        $post = Post::factory()->create(['json_array_of_objects' => []]);
        $page = livewire(EditPost::class, ['record' => $post->getKey()])->instance();
        $itemSchema = [
            Section::make()->schema([
                TextInput::make('amount')->maxLength(3),
            ]),
            TextInput::make('approved')->disabled(),
        ];
        $page->form->components([
            $field === 'repeater'
                ? Repeater::make('json_array_of_objects')->schema($itemSchema)
                : Builder::make('json_array_of_objects')->blocks([Builder\Block::make('line')->schema($itemSchema)]),
        ]);

        $item = static fn (string $amount): array => ($field === 'repeater')
            ? ['amount' => $amount, 'approved' => 'yes']
            : ['type' => 'line', 'data' => ['amount' => $amount, 'approved' => 'yes']];
        $otherItemKey = ($savedItemKey === 'default') ? 'other' : 'default';

        $page->data['json_array_of_objects'] = [
            $savedItemKey => $item('999999'),
            $otherItemKey => $item('1'),
        ];
        $section = $page->form->getComponent(static fn (Component $component): bool => ($component instanceof Section) && str_contains($component->getContainer()->getStatePath(), "json_array_of_objects.{$savedItemKey}"), withHidden: true);

        expect(fn () => $page->saveFormComponentOnly($section))->toThrow(ValidationException::class);
        expect($post->refresh()->json_array_of_objects)->toBe([]);

        $page->data['json_array_of_objects'][$savedItemKey] = $item('2');

        $page->saveFormComponentOnly($section);

        $savedItem = static fn (string $amount): array => ($field === 'repeater')
            ? ['amount' => $amount]
            : ['type' => 'line', 'data' => ['amount' => $amount]];

        // JSON columns may store object keys in a different order.
        expect($post->refresh()->json_array_of_objects)->toEqual([$savedItem('2'), $savedItem('1')]);
    })->with(['repeater', 'builder'])->with(['default', 'other']);

    it('can save a field whose disabled ancestor opts into saving', function (): void {
        $post = Post::factory()->create(['title' => 'Original title']);
        $page = livewire(EditPost::class, ['record' => $post->getKey()])->instance();
        $page->form->components([
            Group::make([TextInput::make('title')])->disabled()->saved(),
        ]);
        $field = $page->form->getComponentByStatePath('title');
        $page->data['title'] = 'Changed title';

        $page->saveFormComponentOnly($field);

        expect($post->refresh()->title)->toBe('Changed title');
    });

    it('respects ancestor opt-in when saving a relationship component inside a disabled ancestor', function (bool $shouldSaveRelationships): void {
        $post = Post::factory()->create();
        $metadata = PostMetadata::factory()->for($post)->create(['seo_title' => 'Original SEO title']);
        $page = livewire(EditPost::class, ['record' => $post->getKey()])->instance();
        $page->form->components([
            Group::make([
                Section::make('Metadata')->key('metadata')->relationship('metadata')->schema([
                    TextInput::make('seo_title'),
                ]),
            ])->disabled()->saveRelationshipsWhenDisabled($shouldSaveRelationships),
        ])->fill($post->attributesToArray());
        $section = $page->form->getComponent('metadata');
        $page->data['metadata']['seo_title'] = 'Changed SEO title';

        $page->saveFormComponentOnly($section);

        expect($metadata->refresh()->seo_title)->toBe($shouldSaveRelationships ? 'Changed SEO title' : 'Original SEO title');
    })->with([false, true]);

    it('does not keep attributes on the record that were not saved', function (): void {
        $post = Post::factory()->create(['title' => 'Original title']);
        $page = livewire(EditPostWithPartialSaving::class, ['record' => $post->getKey()])->instance();
        $page->data['title'] = 'Rejected title';

        Post::updating(static fn (): never => throw ValidationException::withMessages(['data.title' => 'Rejected.']));

        expect(fn () => $page->saveFormComponentOnly($page->form->getComponent('details')))->toThrow(ValidationException::class);

        expect($page->getRecord())
            ->title->toBe('Original title')
            ->isDirty()->toBeFalse();
    });

    it('validates and saves an eligible section through its footer action', function (string $pageClass): void {
        $post = Post::factory()->create();
        $metadata = PostMetadata::factory()->for($post)->create(['seo_title' => 'Original SEO title']);
        $action = TestAction::make('saveSection')->schemaComponent('details');
        $page = livewire($pageClass, ['record' => $post->getKey()]);

        $page->fillForm(['title' => null])->callAction($action)->assertHasFormErrors(['title' => 'required']);

        expect($post->refresh()->title)->not->toBeNull();

        $page->set('saveEvents', [])
            ->fillForm([
                'title' => 'Changed title',
                'metadata' => ['seo_title' => 'Changed SEO title'],
                'content' => null,
            ])
            ->callAction($action)
            ->assertHasNoFormErrors()
            ->assertNotified('Section saved')
            ->assertSet('saveEvents', ['beforeValidate', 'afterValidate', 'mutate', 'beforeSave', 'afterSave']);

        expect($post->refresh())->title->toBe('Changed title (mutated)')->content->not->toBeNull();
        expect($metadata->refresh()->seo_title)->toBe('Changed SEO title');
    })->with([
        'default schema' => [EditPostWithPartialSaving::class],
        'closure-backed footer' => [EditPostWithPartialSavingInFooter::class],
    ]);
});

it('can delete', function (): void {
    $post = Post::factory()->create();

    livewire(EditPost::class, [
        'record' => $post->getKey(),
    ])
        ->callAction(DeleteAction::class);

    assertSoftDeleted($post);
});

it('can refresh data', function (): void {
    $post = Post::factory()->create();

    $page = livewire(EditPost::class, [
        'record' => $post->getKey(),
    ]);

    $originalPostTitle = $post->title;

    $page->assertSchemaStateSet([
        'title' => $originalPostTitle,
    ]);

    $newPostTitle = Str::random();

    $post->title = $newPostTitle;
    $post->save();

    $page->assertSchemaStateSet([
        'title' => $originalPostTitle,
    ]);

    $page->call('refreshTitle');

    $page->assertSchemaStateSet([
        'title' => $newPostTitle,
    ]);
});

test('actions will not interfere with database transactions on an error', function (): void {
    $post = Post::factory()->create();

    $transactionLevel = DB::transactionLevel();

    try {
        livewire(EditPost::class, [
            'record' => $post->getKey(),
        ])
            ->callAction('randomize_title');
    } catch (Exception) {
        // Inspect the transaction level after the action exception is handled.
    }

    expect(DB::transactionLevel())
        ->toBe($transactionLevel);
});

it('does not keep attributes on the record that were rolled back with an action', function (): void {
    $post = Post::factory()->create(['title' => 'Original title']);

    $page = livewire(EditPostWithRolledBackAction::class, [
        'record' => $post->getKey(),
    ])
        ->callAction('updateTitle');

    expect($page->instance()->getRecord()->title)->toBe('Original title')
        ->and($post->refresh()->title)->toBe('Original title');
});

it('discards a loaded related record rolled back on another connection when an action halts', function (): void {
    $post = Post::factory()->create();
    $page = livewire(EditPostWithHaltingAction::class, ['record' => $post->getKey()])->instance();

    config()->set('database.connections.metadata', ['driver' => 'sqlite', 'database' => ':memory:']);
    $connection = DB::connection('metadata');
    $connection->statement('create table post_metadata (id integer primary key, post_id integer)');

    DB::connection()->forgetRecordModificationState();
    $connection->forgetRecordModificationState();

    $connection->beginTransaction();
    $connection->table('post_metadata')->insert(['post_id' => $post->getKey()]);
    $page->getRecord()->setRelation('metadata', PostMetadata::on('metadata')->firstOrFail());
    $connection->rollBack();

    $page->mountAction('halt');

    expect($page->getRecord()->metadata)->toBeNull();
});

it('can render ticket messages page without a policy', function (): void {
    $message = TicketMessage::factory()
        ->create();

    $this->get(TicketMessageResource::getUrl('edit', ['record' => $message]))
        ->assertSuccessful();
});

it('can render page if the policy `viewAny()` returns `true`', function (): void {
    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('edit', ['record' => $ticket]))
        ->assertSuccessful();
});

it('can render page if the policy `viewAny()` returns an allowed response', function (): void {
    app()->bind(TicketPolicy::class . '::viewAny', fn (): Response => Response::allow());

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('edit', ['record' => $ticket]))
        ->assertSuccessful();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('does not render page without a policy if authorization is strict', function (): void {
    Filament::getCurrentOrDefaultPanel()->strictAuthorization();

    $message = TicketMessage::factory()
        ->create();

    $this->get(TicketMessageResource::getUrl('edit', ['record' => $message]))
        ->assertServerError();

    Filament::getCurrentOrDefaultPanel()->strictAuthorization(false);
});

it('does not render page if the policy `viewAny()` returns `false`', function (): void {
    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => false);

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('edit', ['record' => $ticket]))
        ->assertForbidden();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('does not render page if the policy `viewAny()` returns a denied response', function (): void {
    app()->bind(TicketPolicy::class . '::viewAny', fn (): Response => Response::deny());

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('edit', ['record' => $ticket]))
        ->assertForbidden();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('can render page if the policy `update()` returns `true`', function (): void {
    app()->bind(TicketPolicy::class . '::update', fn (): bool => true);

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('edit', ['record' => $ticket]))
        ->assertSuccessful();
});

it('can render page if the policy `update()` returns an allowed response', function (): void {
    app()->bind(TicketPolicy::class . '::update', fn (): Response => Response::allow());

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('edit', ['record' => $ticket]))
        ->assertSuccessful();

    app()->bind(TicketPolicy::class . '::update', fn (): bool => true);
});

it('does not render page if the policy `update()` returns `false`', function (): void {
    app()->bind(TicketPolicy::class . '::update', fn (): bool => false);

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('edit', ['record' => $ticket]))
        ->assertForbidden();

    app()->bind(TicketPolicy::class . '::update', fn (): bool => true);
});

it('does not render page if the policy `update()` returns a denied response', function (): void {
    app()->bind(TicketPolicy::class . '::update', fn (): Response => Response::deny());

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('edit', ['record' => $ticket]))
        ->assertForbidden();

    app()->bind(TicketPolicy::class . '::update', fn (): bool => true);
});

it('re-authorizes `update()` on Livewire updates after the initial mount', function (): void {
    $ticket = Ticket::factory()
        ->create();

    app()->bind(TicketPolicy::class . '::update', fn (): bool => true);

    $component = livewire(EditTicket::class, ['record' => $ticket->getKey()]);

    app()->bind(TicketPolicy::class . '::update', fn (): bool => false);

    $component
        ->set('data.subject', 'foo')
        ->assertStatus(403);

    app()->bind(TicketPolicy::class . '::update', fn (): bool => true);
});

it('re-authorizes `viewAny()` on Livewire updates after the initial mount of an edit page', function (): void {
    $ticket = Ticket::factory()
        ->create();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);

    $component = livewire(EditTicket::class, ['record' => $ticket->getKey()]);

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => false);

    $component
        ->set('data.subject', 'foo')
        ->assertStatus(403);

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('renders actions based on policy', function (string $action, string $policyMethod, bool | Response $policyResult, bool $isVisible, bool $isSoftDeleted = false): void {
    app()->bind(TicketPolicy::class . '::' . $policyMethod, fn (): bool | Response => $policyResult);

    $ticket = Ticket::factory()
        ->create();

    if ($isSoftDeleted) {
        $ticket->delete();
    }

    livewire(EditTicket::class, ['record' => $ticket->getKey()])
        ->{$isVisible ? 'assertActionVisible' : 'assertActionHidden'}($action);

    app()->bind(TicketPolicy::class . '::' . $policyMethod, fn (): bool => true);
})->with([
    'create action with policy returning true' => fn (): array => [CreateAction::class, 'create', true, true],
    'create action with policy returning allowed response' => fn (): array => [CreateAction::class, 'create', Response::allow(), true],
    'create action with policy returning false' => fn (): array => [CreateAction::class, 'create', false, false],
    'create action with policy returning denied response' => fn (): array => [CreateAction::class, 'create', Response::deny(), false],
    'view action with policy returning true' => fn (): array => [ViewAction::class, 'view', true, true],
    'view action with policy returning allowed response' => fn (): array => [ViewAction::class, 'view', Response::allow(), true],
    'view action with policy returning false' => fn (): array => [ViewAction::class, 'view', false, false],
    'view action with policy returning denied response' => fn (): array => [ViewAction::class, 'view', Response::deny(), false],
    'delete action with policy returning true' => fn (): array => [DeleteAction::class, 'delete', true, true],
    'delete action with policy returning allowed response' => fn (): array => [DeleteAction::class, 'delete', Response::allow(), true],
    'delete action with policy returning false' => fn (): array => [DeleteAction::class, 'delete', false, false],
    'delete action with policy returning denied response' => fn (): array => [DeleteAction::class, 'delete', Response::deny(), false],
    'force delete action with policy returning true' => fn (): array => [ForceDeleteAction::class, 'forceDelete', true, true, true],
    'force delete action with policy returning allowed response' => fn (): array => [ForceDeleteAction::class, 'forceDelete', Response::allow(), true, true],
    'force delete action with policy returning false' => fn (): array => [ForceDeleteAction::class, 'forceDelete', false, false, true],
    'force delete action with policy returning denied response' => fn (): array => [ForceDeleteAction::class, 'forceDelete', Response::deny(), false, true],
    'restore action with policy returning true' => fn (): array => [RestoreAction::class, 'restore', true, true, true],
    'restore action with policy returning allowed response' => fn (): array => [RestoreAction::class, 'restore', Response::allow(), true, true],
    'restore action with policy returning false' => fn (): array => [RestoreAction::class, 'restore', false, false, true],
    'restore action with policy returning denied response' => fn (): array => [RestoreAction::class, 'restore', Response::deny(), false, true],
    'replicate action with policy returning true' => fn (): array => [ReplicateAction::class, 'replicate', true, true],
    'replicate action with policy returning allowed response' => fn (): array => [ReplicateAction::class, 'replicate', Response::allow(), true],
    'replicate action with policy returning false' => fn (): array => [ReplicateAction::class, 'replicate', false, false],
    'replicate action with policy returning denied response' => fn (): array => [ReplicateAction::class, 'replicate', Response::deny(), false],
]);

class EditPostWithPartialSaving extends EditPost
{
    /**
     * @var array<string>
     */
    public array $saveEvents = [];

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Group::make([
                Section::make('Details')->key('details')->schema([
                    TextInput::make('title')->required(),
                    Section::make('Metadata')->relationship('metadata')->schema([
                        TextInput::make('seo_title'),
                    ]),
                ])->footerActions([
                    Action::make('saveSection')->action(function (Section $component): void {
                        $this->saveFormComponentOnly($component);

                        Notification::make()->title('Section saved')->success()->send();
                    }),
                ]),
                TextInput::make('content')->required(),
            ]),
        ]);
    }

    protected function beforeValidate(): void
    {
        $this->saveEvents[] = 'beforeValidate';
    }

    protected function afterValidate(): void
    {
        $this->saveEvents[] = 'afterValidate';
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->saveEvents[] = 'mutate';
        $data['title'] .= ' (mutated)';

        return $data;
    }

    protected function beforeSave(): void
    {
        $this->saveEvents[] = 'beforeSave';
    }

    protected function afterSave(): void
    {
        $this->saveEvents[] = 'afterSave';
    }
}

class EditPostWithPartialSavingInFooter extends EditPostWithPartialSaving
{
    public function form(Schema $schema): Schema
    {
        $components = parent::form($schema)->getComponents();

        return $schema->components([
            Section::make('Outer')->footer(static fn (): array => $components),
        ]);
    }
}

class EditPostWithHaltingSave extends EditPost
{
    public ?string $haltIn = null;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Details')->key('details')->schema([
                TextInput::make('title'),
                Section::make('Metadata')->relationship('metadata')->schema([
                    TextInput::make('seo_title'),
                ]),
            ]),
        ]);
    }

    protected function afterValidate(): void
    {
        $this->haltWhen('afterValidate');
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->haltWhen('mutateFormDataBeforeSave');

        return $data;
    }

    protected function beforeSave(): void
    {
        $this->haltWhen('beforeSave');
    }

    protected function haltWhen(string $hook): void
    {
        if ($this->haltIn === $hook) {
            $this->halt();
        }
    }
}

class EditUserWithTeamsFormAction extends EditUser
{
    public ?string $stopIn = null;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->multiple(),
            ])
                ->key('teamsForm')
                ->action(
                    Action::make('submit')
                        ->schema([
                            TextInput::make('reason')->required(),
                        ])
                        ->before(function (Action $action): void {
                            match ($this->stopIn) {
                                'halt' => $action->halt(),
                                'cancel' => $action->cancel(),
                                default => null,
                            };
                        })
                        ->action(fn () => null),
                ),
        ]);
    }
}

class EditPostWithRolledBackSave extends EditPost
{
    protected ?bool $hasDatabaseTransactions = true;

    protected function afterSave(): void
    {
        $this->halt(shouldRollbackDatabaseTransaction: true);
    }
}

class EditPostWithOwnRolledBackTransaction extends EditPost
{
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        DB::transaction(function () use ($record, $data): void {
            $record->update($data);

            throw ValidationException::withMessages(['data.title' => 'Rejected.']);
        });

        return $record;
    }
}

class EditPostWithHaltingAction extends EditPost
{
    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('halt')
                ->action(function (Action $action): void {
                    $action->halt();
                }),
        ];
    }
}

class EditPostWithRolledBackAction extends EditPost
{
    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('updateTitle')
                ->databaseTransaction()
                ->action(function (Action $action, Post $record): void {
                    $record->update(['title' => 'Rolled back title']);

                    $action->halt(shouldRollBackDatabaseTransaction: true);
                }),
        ];
    }
}

class PostPolicyWithAuthorOnlyDeletion
{
    public function delete(User $user, Post $post): bool
    {
        return $post->author_id === $user->getKey();
    }
}

class EditPostWithComputedAttribute extends EditPost
{
    protected function resolveRecord(int | string $key): Model
    {
        return Post::query()
            ->select('posts.*')
            ->selectRaw('? as computed_attribute', ['Computed value'])
            ->findOrFail($key);
    }
}

class EditPostWithLoadedMetadata extends EditPost
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Metadata')->relationship('metadata')->schema([
                TextInput::make('seo_title'),
            ]),
        ]);
    }

    protected function resolveRecord(int | string $key): Model
    {
        return Post::query()->with('metadata')->findOrFail($key);
    }
}

class PostPolicyAllowingDeletionByMetadata
{
    public function delete(User $user, Post $post): bool
    {
        return $post->metadata?->seo_title === 'Deletable';
    }
}

class EditUserWithRolledBackPosts extends EditUser
{
    protected ?bool $hasDatabaseTransactions = true;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name'),
            Repeater::make('posts')
                ->relationship()
                ->schema([
                    TextInput::make('title'),
                ]),
        ]);
    }

    protected function afterSave(): void
    {
        if ($this->getRecord()->posts()->doesntExist()) {
            throw ValidationException::withMessages(['data.posts' => 'A user must keep at least one post.']);
        }
    }
}

class UserPolicyAllowingDeletionWithoutPosts
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, User $record): bool
    {
        return true;
    }

    public function update(User $user, User $record): bool
    {
        return true;
    }

    public function delete(User $user, User $record): bool
    {
        return $record->posts->isEmpty();
    }
}

class EditUserWithPostsFormAction extends EditUser
{
    protected ?bool $hasDatabaseTransactions = true;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([
                Repeater::make('posts')
                    ->relationship()
                    ->schema([
                        TextInput::make('title'),
                    ]),
            ])
                ->key('postsForm')
                ->action(
                    Action::make('submit')
                        ->databaseTransaction()
                        ->schema([
                            TextInput::make('reason')->required(),
                        ])
                        ->action(fn () => null),
                ),
        ]);
    }
}
