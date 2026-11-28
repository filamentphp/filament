<?php

use Filament\Forms\Components\Group;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\AttachAction;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Table;
use Filament\Tests\Models\HiddenTeamUser;
use Filament\Tests\Models\Post;
use Filament\Tests\Models\Team;
use Filament\Tests\Models\User;
use Filament\Tests\Tables\Fixtures\HiddenPivotTeamsTable;
use Filament\Tests\Tables\Fixtures\PostsTable;
use Filament\Tests\Tables\TestCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Translatable\HasTranslations;

use function Filament\Tests\livewire;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertSoftDeleted;

uses(TestCase::class);

describe('hidden pivot state', function (): void {
    it('does not automatically fill hidden pivot fields in record actions', function (string $action, bool $duplicates, bool $isTranslatable): void {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $user->teams()->attach($team, ['role' => 'editor', 'created_at' => '2001-02-03 04:05:06']);
        $key = $duplicates ? $user->teams()->withPivot('id')->first()->pivot->id : $team->getKey();

        livewire(HiddenPivotTeamsTable::class, ['userKey' => $user->getKey(), 'duplicates' => $duplicates, 'isTranslatable' => $isTranslatable])
            ->mountTableAction($action, (string) $key)
            ->assertTableActionDataSet(['created_at' => null, 'pivot_created_at' => null, 'user_id' => null, 'pivot_user_id' => null, 'role' => 'editor']);
    })->with(['view', 'edit', 'replicate'])->with([false, true])->with([false, true]);

    it('saves explicitly submitted hidden pivot fields and visible pivot fields', function (bool $isTranslatable): void {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $user->teams()->attach($team, ['role' => 'editor', 'created_at' => '2001-02-03 04:05:06']);

        livewire(HiddenPivotTeamsTable::class, ['userKey' => $user->getKey(), 'isTranslatable' => $isTranslatable])
            ->callTableAction('edit', $team, ['created_at' => '2002-03-04 05:06:07', 'role' => 'manager'])
            ->assertHasNoTableActionErrors();

        $pivot = $user->teams()->withTimestamps()->withPivot('role')->first()->pivot;
        expect($pivot->created_at->format('Y-m-d H:i:s'))->toBe('2002-03-04 05:06:07')
            ->and($pivot->role)->toBe('manager');
    })->with([false, true]);

    it('does not write a pivot when submitted state has no pivot keys', function (): void {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $user->teams()->attach($team, ['role' => 'editor', 'created_at' => '2001-02-03 04:05:06']);
        $saves = 0;
        HiddenTeamUser::saving(static function () use (&$saves): void {
            $saves++;
        });

        livewire(HiddenPivotTeamsTable::class, ['userKey' => $user->getKey(), 'hasPivotFields' => false])
            ->callTableAction('edit', $team, ['name' => 'Renamed'])
            ->assertHasNoTableActionErrors();

        expect($saves)->toBe(0)
            ->and($team->fresh()->name)->toBe('Renamed')
            ->and($user->teams()->withTimestamps()->first()->pivot->created_at->format('Y-m-d H:i:s'))->toBe('2001-02-03 04:05:06');
    });

    it('does not write an absent hidden pivot field while saving visible pivot fields', function (): void {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $user->teams()->attach($team, ['role' => 'editor', 'created_at' => '2001-02-03 04:05:06']);

        livewire(HiddenPivotTeamsTable::class, ['userKey' => $user->getKey(), 'hasHiddenPivotField' => false])
            ->callTableAction('edit', $team, ['role' => 'manager'])
            ->assertHasNoTableActionErrors();

        $pivot = $user->teams()->withTimestamps()->withPivot('role')->first()->pivot;
        expect($pivot->created_at->format('Y-m-d H:i:s'))->toBe('2001-02-03 04:05:06')
            ->and($pivot->role)->toBe('manager');
    });

    it('does not reintroduce translated hidden pivot attributes when filling an action', function (): void {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $user->teams()->attach($team, ['role' => '{"en":"Secret translation"}']);
        $pivot = new class extends HiddenTeamUser
        {
            use HasTranslations;

            public $translatable = ['role'];

            protected $hidden = ['role', 'created_at', 'user_id'];
        };

        Table::configureUsing(
            static fn (Table $table) => $table->relationship(static fn () => $user->teams()->using($pivot::class)->withPivot(['id', 'role'])->withTimestamps()),
            during: static fn () => livewire(HiddenPivotTeamsTable::class, ['userKey' => $user->getKey(), 'isTranslatable' => true])
                ->mountTableAction('edit', $team)
                ->assertTableActionDataSet(['role' => null, 'created_at' => null]),
        );
    });

    it('can display hidden pivot attributes in action infolists', function (bool $duplicates): void {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $user->teams()->attach($team, ['role' => 'editor', 'created_at' => '2001-02-03 04:05:06']);
        $key = $duplicates ? $user->teams()->withPivot('id')->first()->pivot->id : $team->getKey();
        $component = livewire(HiddenPivotTeamsTable::class, ['userKey' => $user->getKey(), 'duplicates' => $duplicates])->mountTableAction('info', (string) $key);
        $entries = $component->instance()->getMountedTableAction()->getInfolist()->getComponents();

        expect($entries[0]->getState())->toEqual($entries[0]->getRecord()->created_at)
            ->and($entries[1]->getState())->toBe('2001-02-03 04:05:06')
            ->and($entries[2]->getState())->toEqual($entries[2]->getRecord()->membership->created_at)
            ->and($entries[3]->getState())->toBe('editor');
    })->with([false, true]);

});

describe('table action registration context', function (): void {
    it('does not mount non-record actions with a supplied record', function (string $name): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->mountTableAction($name, $post)
            ->assertTableActionNotMounted($name)
            ->callMountedTableAction()
            ->assertNotDispatched("{$name}-called");
    })->with(['arguments', 'groupedHeader', 'empty', 'create']);

    it('can call non-record actions without a supplied record', function (string $name): void {
        livewire(PostsTable::class)
            ->callTableAction($name)
            ->assertDispatched("{$name}-called");
    })->with(['arguments', 'groupedHeader', 'empty']);

    it('can mount and submit a column action with its record', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->mountTableAction('column-action-object', $post)
            ->assertTableActionMounted('column-action-object')
            ->callMountedTableAction()
            ->assertDispatched('column-action-object-called', recordKey: $post->getKey());
    });

    it('can submit a nested grouped record action', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->callTableAction('groupedWithVisibleGroupCondition.nested', $post)
            ->assertDispatched('nested-called', recordKey: $post->getKey());
    });

    it('does not submit a header action after its record is changed', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->mountTableAction('arguments')
            ->set('mountedTableActionRecord', $post->getKey())
            ->call('callMountedTableAction')
            ->assertNotDispatched('arguments-called');
    });

    it('only submits a nested header action without a supplied record', function (): void {
        $post = Post::factory()->create();

        livewire(PostsTable::class)
            ->call('mountTableAction', 'arguments', $post->getKey())
            ->call('mountTableAction', 'nested', $post->getKey())
            ->call('callMountedTableAction')
            ->assertNotDispatched('nested-called');

        livewire(PostsTable::class)
            ->callTableAction('arguments.nested')
            ->assertDispatched('nested-called');
    });

    it('can create another header record after correcting validation errors', function (): void {
        $post = Post::factory()->create();
        $originalCount = Post::count();

        $livewire = livewire(PostsTable::class)
            ->mountTableAction('create')
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['title' => 'required', 'author_id' => 'required'])
            ->assertTableActionMounted('create')
            ->setTableActionData([
                'title' => $firstTitle = Str::random(),
                'author_id' => $post->author_id,
                'metadata' => ['seo_title' => 'First metadata'],
            ])
            ->callMountedTableAction(['another' => true])
            ->assertHasNoTableActionErrors()
            ->assertTableActionMounted('create')
            ->assertTableActionDataSet(['title' => null, 'metadata' => ['seo_title' => null]]);

        $firstPost = Post::query()->where('title', $firstTitle)->firstOrFail();

        $livewire->assertDispatched('created', recordKey: $firstPost->getKey())
            ->setTableActionData([
                'title' => $secondTitle = Str::random(),
                'author_id' => $post->author_id,
                'metadata' => ['seo_title' => 'Second metadata'],
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertTableActionNotMounted('create');

        $secondPost = Post::query()->where('title', $secondTitle)->firstOrFail();

        $livewire->assertDispatched('created', recordKey: $secondPost->getKey());

        expect(Post::count())->toBe($originalCount + 2)
            ->and($firstPost->metadata?->seo_title)->toBe('First metadata')
            ->and($secondPost->metadata?->seo_title)->toBe('Second metadata');
    });

    it('does not save create action relationships to the supplied table record', function (): void {
        $post = Post::factory()->create();
        $metadata = $post->metadata()->create(['seo_title' => 'Original metadata']);

        livewire(PostsTable::class)
            ->callTableAction('createFromRecord', $post, data: [
                'title' => $title = Str::random(),
                'author_id' => $post->author_id,
                'metadata' => ['seo_title' => 'New table metadata'],
            ])
            ->assertHasNoTableActionErrors();

        expect($metadata->refresh()->seo_title)->toBe('Original metadata')
            ->and(Post::query()->where('title', $title)->firstOrFail()->metadata?->seo_title)->toBe('New table metadata');
    });
});

describe('mounted table record freshness', function (): void {
    beforeEach(function (): void {
        Gate::policy(Post::class, FreshTableRecordPolicy::class);
        $this->actingAs(User::factory()->create());
    });

    it('does not submit a record excluded by the final query before `callMountedTableAction()`', function (bool $nested): void {
        $post = Post::factory()->create(['title' => 'Original', 'is_published' => false]);
        $availablePost = Post::factory()->create(['is_published' => true]);
        $metadata = $post->metadata()->create(['seo_title' => 'Original metadata']);
        $component = livewire(FreshTableRecordActions::class, ['authorizedAction' => ''])->mountTableAction('update', $post);

        if ($nested) {
            $component->call('mountTableAction', 'child');
        }

        $actionIndex = $nested ? 1 : 0;

        $component->update(updates: [
            'tableFilters.is_published.isActive' => true,
            "mountedTableActionsData.{$actionIndex}.title" => 'Submitted',
            "mountedTableActionsData.{$actionIndex}.metadata.seo_title" => 'Submitted metadata',
        ], calls: [['method' => 'callMountedTableAction', 'params' => [], 'path' => '']])
            ->assertStatus(200)
            ->assertSet('submissionEvents', [])
            ->assertNotDispatched('fresh-record-updated')
            ->assertNotDispatched('fresh-record-filled')
            ->assertHasNoErrors();

        expect($component->instance()->getTableRecord((string) $post->getKey()))->toBeNull()
            ->and($component->instance()->getTableRecord((string) $availablePost->getKey()))->toBeSameModel($availablePost)
            ->and($post->refresh()->title)->toBe('Original')
            ->and($metadata->refresh()->seo_title)->toBe('Original metadata');
    })->with([false, true]);

    it('authorizes freshly queried attributes before any submission work', function (bool $nested, string $authorizedAction, bool $permitted): void {
        $post = Post::factory()->create(['title' => 'Original', 'is_published' => true]);
        $metadata = $post->metadata()->create(['seo_title' => 'Original metadata']);
        $component = livewire(FreshTableRecordActions::class, ['authorizedAction' => $authorizedAction])->mountTableAction('update', $post);

        if ($nested) {
            $component->call('mountTableAction', 'child');
        }

        $actionIndex = $nested ? 1 : 0;

        $component->update(updates: [
            'queryPermission' => $permitted ? 2 : 0,
            "mountedTableActionsData.{$actionIndex}.title" => 'Submitted',
            "mountedTableActionsData.{$actionIndex}.metadata.seo_title" => 'Submitted metadata',
        ], calls: [['method' => 'callMountedTableAction', 'params' => [], 'path' => '']])
            ->assertNotDispatched('fresh-record-filled')
            ->assertHasNoErrors();

        $freshRecord = $component->instance()->getTableRecord((string) $post->getKey());

        expect(Gate::allows('update', $freshRecord))->toBe($permitted)
            ->and($post->refresh()->title)->toBe($permitted ? 'Submitted' : 'Original')
            ->and($metadata->refresh()->seo_title)->toBe($permitted ? 'Submitted metadata' : 'Original metadata');

        if ($permitted) {
            $component->assertSet('submissionEvents', ['before validation', 'validation', 'after validation', 'before', 'handler', 'after'])
                ->assertDispatched('fresh-record-updated', recordKey: $post->getKey(), queryPermission: 2);
        } else {
            $component->assertSet('submissionEvents', [])
                ->assertNotDispatched('fresh-record-updated');
        }
    })->with([
        'root' => [false, 'update'],
        'nested parent policy' => [true, 'update'],
        'nested child policy' => [true, 'child'],
    ])->with(['denied' => false, 'authorized' => true]);

    it('rejects a client-hydrated record key change before `callMountedTableAction()`', function (bool $nested, string $restriction): void {
        $originalPost = Post::factory()->create(['title' => 'Original', 'is_published' => true]);
        $originalMetadata = $originalPost->metadata()->create(['seo_title' => 'Original metadata']);
        $finalPost = Post::factory()->create(['title' => 'Final', 'is_published' => true]);
        $finalMetadata = $finalPost->metadata()->create(['seo_title' => 'Final metadata']);
        $component = livewire(FreshTableRecordActions::class)->mountTableAction('update', $originalPost);

        if ($nested) {
            $component->call('mountTableAction', 'child');
        }

        $actionIndex = $nested ? 1 : 0;

        $component->update(updates: [
            $restriction => $originalPost->getKey(),
            'mountedTableActionRecord' => (string) $finalPost->getKey(),
            "mountedTableActionsData.{$actionIndex}.title" => 'Submitted',
            "mountedTableActionsData.{$actionIndex}.metadata.seo_title" => 'Submitted metadata',
        ], calls: [['method' => 'callMountedTableAction', 'params' => [], 'path' => '']])
            ->assertStatus(200)
            ->assertHasNoErrors()
            ->assertSet('submissionEvents', [])
            ->assertSet('mountedTableActions', [])
            ->assertSet('mountedTableActionRecord', null)
            ->assertNotDispatched('fresh-record-filled')
            ->assertNotDispatched('fresh-record-updated');

        $freshOriginalPost = $component->instance()->getTableRecord((string) $originalPost->getKey());

        if ($restriction === 'excludedPostId') {
            expect($freshOriginalPost)->toBeNull();
        } else {
            expect(Gate::allows('update', $freshOriginalPost))->toBeFalse();
        }

        expect(Gate::allows('update', $component->instance()->getTableRecord((string) $finalPost->getKey())))->toBeTrue()
            ->and($originalPost->refresh()->title)->toBe('Original')
            ->and($originalMetadata->refresh()->seo_title)->toBe('Original metadata')
            ->and($finalPost->refresh()->title)->toBe('Final')
            ->and($finalMetadata->refresh()->seo_title)->toBe('Final metadata');
    })->with(['root' => false, 'nested' => true])->with(['excludedPostId', 'deniedPostId']);

    it('accepts an equivalent integer record key in `callMountedTableAction()`', function (): void {
        $post = Post::factory()->create(['title' => 'Original', 'is_published' => true]);
        $metadata = $post->metadata()->create(['seo_title' => 'Original metadata']);

        livewire(FreshTableRecordActions::class)
            ->mountTableAction('update', $post)
            ->assertSet('mountedTableActionRecord', (string) $post->getKey())
            ->update(updates: [
                'mountedTableActionRecord' => $post->getKey(),
                'mountedTableActionsData.0.title' => 'Submitted',
                'mountedTableActionsData.0.metadata.seo_title' => 'Submitted metadata',
            ], calls: [['method' => 'callMountedTableAction', 'params' => [], 'path' => '']])
            ->assertHasNoErrors()
            ->assertDispatched('fresh-record-updated', recordKey: $post->getKey(), queryPermission: 1);

        expect($post->refresh()->title)->toBe('Submitted')
            ->and($metadata->refresh()->seo_title)->toBe('Submitted metadata');
    });

    it('rejects an invalid client-hydrated record key before `callMountedTableAction()`', function (mixed $recordKey): void {
        $post = Post::factory()->create(['title' => 'Original', 'is_published' => true]);
        $metadata = $post->metadata()->create(['seo_title' => 'Original metadata']);

        livewire(FreshTableRecordActions::class)
            ->mountTableAction('update', $post)
            ->update(updates: [
                'mountedTableActionRecord' => $recordKey,
                'mountedTableActionsData.0.title' => 'Submitted',
                'mountedTableActionsData.0.metadata.seo_title' => 'Submitted metadata',
            ], calls: [['method' => 'callMountedTableAction', 'params' => [], 'path' => '']])
            ->assertStatus(200)
            ->assertHasNoErrors()
            ->assertSet('submissionEvents', [])
            ->assertSet('mountedTableActions', [])
            ->assertSet('mountedTableActionRecord', null)
            ->assertNotDispatched('fresh-record-updated');

        expect($post->refresh()->title)->toBe('Original')
            ->and($metadata->refresh()->seo_title)->toBe('Original metadata');
    })->with(['null' => [null], 'array' => [[1]], 'boolean' => [true], 'float' => [1.5]]);

    it('rejects a client-hydrated action name change before `callMountedTableAction()`', function (array $mountedActions, int $changedActionIndex): void {
        $post = Post::factory()->create(['title' => 'Original', 'is_published' => true]);
        $metadata = $post->metadata()->create(['seo_title' => 'Original metadata']);
        $component = livewire(FreshTableRecordActions::class)->mountTableAction($mountedActions, $post);
        $actionIndex = array_key_last($mountedActions);

        $component->update(updates: [
            "mountedTableActionsData.{$actionIndex}.title" => 'Submitted',
            "mountedTableActionsData.{$actionIndex}.metadata.seo_title" => 'Submitted metadata',
            'unavailableAction' => $mountedActions[$changedActionIndex],
            "mountedTableActions.{$changedActionIndex}" => 'alternative',
        ], calls: [['method' => 'callMountedTableAction', 'params' => [], 'path' => '']])
            ->assertStatus(200)
            ->assertHasNoErrors()
            ->assertSet('submissionEvents', [])
            ->assertSet('mountedTableActions', [])
            ->assertSet('mountedTableActionRecord', null)
            ->assertNotDispatched('fresh-record-updated');

        expect($post->refresh()->title)->toBe('Original')
            ->and($metadata->refresh()->seo_title)->toBe('Original metadata');
    })->with([
        'root' => [['update'], 0],
        'nested child' => [['update', 'child'], 1],
        'nested parent with the same child name' => [['update', 'child'], 0],
    ]);

    it('can mount and submit the `alternative` action directly', function (bool $nested): void {
        $post = Post::factory()->create(['title' => 'Original', 'is_published' => true]);
        $metadata = $post->metadata()->create(['seo_title' => 'Original metadata']);
        $component = livewire(FreshTableRecordActions::class)
            ->mountTableAction($nested ? ['update', 'alternative'] : 'alternative', $post);
        $actionIndex = $nested ? 1 : 0;

        $component->update(updates: [
            "mountedTableActionsData.{$actionIndex}.title" => 'Submitted',
            "mountedTableActionsData.{$actionIndex}.metadata.seo_title" => 'Submitted metadata',
        ], calls: [['method' => 'callMountedTableAction', 'params' => [], 'path' => '']])
            ->assertHasNoErrors()
            ->assertSet('submissionEvents', ['before validation', 'validation', 'after validation', 'before', 'handler', 'after'])
            ->assertDispatched('fresh-record-updated', recordKey: $post->getKey(), queryPermission: 1);

        expect($post->refresh()->title)->toBe('Submitted')
            ->and($metadata->refresh()->seo_title)->toBe('Submitted metadata');
    })->with(['root' => false, 'nested' => true]);

    it('can submit parent edits after `unmountTableAction()` in the same request', function (): void {
        $post = Post::factory()->create(['title' => 'Original', 'is_published' => true]);
        $metadata = $post->metadata()->create(['seo_title' => 'Original metadata']);

        livewire(FreshTableRecordActions::class)
            ->mountTableAction(['update', 'child'], $post)
            ->update(updates: [
                'mountedTableActionsData.0.title' => 'Parent edit',
                'mountedTableActionsData.0.metadata.seo_title' => 'Parent metadata edit',
            ], calls: [
                ['method' => 'unmountTableAction', 'params' => [false, false], 'path' => ''],
                ['method' => 'callMountedTableAction', 'params' => [], 'path' => ''],
            ])
            ->assertHasNoErrors()
            ->assertDispatched('fresh-record-updated', recordKey: $post->getKey(), queryPermission: 1);

        expect($post->refresh()->title)->toBe('Parent edit')
            ->and($metadata->refresh()->seo_title)->toBe('Parent metadata edit');
    });

    it('can explicitly replace the record and form using `replaceMountedTableAction()`', function (): void {
        $originalPost = Post::factory()->create(['title' => 'Original', 'is_published' => true]);
        $originalMetadata = $originalPost->metadata()->create(['seo_title' => 'Original metadata']);
        $finalPost = Post::factory()->create(['title' => 'Final', 'is_published' => true]);
        $finalMetadata = $finalPost->metadata()->create(['seo_title' => 'Final metadata']);

        livewire(FreshTableRecordActions::class)
            ->mountTableAction('replace', $originalPost)
            ->callMountedTableAction(['record' => (string) $finalPost->getKey()])
            ->assertTableActionMounted('update')
            ->assertTableActionDataSet(['title' => 'Final', 'metadata.seo_title' => 'Final metadata'])
            ->update(updates: [
                'mountedTableActionsData.0.title' => 'Submitted',
                'mountedTableActionsData.0.metadata.seo_title' => 'Submitted metadata',
            ], calls: [['method' => 'callMountedTableAction', 'params' => [], 'path' => '']])
            ->assertHasNoErrors()
            ->assertDispatched('fresh-record-updated', recordKey: $finalPost->getKey(), queryPermission: 1);

        expect($originalPost->refresh()->title)->toBe('Original')
            ->and($originalMetadata->refresh()->seo_title)->toBe('Original metadata')
            ->and($finalPost->refresh()->title)->toBe('Submitted')
            ->and($finalMetadata->refresh()->seo_title)->toBe('Submitted metadata');
    });

    it('preserves mounted modal data when final authorization succeeds but validation fails', function (): void {
        $post = Post::factory()->create(['title' => 'Original', 'is_published' => true]);

        livewire(FreshTableRecordActions::class)
            ->mountTableAction('update', $post)
            ->setTableActionData(['title' => 'Unsaved modal edit'])
            ->update(updates: ['queryPermission' => 2, 'mountedTableActionsData.0.requiredValue' => null], calls: [['method' => 'callMountedTableAction', 'params' => [], 'path' => '']])
            ->assertHasTableActionErrors(['requiredValue' => 'required'])
            ->assertTableActionMounted('update')
            ->assertTableActionDataSet(['title' => 'Unsaved modal edit', 'requiredValue' => null])
            ->assertNotDispatched('fresh-record-filled')
            ->assertNotDispatched('fresh-record-updated');

        expect($post->refresh()->title)->toBe('Original');
    });
});

it('can call action', function () {
    $post = Post::factory()->create();

    livewire(PostsTable::class)
        ->callTableAction(DeleteAction::class, $post);

    assertSoftDeleted($post);
});

it('can call an action with data', function () {
    livewire(PostsTable::class)
        ->callTableAction('data', data: [
            'payload' => $payload = Str::random(),
        ])
        ->assertHasNoTableActionErrors()
        ->assertDispatched('data-called', data: [
            'payload' => $payload,
        ]);
});

it('can call action inside group', function () {
    $post = Post::factory()->create();

    livewire(PostsTable::class)
        ->callTableAction('groupedDelete', $post);

    assertSoftDeleted($post);
});

it('can validate an action\'s data', function () {
    livewire(PostsTable::class)
        ->callTableAction('data', data: [
            'payload' => null,
        ])
        ->assertHasTableActionErrors(['payload' => ['required']])
        ->assertNotDispatched('data-called');
});

it('can set default action data when mounted', function () {
    livewire(PostsTable::class)
        ->mountTableAction('data')
        ->assertTableActionDataSet([
            'foo' => 'bar',
        ])
        ->assertTableActionDataSet(function (array $data): bool {
            return $data['foo'] === 'bar';
        });
});

it('only updates a target authorized by the final table action arguments', function (bool $permitted): void {
    $allowedPost = Post::factory()->create(['title' => 'Allowed original']);
    $deniedPost = Post::factory()->create(['title' => 'Denied original']);

    livewire(ArgumentAuthorizedTable::class, ['allowedPostId' => $allowedPost->getKey()])
        ->call('mountTableAction', 'updateTarget', (string) $allowedPost->getKey(), ['target' => $allowedPost->getKey()])
        ->assertTableActionMounted('updateTarget')
        ->call('callMountedTableAction', ['target' => $permitted ? $allowedPost->getKey() : $deniedPost->getKey()]);

    expect($deniedPost->refresh()->title)->toBe('Denied original')
        ->and($allowedPost->refresh()->title)->toBe($permitted ? 'Updated' : 'Allowed original');
})->with([false, true]);

it('checks table action availability against final call arguments before submission callbacks', function (string $restriction, bool $permitted): void {
    $callbacks = [];

    Action::configureUsing(function (Action $action) use ($restriction, &$callbacks): void {
        $condition = static fn (array $arguments): bool => $arguments['permitted'] ?? true;

        match ($restriction) {
            'authorize' => $action->authorize($condition),
            'visible' => $action->visible($condition),
            'hidden' => $action->hidden(static fn (array $arguments): bool => ! $condition($arguments)),
            'disabled' => $action->disabled(static fn (array $arguments): bool => ! $condition($arguments)),
        };

        $action
            ->form([TextInput::make('value')->default('ready')->required()])
            ->beforeFormValidated(function () use (&$callbacks): void {
                $callbacks[] = 'before validation';
            })
            ->afterFormValidated(function () use (&$callbacks): void {
                $callbacks[] = 'after validation';
            })
            ->before(function () use (&$callbacks): void {
                $callbacks[] = 'before';
            })
            ->after(function () use (&$callbacks): void {
                $callbacks[] = 'after';
            });
    }, during: function () use ($permitted, &$callbacks): void {
        $component = livewire(PostsTable::class)
            ->call('mountTableAction', 'arguments', null, ['context' => 'mounted', 'permitted' => true])
            ->call('callMountedTableAction', ['permitted' => $permitted, 'payload' => 'submitted']);

        if ($permitted) {
            $component->assertDispatched('arguments-called', arguments: ['context' => 'mounted', 'permitted' => true, 'payload' => 'submitted']);
            expect($callbacks)->toBe(['before validation', 'after validation', 'before', 'after']);
        } else {
            $component->assertNotDispatched('arguments-called');
            expect($callbacks)->toBe([]);

            $component->assertTableActionMounted('arguments')
                ->call('callMountedTableAction', ['payload' => 'retry'])
                ->assertDispatched('arguments-called', arguments: ['context' => 'mounted', 'permitted' => true, 'payload' => 'retry']);
        }
    });
})->with(['authorize', 'visible', 'hidden', 'disabled'])->with([false, true]);

it('restores table action arguments when a call does not complete', function (string $outcome): void {
    Action::configureUsing(
        static fn (Action $action) => $action
            ->authorize(static function (array $arguments): bool {
                if (($arguments['outcome'] ?? null) === 'authorization exception') {
                    throw new RuntimeException('Authorization failed');
                }

                return ($arguments['outcome'] ?? null) !== 'denied';
            })
            ->before(static function (Action $action, array $arguments): void {
                match ($arguments['outcome'] ?? null) {
                    'halt' => $action->halt(),
                    'cancel' => $action->cancel(),
                    'validation' => throw ValidationException::withMessages(['value' => 'Invalid']),
                    default => throw new RuntimeException('Callback failed'),
                };
            }),
        during: function () use ($outcome): void {
            $component = livewire(PostsTable::class)
                ->call('mountTableAction', 'arguments', null, ['context' => 'mounted']);
            $action = $component->instance()->getMountedTableAction();

            $callAction = fn () => $component->instance()->callMountedTableAction(['outcome' => $outcome]);

            if ($outcome === 'validation') {
                expect($callAction)->toThrow(ValidationException::class);
            } elseif (in_array($outcome, ['authorization exception', 'exception'], true)) {
                expect($callAction)->toThrow(RuntimeException::class, $outcome === 'authorization exception' ? 'Authorization failed' : 'Callback failed');
            } else {
                $callAction();
            }

            expect($action->getArguments())->toBe(['context' => 'mounted']);
        },
    );
})->with(['denied', 'authorization exception', 'halt', 'cancel', 'validation', 'exception']);

it('can call an action with arguments', function () {
    livewire(PostsTable::class)
        ->callTableAction('arguments', arguments: [
            'payload' => $payload = Str::random(),
        ])
        ->assertDispatched('arguments-called', arguments: [
            'payload' => $payload,
        ]);
});

it('can call an action and halt', function () {
    livewire(PostsTable::class)
        ->callTableAction('halt')
        ->assertDispatched('halt-called')
        ->assertTableActionHalted('halt');
});

it('can hide an action', function () {
    $post = Post::factory()->create();

    livewire(PostsTable::class)
        ->assertTableActionVisible('visible')
        ->assertTableActionHidden('hidden')
        ->assertTableActionVisible('groupedWithVisibleGroupCondition', $post)
        ->assertTableActionHidden('groupedWithHiddenGroupCondition', $post);
});

it('can disable an action', function () {
    livewire(PostsTable::class)
        ->assertTableActionEnabled('enabled')
        ->assertTableActionDisabled('disabled');
});

it('can have an icon', function () {
    livewire(PostsTable::class)
        ->assertTableActionHasIcon('hasIcon', 'heroicon-m-pencil-square')
        ->assertTableActionDoesNotHaveIcon('hasIcon', 'heroicon-m-trash');
});

it('can have a label', function () {
    livewire(PostsTable::class)
        ->assertTableActionHasLabel('hasLabel', 'My Action')
        ->assertTableActionDoesNotHaveLabel('hasLabel', 'My Other Action');
});

it('can have a color', function () {
    livewire(PostsTable::class)
        ->assertTableActionHasColor('hasColor', 'primary')
        ->assertTableActionDoesNotHaveColor('hasColor', 'gray');
});

it('can have a URL', function () {
    livewire(PostsTable::class)
        ->assertTableActionHasUrl('url', 'https://filamentphp.com')
        ->assertTableActionDoesNotHaveUrl('url', 'https://google.com');
});

it('can open a URL in a new tab', function () {
    livewire(PostsTable::class)
        ->assertTableActionShouldOpenUrlInNewTab('urlInNewTab')
        ->assertTableActionShouldNotOpenUrlInNewTab('urlNotInNewTab');
});

it('can state whether a table action exists', function () {
    livewire(PostsTable::class)
        ->assertTableActionExists('exists')
        ->assertTableActionDoesNotExist('doesNotExist');
});

it('can state whether table actions exist in order', function () {
    livewire(PostsTable::class)
        ->assertTableActionsExistInOrder(['edit', 'delete'])
        ->assertTableHeaderActionsExistInOrder(['exists', 'existsInOrder'])
        ->assertTableEmptyStateActionsExistInOrder(['emptyExists', 'emptyExistsInOrder']);
});

it('can state whether a table action exists with a given configuration', function () {
    livewire(PostsTable::class)
        ->assertTableActionExists('attachMultiple', fn (AttachAction $action) => $action->isMultiple())
        ->assertTableActionDoesNotExist(AttachAction::class, fn (AttachAction $action) => $action->isMultiple());
});

it('only restores available table action chains and their forms', function (string $restriction, array $mountedActions): void {
    $component = livewire(RestoredTableActions::class, ['restriction' => $restriction])
        ->set('mountedTableActions', $mountedActions)
        ->call('$refresh');

    expect($component->instance()->getMountedTableAction() !== null)->toBe($restriction === '');

    if (($restriction === '') && (count($mountedActions) > 1)) {
        $component->call('callMountedTableAction')->assertDispatched('restored-table-child-called')
            ->assertSet('mountedTableActions', []);
    }

    if ($restriction !== '') {
        $component->assertDontSee('Table restoration secret')
            ->call('callMountedTableAction')->assertNotDispatched('restored-table-child-called')
            ->assertSet('mountedTableActions', []);

        expect($component->instance()->getForm('mountedTableActionForm'))->toBeNull();
    }
})->with(['', 'hidden', 'invisible', 'disabled', 'unauthorized'])->with([
    'root' => [['restricted']],
    'nested' => [['restricted', 'child']],
    'sparse nested' => [[1 => 'restricted', 2 => 'child']],
]);

it('preserves parent edits when mounting an unavailable table child', function (string $actionName): void {
    livewire(RestoredTableActions::class)
        ->mountTableAction('restricted')
        ->setTableActionData(['value' => 'edited value'])
        ->call('mountTableAction', $actionName)
        ->call('$refresh')
        ->assertSet('mountedTableActions', ['restricted'])
        ->assertTableActionDataSet(['value' => 'edited value']);
})->with(['missing', 'unavailable']);

it('can replicate a record', function () {
    $post = Post::factory()->create();

    livewire(PostsTable::class)
        ->assertTableActionExists('replicate')
        ->callTableAction('replicate', $post)
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    assertDatabaseHas('posts', [
        'title' => $post->title . ' (Copy)',
    ]);
});

class FreshTableRecordActions extends PostsTable
{
    public string $authorizedAction = 'update';

    public int $queryPermission = 1;

    public ?int $excludedPostId = null;

    public ?int $deniedPostId = null;

    public string $unavailableAction = '';

    public array $submissionEvents = [];

    public function table(Table $table): Table
    {
        $makeAction = fn (string $name): Action => Action::make($name)
            ->authorize(($this->authorizedAction === $name) ? 'update' : true)
            ->disabled(fn (): bool => $this->unavailableAction === $name)
            ->form([
                TextInput::make('title')->required()
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $this->submissionEvents[] = 'validation';
                    }),
                TextInput::make('requiredValue')->required()->dehydrated(false),
                Group::make([TextInput::make('seo_title')])->relationship('metadata'),
            ])
            ->fillForm(function (Post $record): array {
                $this->dispatch('fresh-record-filled');

                return ['title' => $record->title, 'requiredValue' => 'Ready'];
            })
            ->beforeFormValidated(function (): void {
                $this->submissionEvents[] = 'before validation';
            })
            ->afterFormValidated(function (): void {
                $this->submissionEvents[] = 'after validation';
            })
            ->before(function (): void {
                $this->submissionEvents[] = 'before';
            })
            ->action(function (Post $record, array $data): void {
                $this->submissionEvents[] = 'handler';
                $record->update(['title' => $data['title']]);
                $this->dispatch('fresh-record-updated', recordKey: $record->getKey(), queryPermission: (int) $record->query_permission);
            })
            ->after(function (): void {
                $this->submissionEvents[] = 'after';
            });

        return parent::table($table)
            ->query(fn (): Builder => Post::query()
                ->select('posts.*')
                ->selectRaw('case when posts.id = ? then 0 else ? end as query_permission', [$this->deniedPostId, $this->queryPermission])
                ->when($this->excludedPostId, fn (Builder $query): Builder => $query->where('posts.id', '!=', $this->excludedPostId)))
            ->actions([
                $makeAction('update')->extraModalFooterActions([$makeAction('child'), $makeAction('alternative')]),
                $makeAction('alternative')->extraModalFooterActions([$makeAction('child')]),
                Action::make('replace')
                    ->requiresConfirmation()
                    ->action(fn (array $arguments) => $this->replaceMountedTableAction('update', $arguments['record'])),
            ]);
    }
}

class FreshTableRecordPolicy
{
    public function update(User $user, Post $record): bool
    {
        return $record->is_published && ($record->query_permission > 0);
    }
}

class ArgumentAuthorizedTable extends PostsTable
{
    public int $allowedPostId;

    public function table(Table $table): Table
    {
        return parent::table($table)->actions([
            Action::make('updateTarget')
                ->requiresConfirmation()
                ->authorize(fn (array $arguments): bool => ($arguments['target'] ?? $this->allowedPostId) === $this->allowedPostId)
                ->action(static fn (array $arguments) => Post::findOrFail($arguments['target'])->update(['title' => 'Updated'])),
        ]);
    }
}

class RestoredTableActions extends PostsTable
{
    public string $restriction = '';

    public function table(Table $table): Table
    {
        return parent::table($table)->headerActions([
            Action::make('restricted')
                ->modalDescription('Table restoration secret')
                ->hidden(fn (): bool => $this->restriction === 'hidden')
                ->visible(fn (): bool => $this->restriction !== 'invisible')
                ->disabled(fn (): bool => $this->restriction === 'disabled')
                ->authorize(fn (): bool => $this->restriction !== 'unauthorized')
                ->form([TextInput::make('value')])
                ->extraModalFooterActions([
                    Action::make('unavailable')->disabled(),
                    Action::make('child')
                        ->requiresConfirmation()
                        ->disabled(fn (): bool => $this->restriction === 'completed')
                        ->cancelParentActions()
                        ->action(function (): void {
                            $this->restriction = 'completed';
                            $this->dispatch('restored-table-child-called');
                        }),
                ]),
        ]);
    }
}
