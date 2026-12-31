<?php

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\TicketMessage;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Policies\DepartmentPolicy;
use Filament\Tests\Fixtures\Policies\TicketPolicy;
use Filament\Tests\Fixtures\Resources\Posts\Pages\ListPosts;
use Filament\Tests\Fixtures\Resources\Posts\Pages\ListPostsWithCustomFiltersRemoveAllAction;
use Filament\Tests\Fixtures\Resources\Posts\Pages\ListPostsWithDisabledEditAction;
use Filament\Tests\Fixtures\Resources\Posts\Pages\ListPostsWithTabs;
use Filament\Tests\Fixtures\Resources\Posts\PostResource;
use Filament\Tests\Fixtures\Resources\TicketMessages\TicketMessageResource;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\ListTickets;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\ListTicketsWithRelationshipInViewAction;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\ListTicketsWithRelationshipSavedInViewAction;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\ListTicketsWithRelationshipSaveOptInInViewAction;
use Filament\Tests\Fixtures\Resources\Tickets\TicketResource;
use Filament\Tests\Fixtures\Resources\Users\UserResource;
use Filament\Tests\Panels\Resources\TestCase;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Filament\Tests\livewire;
use function Pest\Laravel\assertSoftDeleted;

uses(TestCase::class);

it('can render posts page', function (): void {
    $this->get(PostResource::getUrl('index'))
        ->assertSuccessful();
});

it('can render users page', function (): void {
    $this->get(UserResource::getUrl('index'))
        ->assertSuccessful();
});

it('can list posts', function (): void {
    $posts = Post::factory()->count(10)->create();

    livewire(ListPosts::class)
        ->assertCanSeeTableRecords($posts);
});

describe('linked resource page actions', function (): void {
    it('does not mount URL-only actions directly or through default action URLs', function (string $name, bool $fromUrl): void {
        $post = Post::factory()->create();
        $context = ($name === 'create') ? [] : ['table' => true, 'recordKey' => (string) $post->getKey()];

        if ($fromUrl) {
            Livewire::withQueryParams(($name === 'create')
                ? ['action' => $name]
                : ['tableAction' => $name, 'tableActionRecord' => (string) $post->getKey()]);
        }

        $component = livewire(ListPosts::class);
        $action = ($name === 'create') ? $name : TestAction::make($name)->table($post);

        $component->assertActionHasUrl($action, PostResource::getUrl($name, ($name === 'create') ? [] : ['record' => $post]));

        if ($fromUrl) {
            $component->call('mountDefaultActions');
        } else {
            $component->call('mountAction', $name, [], $context);
        }

        $component->assertActionNotMounted();
    })->with(['create', 'view', 'edit'])->with([false, true]);

    it('does not restore or submit URL-only actions from hydrated state', function (string $name, string $actionClass): void {
        $post = Post::factory()->create(['title' => 'Original title']);

        $actionClass::configureUsing(
            static fn (Action $action) => $action->after(static fn ($livewire) => $livewire->dispatch('linked-action-called')),
            during: static function () use ($name, $post): void {
                $component = livewire(ListPosts::class)
                    ->set('mountedActions', [[
                        'name' => $name,
                        'arguments' => [],
                        'context' => ($name === 'create') ? [] : ['table' => true, 'recordKey' => (string) $post->getKey()],
                        'data' => ['title' => 'Submitted title', 'author_id' => $post->author_id, 'rating' => 4],
                    ]])
                    ->call('callMountedAction')
                    ->assertHasNoActionErrors()
                    ->assertNotDispatched('linked-action-called')
                    ->assertActionNotMounted();

                expect($component->instance()->getSchemaComponent('mountedActionSchema0.title'))->toBeNull();
            },
        );

        expect(Post::query()->count())->toBe(1)
            ->and($post->fresh()->title)->toBe('Original title');
    })->with([
        ['create', CreateAction::class],
        ['view', ViewAction::class],
        ['edit', EditAction::class],
    ]);

    it('can mount and submit actions with explicit modal or Livewire click handling', function (string $name, string $actionClass, bool $useModal): void {
        $post = Post::factory()->create(['title' => 'Original title']);

        $actionClass::configureUsing(
            static fn (Action $action) => $action
                ->when($useModal, static fn (Action $action) => $action->modal(), static fn (Action $action) => $action->livewireClickHandlerEnabled())
                ->beforeFormFilled(static fn ($livewire) => $livewire->dispatch('linked-action-filled'))
                ->after(static fn ($livewire) => $livewire->dispatch('linked-action-called')),
            during: static function () use ($name, $post, $useModal): void {
                $action = ($name === 'create') ? $name : TestAction::make($name)->table($post);
                $component = livewire(ListPosts::class);

                if ($useModal) {
                    $component->assertActionExists($action, checkActionUsing: static fn (Action $action): bool => $action->getUrl() === null);
                } else {
                    $component->assertActionHasUrl($action, PostResource::getUrl($name, ($name === 'create') ? [] : ['record' => $post]));
                }

                $component->mountAction($action)
                    ->assertActionMounted($action)
                    ->assertDispatched('linked-action-filled')
                    ->fillForm(['title' => 'Submitted title', 'author_id' => $post->author_id, 'rating' => 4])
                    ->call('callMountedAction')
                    ->assertHasNoActionErrors()
                    ->assertDispatched('linked-action-called');
            },
        );

        expect(Post::query()->count())->toBe(($name === 'create') ? 2 : 1)
            ->and($post->fresh()->title)->toBe(($name === 'edit') ? 'Submitted title' : 'Original title');

        if ($name === 'create') {
            expect(Post::query()->latest('id')->first()->title)->toBe('Submitted title');
        }
    })->with([
        ['create', CreateAction::class],
        ['view', ViewAction::class],
        ['edit', EditAction::class],
    ])->with([true, false]);
});

it('does not discover unmounted action schemas through pagination hooks', function (string $schemaName, string $pageName): void {
    $component = livewire(ListPosts::class)
        ->call('setPage', $schemaName, $pageName);

    expect($component->instance()->discoveredSchemaNames)->not->toContain($schemaName)
        ->and($component->instance()->getSchemaComponent("{$schemaName}.title"))->toBeNull();
})->with(['form', 'infolist'])->with(['interactsWithSchemas', 'interacts_with_schemas']);

it('does not expose an unmounted action form as a standalone schema', function (): void {
    $component = livewire(ListPosts::class)
        ->call('partiallyRenderSchemaComponent', 'form.title');

    expect($component->instance()->discoveredSchemaNames)->not->toContain('form')
        ->and($component->instance()->getSchemaComponent('form.title'))->toBeNull();
});

it('exposes authorized action schemas without registering standalone forms', function (string $action): void {
    $post = Post::factory()->create();

    Action::configureUsing(
        static fn (Action $action) => $action->modal(),
        during: static function () use ($action, $post): void {
            $component = livewire(ListPosts::class)
                ->call('mountAction', $action, [], ($action === 'create') ? [] : ['table' => true, 'recordKey' => (string) $post->getKey()])
                ->assertSet('mountedActions.0.name', $action)
                ->call('partiallyRenderSchemaComponent', 'mountedActionSchema0.title');

            expect($component->instance()->getSchemaComponent('mountedActionSchema0.title'))->not->toBeNull()
                ->and($component->instance()->discoveredSchemaNames)->not->toContain('form', 'infolist')
                ->and($component->instance()->getSchemaComponent('form.title'))->toBeNull()
                ->and($component->instance()->getSchemaComponent('infolist.title'))->toBeNull();
        },
    );
})->with(['create', 'edit', 'view']);

it('uses no-panel filters without changing default queries or pagination updates', function (): void {
    $published = Post::factory()->create(['is_published' => true]);
    $draft = Post::factory()->create(['is_published' => false]);

    livewire(ListPostsWithTabs::class)
        ->assertSet('activeTab', 'published')
        ->assertSeeHtml('role="group"')
        ->assertDontSeeHtml('role="tabpanel"')
        ->assertCanSeeTableRecords([$published])
        ->assertCanNotSeeTableRecords([$draft])
        ->call('setPage', 2)
        ->set('activeTab', 'draft')
        ->assertSet('paginators.page', 1)
        ->assertCanSeeTableRecords([$draft])
        ->assertCanNotSeeTableRecords([$published]);
});

it('does not persist the active tab by default', function (): void {
    $sessionKey = livewire(ListPostsWithTabs::class)->instance()->getActiveTabSessionKey();
    session()->put($sessionKey, 'draft');

    livewire(ListPostsWithTabs::class)
        ->assertSet('activeTab', 'published')
        ->set('activeTab', 'published');

    expect(session()->get($sessionKey))->toBe('draft');
});

it('restores the active tab before configuring the table', function (): void {
    $published = Post::factory()->create(['is_published' => true]);
    $draft = Post::factory()->create(['is_published' => false]);

    livewire(ListPostsWithPersistedTab::class)
        ->call('setPage', 2)
        ->set('activeTab', 'draft')
        ->assertSet('paginators.page', 1);

    livewire(ListPostsWithPersistedTab::class)
        ->assertSet('activeTab', 'draft')
        ->assertTableColumnVisible('draft')
        ->assertCanSeeTableRecords([$draft])
        ->assertCanNotSeeTableRecords([$published]);
});

it('only replaces the persisted tab with a valid selection', function (): void {
    livewire(ListPostsWithPersistedTab::class)->set('activeTab', 'draft');

    Livewire::withQueryParams(['tab' => '0.0'])->test(ListPostsWithPersistedTab::class)
        ->assertSet('activeTab', 'draft');

    Livewire::withQueryParams(['tab' => null])->test(ListPostsWithPersistedTab::class)
        ->assertSet('activeTab', '', strict: true);

    Livewire::withQueryParams(['tab' => '0'])->test(ListPostsWithPersistedTab::class)
        ->assertSet('activeTab', '0')
        ->set('activeTab', 'missing')
        ->assertSet('activeTab', '0');

    Livewire::withQueryParams([])->test(ListPostsWithPersistedTab::class)
        ->assertSet('activeTab', '0');
});

it('can select and restore a tab with an empty key', function (): void {
    livewire(ListPostsWithPersistedTab::class)
        ->set('activeTab', 'draft')
        ->set('activeTab', null)
        ->assertSet('activeTab', null, strict: true);

    livewire(ListPostsWithPersistedTab::class)->assertSet('activeTab', '', strict: true);
});

it('uses the current default when there is no valid persisted tab', function (): void {
    $page = livewire(ListPostsWithPersistedTab::class)->assertSet('activeTab', 'published');

    livewire(ListPostsWithPersistedTab::class, ['defaultTab' => 'draft'])->assertSet('activeTab', 'draft');

    session()->put($page->instance()->getActiveTabSessionKey(), 'removed');

    livewire(ListPostsWithPersistedTab::class)->assertSet('activeTab', 'published');
});

it('does not overwrite the persisted tab when a widget mounts the table page', function (): void {
    Post::factory()->create(['is_published' => false]);
    Post::factory(2)->create(['is_published' => true]);

    livewire(ListPostsWithPersistedTab::class)->set('activeTab', 'draft');

    request()->headers->set('X-Livewire', 'true');
    request()->headers->set('Referer', PostResource::getUrl('index', ['tab' => 'published']));
    $widget = app(PostTableWidget::class);
    $widget->activeTab = 'draft';

    expect($widget->getPostCount())->toBe(1);

    livewire(ListPostsWithPersistedTab::class)->assertSet('activeTab', 'draft');
});

it('keeps the persisted active tab separate for each tenant', function (): void {
    $tenant = Team::factory()->create();
    Filament::setTenant($tenant, isQuiet: true);
    livewire(ListPostsWithPersistedTab::class)->set('activeTab', 'draft');

    Filament::setTenant(Team::factory()->create(), isQuiet: true);
    livewire(ListPostsWithPersistedTab::class)->assertSet('activeTab', 'published');

    Filament::setTenant($tenant, isQuiet: true);
    livewire(ListPostsWithPersistedTab::class)->assertSet('activeTab', 'draft');
    Filament::setTenant(null);
});

it('deselects all records when the active tab changes', function (bool $shouldDeselectAllRecordsWhenFiltered): void {
    Table::configureUsing(
        static fn (Table $table): Table => $table->deselectAllRecordsWhenFiltered($shouldDeselectAllRecordsWhenFiltered),
        during: static function (): void {
            livewire(ListPostsWithTabs::class)
                ->assertNotDispatched('deselectAllTableRecords')
                ->set('activeTab', 'draft')
                ->assertDispatched('deselectAllTableRecords');
        },
    );
})->with([
    'when `deselectAllRecordsWhenFiltered()` is `true`' => true,
    'even when `deselectAllRecordsWhenFiltered()` is `false`' => false,
]);

it('can render post titles', function (): void {
    Post::factory()->count(10)->create();

    livewire(ListPosts::class)
        ->assertCanRenderTableColumn('title');
});

it('can render post authors', function (): void {
    Post::factory()->count(10)->create();

    livewire(ListPosts::class)
        ->assertCanRenderTableColumn('author.name');
});

it('can sort posts by title', function (): void {
    Post::factory()->count(10)->create();

    $sortedAsc = Post::query()->orderBy('title')->orderBy('id')->get();
    $sortedDesc = Post::query()->orderByDesc('title')->orderBy('id')->get();

    livewire(ListPosts::class)
        ->sortTable('title')
        ->assertCanSeeTableRecords($sortedAsc, inOrder: true)
        ->sortTable('title', 'desc')
        ->assertCanSeeTableRecords($sortedDesc, inOrder: true);
});

it('can sort posts by author', function (): void {
    Post::factory()->count(10)->create();

    $sortedAsc = Post::query()
        ->orderBy(
            User::query()
                ->select('name')
                ->whereColumn('users.id', 'posts.author_id')
                ->limit(1),
        )
        ->orderBy('posts.id')
        ->get();

    $sortedDesc = Post::query()
        ->orderByDesc(
            User::query()
                ->select('name')
                ->whereColumn('users.id', 'posts.author_id')
                ->limit(1),
        )
        ->orderBy('posts.id')
        ->get();

    livewire(ListPosts::class)
        ->sortTable('author.name')
        ->assertCanSeeTableRecords($sortedAsc, inOrder: true)
        ->sortTable('author.name', 'desc')
        ->assertCanSeeTableRecords($sortedDesc, inOrder: true);
});

it('can sort posts with default sort key', function (): void {
    Post::factory()->count(10)->create(['title' => 'Lorem Ipsum']);

    $sortedAsc = Post::query()->orderBy('title')->orderBy('id')->get();
    $sortedDesc = Post::query()->orderByDesc('title')->orderByDesc('id')->get();

    livewire(ListPosts::class)
        ->sortTable('title')
        ->assertCanSeeTableRecords($sortedAsc, inOrder: true)
        ->sortTable('title', 'desc')
        ->assertCanSeeTableRecords($sortedDesc, inOrder: true);
});

it('can search posts by title', function (): void {
    $posts = Post::factory()->count(10)->create();

    $title = $posts->first()->title;

    livewire(ListPosts::class)
        ->searchTable($title)
        ->assertCanSeeTableRecords($posts->where('title', $title))
        ->assertCanNotSeeTableRecords($posts->where('title', '!=', $title));
});

it('can search posts by author', function (): void {
    $posts = Post::factory()->count(10)->create();

    $author = $posts->first()->author->name;

    livewire(ListPosts::class)
        ->searchTable($author)
        ->assertCanSeeTableRecords($posts->where('author.name', $author))
        ->assertCanNotSeeTableRecords($posts->where('author.name', '!=', $author));
});

it('can filter posts by `is_published`', function (): void {
    $posts = Post::factory()->count(10)->create();

    livewire(ListPosts::class)
        ->assertCanSeeTableRecords($posts)
        ->filterTable('is_published')
        ->assertDontSee('Clear filters')
        ->assertCanSeeTableRecords($posts->where('is_published', true))
        ->assertCanNotSeeTableRecords($posts->where('is_published', false));
});

it('can customize the `filtersRemoveAllAction()` for resource tables', function (): void {
    $posts = Post::factory()->count(10)->create();

    livewire(ListPostsWithCustomFiltersRemoveAllAction::class)
        ->filterTable('is_published')
        ->assertSee('Clear filters')
        ->assertCanNotSeeTableRecords($posts->where('is_published', false));
});

it('can delete posts', function (): void {
    $post = Post::factory()->create();

    livewire(ListPosts::class)
        ->callTableAction(DeleteAction::class, $post);

    assertSoftDeleted($post);
});

it('can bulk delete posts', function (): void {
    $posts = Post::factory()->count(10)->create();

    livewire(ListPosts::class)
        ->callTableBulkAction(DeleteBulkAction::class, $posts);

    foreach ($posts as $post) {
        assertSoftDeleted($post);
    }
});

test('table actions will not interfere with database transactions on an error', function (): void {
    $post = Post::factory()->create();

    $transactionLevel = DB::transactionLevel();

    try {
        livewire(ListPosts::class)
            ->callTableAction('randomize_title', $post);
    } catch (Exception) {
        // Inspect the transaction level after the action exception is handled.
    }

    expect(DB::transactionLevel())
        ->toBe($transactionLevel);
});

it('can render ticket messages page without a policy', function (): void {
    TicketMessage::factory(10)
        ->create();

    $this->get(TicketMessageResource::getUrl('index'))
        ->assertSuccessful();
});

it('can render tickets page if the policy `viewAny()` returns `true`', function (): void {
    Ticket::factory(10)
        ->create();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);

    $this->get(TicketResource::getUrl('index'))
        ->assertSuccessful();
});

it('can render tickets page if the policy `viewAny()` returns an allowed response', function (): void {
    Ticket::factory(10)
        ->create();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): Response => Response::allow());

    $this->get(TicketResource::getUrl('index'))
        ->assertSuccessful();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('does not render ticket messages page without a policy if authorization is strict', function (): void {
    Filament::getCurrentOrDefaultPanel()->strictAuthorization();

    TicketMessage::factory(10)
        ->create();

    $this->get(TicketMessageResource::getUrl('index'))
        ->assertServerError();

    Filament::getCurrentOrDefaultPanel()->strictAuthorization(false);
});

it('does not render tickets page if the policy `viewAny()` returns `false`', function (): void {
    Ticket::factory(10)
        ->create();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => false);

    $this->get(TicketResource::getUrl('index'))
        ->assertForbidden();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('does not render tickets page if the policy `viewAny()` returns a denied response', function (): void {
    Ticket::factory(10)
        ->create();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): Response => Response::deny());

    $this->get(TicketResource::getUrl('index'))
        ->assertForbidden();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

describe('editable column authorization', function (): void {
    afterEach(function (): void {
        Filament::getCurrentOrDefaultPanel()->strictAuthorization(false);

        app()->bind(TicketPolicy::class . '::update', fn (): bool => true);
    });

    it('does not automatically authorize resource editable columns, even in strict mode', function (bool $isAuthorizationStrict): void {
        Filament::getCurrentOrDefaultPanel()->strictAuthorization($isAuthorizationStrict);

        $ticket = Ticket::factory()->create();

        app()->bind(TicketPolicy::class . '::update', fn (): bool => false);

        livewire(ListTicketsWithEditableColumns::class)
            ->assertTableColumnEnabled('is_open', $ticket)
            ->call('updateTableColumnState', 'is_open', (string) $ticket->getKey(), true)
            ->assertReturned(true);
    })->with([false, true]);

    it('can opt resource editable columns into authorization globally using `configureUsing()`', function (bool $isAuthorizationStrict): void {
        Filament::getCurrentOrDefaultPanel()->strictAuthorization($isAuthorizationStrict);

        $ticket = Ticket::factory()->create();

        app()->bind(TicketPolicy::class . '::update', fn (): bool => false);

        ToggleColumn::configureUsing(
            fn (ToggleColumn $column) => $column->authorize(),
            during: function () use ($ticket): void {
                livewire(ListTicketsWithEditableColumns::class)
                    ->assertTableColumnDisabled('is_open', $ticket)
                    ->assertTableColumnEnabled('is_open_always_authorized', $ticket)
                    ->call('updateTableColumnState', 'is_open', (string) $ticket->getKey(), true)
                    ->assertReturned(['error' => __('filament-tables::table.columns.editable.unavailable')]);
            },
        );
    })->with([false, true]);
});

it('re-authorizes resource access on Livewire updates after the initial mount', function (): void {
    Ticket::factory(10)
        ->create();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);

    $component = livewire(ListTickets::class);

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => false);

    $component
        ->set('tableSearch', 'foo')
        ->assertStatus(403);

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('re-authorizes resource access on Livewire updates when the policy returns a denied response after mount', function (): void {
    Ticket::factory(10)
        ->create();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): Response => Response::allow());

    $component = livewire(ListTickets::class);

    app()->bind(TicketPolicy::class . '::viewAny', fn (): Response => Response::deny());

    $component
        ->set('tableSearch', 'foo')
        ->assertStatus(403);

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('re-authorizes custom page access before Livewire interactions after mount', function (Closure $interact): void {
    $post = Post::factory()->create();
    Gate::define('access-list-posts', fn (): bool => true);

    $component = livewire(ListPostsWithPageAuthorization::class)
        ->assertSuccessful();

    Gate::define('access-list-posts', fn (): Response => Response::denyAsNotFound());

    $interact($component, $post)->assertNotFound();

    expect($post->fresh()->trashed())->toBeFalse();
})->with([
    'search' => [fn (Testable $component): Testable => $component->set('tableSearch', 'changed search')],
    'pagination' => [fn (Testable $component): Testable => $component->call('setPage', 2)],
    'action' => [fn (Testable $component, Post $post): Testable => $component->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $post->getKey()])],
    'polling' => [fn (Testable $component): Testable => $component->call('$refresh')],
]);

it('runs custom page authorization once on mount and each authorized hydration', function (): void {
    $authorizationCount = 0;
    Gate::define('access-list-posts', function () use (&$authorizationCount): bool {
        $authorizationCount++;

        return true;
    });

    $matchingPost = Post::factory()->create(['title' => 'Matching title']);
    $otherPost = Post::factory()->create(['title' => 'Other title']);

    $component = livewire(ListPostsWithPageAuthorization::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$matchingPost, $otherPost]);

    expect($authorizationCount)->toBe(1);

    $component
        ->set('tableSearch', 'Matching title')
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$matchingPost])
        ->assertCanNotSeeTableRecords([$otherPost]);

    expect($authorizationCount)->toBe(2);

    $component->call('$refresh')->assertSuccessful();

    expect($authorizationCount)->toBe(3);
});

it('does not save relationships when a view-only user calls the `ViewAction`', function (string $pageClass): void {
    $ticket = Ticket::factory()->create();
    $originalDepartment = Department::factory()->create();
    $forgedDepartment = Department::factory()->create();
    $ticket->departments()->attach($originalDepartment);

    app()->bind(TicketPolicy::class . '::view', fn (): bool => true);
    app()->bind(TicketPolicy::class . '::update', fn (): bool => false);

    expect(TicketResource::canView($ticket))->toBeTrue()
        ->and(TicketResource::canEdit($ticket))->toBeFalse();

    ViewAction::configureUsing(
        static fn (ViewAction $action) => $action->modal(),
        during: static function () use ($pageClass, $ticket, $forgedDepartment): void {
            livewire($pageClass)
                ->call('mountAction', 'view', [], ['table' => true, 'recordKey' => (string) $ticket->getKey()])
                ->assertActionMounted(TestAction::make('view')->table($ticket))
                ->set('mountedActions.0.data.departments', [$forgedDepartment->getKey()])
                ->call('callMountedAction');
        },
    );

    expect($ticket->fresh()->departments()->pluck('departments.id')->all())->toBe([$originalDepartment->getKey()]);
})->with([
    'default relationship saving' => ListTicketsWithRelationshipInViewAction::class,
    'relationship saving opted in while disabled' => ListTicketsWithRelationshipSaveOptInInViewAction::class,
    'relationship saved explicitly' => ListTicketsWithRelationshipSavedInViewAction::class,
]);

it('does not save forged field or relationship state when an `EditAction` schema is disabled', function (bool $isPublished): void {
    $originalAuthor = User::factory()->create();
    $submittedAuthor = User::factory()->create();
    $post = Post::factory()->create([
        'title' => 'Original title',
        'is_published' => $isPublished,
        'author_id' => $originalAuthor->getKey(),
    ]);

    EditAction::configureUsing(
        static fn (EditAction $action) => $action->modal(),
        during: static function () use ($post, $submittedAuthor): void {
            livewire(ListPostsWithDisabledEditAction::class)
                ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => (string) $post->getKey()])
                ->assertActionMounted(TestAction::make('edit')->table($post))
                ->set('mountedActions.0.data.title', 'Changed title')
                ->set('mountedActions.0.data.author_id', $submittedAuthor->getKey())
                ->call('callMountedAction');
        },
    );

    expect($post->fresh())
        ->title->toBe($isPublished ? 'Original title' : 'Changed title')
        ->author_id->toBe(($isPublished ? $originalAuthor : $submittedAuthor)->getKey());
})->with([
    'disabled schema' => true,
    'enabled schema' => false,
]);

it('authorizes `CreateAction` using its model', function (bool $isCrossModel, bool $ownerAllowed, bool $actionAllowed, ?bool $authorization, bool $expectedAllowed): void {
    $ownerResponse = $ownerAllowed ? Response::allow('Owner grant.') : Response::deny('Owner denial.');
    $actionResponse = $actionAllowed ? Response::allow('Action grant.') : Response::denyAsNotFound('Action denial.', 'action-denied');
    app()->bind(TicketPolicy::class . '::create', static fn (): Response => $ownerResponse);
    app()->bind(DepartmentPolicy::class . '::create', static fn (): Response => $actionResponse);

    CreateAction::configureUsing(
        static fn (CreateAction $action) => $action
            ->model(static fn (): string => $isCrossModel ? Department::class : Ticket::class)
            ->livewireClickHandlerEnabled()
            ->authorize($authorization),
        during: function () use ($isCrossModel, $authorization, $expectedAllowed, $ownerResponse, $actionResponse): void {
            $component = livewire(ListTickets::class)
                ->{$expectedAllowed ? 'assertActionVisible' : 'assertActionHidden'}('create');
            $action = $component->instance()->getAction('create');

            expect($action->getUrl())->toBe($isCrossModel ? null : TicketResource::getUrl('create'));

            if ($authorization === null) {
                expect($action->getAuthorizationResponse())->toBe($isCrossModel ? $actionResponse : $ownerResponse);
            }

            $component->mountAction('create')
                ->{$expectedAllowed ? 'assertActionMounted' : 'assertActionNotMounted'}();
        },
    );
})->with([
    'cross-model denial overrides owner grant' => [true, true, false, null, false],
    'cross-model grant overrides owner denial' => [true, false, true, null, true],
    'same-model grant' => [false, true, false, null, true],
    'same-model denial' => [false, false, true, null, false],
    'explicit grant overrides default denial' => [true, false, false, true, true],
    'explicit denial overrides default grant' => [true, true, true, false, false],
]);

it('preserves resource create authorization overrides only for the resource model', function (bool $isCrossModel): void {
    CreateAction::configureUsing(
        static fn (CreateAction $action) => $action->model($isCrossModel ? Department::class : Ticket::class),
        during: function () use ($isCrossModel): void {
            livewire(ListTicketsWithCreateAuthorization::class)
                ->{$isCrossModel ? 'assertActionVisible' : 'assertActionHidden'}('create');
        },
    );
})->with([false, true]);

it('uses action Gate semantics for cross-model create authorization without a policy', function (?bool $gateResult): void {
    if ($gateResult !== null) {
        Gate::define('create', static fn (User $user, string $model): bool => ($model === TicketMessage::class) && $gateResult);
    }

    CreateAction::configureUsing(
        static fn (CreateAction $action) => $action->model(TicketMessage::class),
        during: function () use ($gateResult): void {
            livewire(ListTickets::class)
                ->{$gateResult ? 'assertActionVisible' : 'assertActionHidden'}('create')
                ->mountAction('create')
                ->{$gateResult ? 'assertActionMounted' : 'assertActionNotMounted'}();
        },
    );
})->with([null, false, true]);

it('renders actions based on policy', function (string $action, string $policyMethod, bool | Response $policyResult, bool $isVisible, bool $isSoftDeleted = false, bool $isTableAction = false, bool $isBulkAction = false): void {
    app()->bind(TicketPolicy::class . '::' . $policyMethod, fn (): bool | Response => $policyResult);

    if ($isTableAction) {
        $ticket = Ticket::factory()
            ->create();

        if ($isSoftDeleted) {
            $ticket->delete();
        }

        livewire(ListTickets::class)
            ->filterTable('trashed', $isSoftDeleted ? 1 : null)
            ->{$isVisible ? 'assertActionVisible' : 'assertActionHidden'}(TestAction::make($action)->table($isBulkAction ? true : $ticket)->bulk($isBulkAction));
    } else {
        livewire(ListTickets::class)
            ->{$isVisible ? 'assertActionVisible' : 'assertActionHidden'}($action);
    }

    app()->bind(TicketPolicy::class . '::' . $policyMethod, fn (): bool => true);
})->with([
    'create action with policy returning true' => fn (): array => [CreateAction::class, 'create', true, true],
    'create action with policy returning allowed response' => fn (): array => [CreateAction::class, 'create', Response::allow(), true],
    'create action with policy returning false' => fn (): array => [CreateAction::class, 'create', false, false],
    'create action with policy returning denied response' => fn (): array => [CreateAction::class, 'create', Response::deny(), false],
    'view action with policy returning true' => fn (): array => [ViewAction::class, 'view', true, true, false, true],
    'view action with policy returning allowed response' => fn (): array => [ViewAction::class, 'view', Response::allow(), true, false, true],
    'view action with policy returning false' => fn (): array => [ViewAction::class, 'view', false, false, false, true],
    'view action with policy returning denied response' => fn (): array => [ViewAction::class, 'view', Response::deny(), false, false, true],
    'edit action with policy returning true' => fn (): array => [EditAction::class, 'update', true, true, false, true],
    'edit action with policy returning allowed response' => fn (): array => [EditAction::class, 'update', Response::allow(), true, false, true],
    'edit action with policy returning false' => fn (): array => [EditAction::class, 'update', false, false, false, true],
    'edit action with policy returning denied response' => fn (): array => [EditAction::class, 'update', Response::deny(), false, false, true],
    'delete action with policy returning true' => fn (): array => [DeleteAction::class, 'delete', true, true, false, true],
    'delete action with policy returning allowed response' => fn (): array => [DeleteAction::class, 'delete', Response::allow(), true, false, true],
    'delete action with policy returning false' => fn (): array => [DeleteAction::class, 'delete', false, false, false, true],
    'delete action with policy returning denied response' => fn (): array => [DeleteAction::class, 'delete', Response::deny(), false, false, true],
    'force delete action with policy returning true' => fn (): array => [ForceDeleteAction::class, 'forceDelete', true, true, true, true],
    'force delete action with policy returning allowed response' => fn (): array => [ForceDeleteAction::class, 'forceDelete', Response::allow(), true, true, true],
    'force delete action with policy returning false' => fn (): array => [ForceDeleteAction::class, 'forceDelete', false, false, true, true],
    'force delete action with policy returning denied response' => fn (): array => [ForceDeleteAction::class, 'forceDelete', Response::deny(), false, true, true],
    'restore action with policy returning true' => fn (): array => [RestoreAction::class, 'restore', true, true, true, true],
    'restore action with policy returning allowed response' => fn (): array => [RestoreAction::class, 'restore', Response::allow(), true, true, true],
    'restore action with policy returning false' => fn (): array => [RestoreAction::class, 'restore', false, false, true, true],
    'restore action with policy returning denied response' => fn (): array => [RestoreAction::class, 'restore', Response::deny(), false, true, true],
    'replicate action with policy returning true' => fn (): array => [ReplicateAction::class, 'replicate', true, true, false, true],
    'replicate action with policy returning allowed response' => fn (): array => [ReplicateAction::class, 'replicate', Response::allow(), true, false, true],
    'replicate action with policy returning false' => fn (): array => [ReplicateAction::class, 'replicate', false, false, false, true],
    'replicate action with policy returning denied response' => fn (): array => [ReplicateAction::class, 'replicate', Response::deny(), false, false, true],
    'delete bulk action with policy returning true' => fn (): array => [DeleteBulkAction::class, 'deleteAny', true, true, false, true, true],
    'delete bulk action with policy returning allowed response' => fn (): array => [DeleteBulkAction::class, 'deleteAny', Response::allow(), true, false, true, true],
    'delete bulk action with policy returning false' => fn (): array => [DeleteBulkAction::class, 'deleteAny', false, false, false, true, true],
    'delete bulk action with policy returning denied response' => fn (): array => [DeleteBulkAction::class, 'deleteAny', Response::deny(), false, false, true, true],
    'force delete bulk action with policy returning true' => fn (): array => [ForceDeleteBulkAction::class, 'forceDeleteAny', true, true, true, true, true],
    'force delete bulk action with policy returning allowed response' => fn (): array => [ForceDeleteBulkAction::class, 'forceDeleteAny', Response::allow(), true, true, true, true],
    'force delete bulk action with policy returning false' => fn (): array => [ForceDeleteBulkAction::class, 'forceDeleteAny', false, false, true, true, true],
    'force delete bulk action with policy returning denied response' => fn (): array => [ForceDeleteBulkAction::class, 'forceDeleteAny', Response::deny(), false, true, true, true],
    'restore bulk action with policy returning true' => fn (): array => [RestoreBulkAction::class, 'restoreAny', true, true, true, true, true],
    'restore bulk action with policy returning allowed response' => fn (): array => [RestoreBulkAction::class, 'restoreAny', Response::allow(), true, true, true, true],
    'restore bulk action with policy returning false' => fn (): array => [RestoreBulkAction::class, 'restoreAny', false, false, true, true, true],
    'restore bulk action with policy returning denied response' => fn (): array => [RestoreBulkAction::class, 'restoreAny', Response::deny(), false, true, true, true],
]);

it('can access record for action after record no longer matches tab query', function (): void {
    $post = Post::factory()->create(['is_published' => true]);

    livewire(ListPostsWithTabs::class)
        ->set('activeTab', 'published')
        ->assertCanSeeTableRecords([$post])
        ->tap(fn () => $post->update(['is_published' => false]))
        ->callAction(TestAction::make(DeleteAction::class)->table($post));

    expect($post->fresh()->trashed())->toBeTrue();
});

it('cannot access record for action after record no longer matches tab without `excludeQueryWhenResolvingRecord()`', function (): void {
    $post = Post::factory()->create(['is_published' => true]);

    livewire(ListPostsWithTabs::class)
        ->set('shouldExcludeTabQueryWhenResolvingRecord', false)
        ->set('activeTab', 'published')
        ->assertCanSeeTableRecords([$post])
        ->tap(fn () => $post->update(['is_published' => false]));

    livewire(ListPostsWithTabs::class)
        ->set('shouldExcludeTabQueryWhenResolvingRecord', false)
        ->set('activeTab', 'published')
        ->mountTableAction(DeleteAction::class, $post)
        ->assertTableActionNotMounted(DeleteAction::class);
});

it('recalculates tab-dependent column visibility in the column manager when the active tab changes', function (): void {
    $component = livewire(ListPostsWithTabDependentColumn::class);
    $isDraftColumnHidden = fn (): bool => collect($component->get('tableColumns'))->firstWhere('name', 'draft')['isHidden'];

    expect($isDraftColumnHidden())->toBeTrue();

    $component->set('activeTab', 'draft');

    expect($isDraftColumnHidden())->toBeFalse();

    $component->call('$refresh');

    expect($isDraftColumnHidden())->toBeFalse();
});

class ListPostsWithTabDependentColumn extends ListPostsWithTabs
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->pushColumns([
                TextColumn::make('draft')
                    ->state('Draft')
                    ->hidden(fn (): bool => $this->activeTab !== 'draft'),
            ]);
    }
}

class ListPostsWithPersistedTab extends ListPostsWithTabs
{
    protected bool $persistsActiveTabInSession = true;

    public string $defaultTab = 'published';

    public function getTabs(): array
    {
        return ['' => Tab::make('All'), 0 => Tab::make('Uncategorized')] + parent::getTabs();
    }

    public function getDefaultActiveTab(): string | int | null
    {
        return $this->defaultTab;
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->pushColumns([
                TextColumn::make('draft')->hidden($this->activeTab !== 'draft'),
            ]);
    }
}

class PostTableWidget extends Widget
{
    use InteractsWithPageTable;

    protected function getTablePage(): string
    {
        return ListPostsWithPersistedTab::class;
    }

    public function getPostCount(): int
    {
        return $this->getPageTableQuery()->count();
    }
}

class ListTicketsWithEditableColumns extends ListTickets
{
    public function table(Table $table): Table
    {
        return $table
            ->columns([
                ToggleColumn::make('is_open')
                    ->getStateUsing(fn (): bool => false)
                    ->updateStateUsing(fn (): bool => true),
                ToggleColumn::make('is_open_always_authorized')
                    ->getStateUsing(fn (): bool => false)
                    ->updateStateUsing(fn (): bool => true)
                    ->authorize(true),
            ]);
    }
}

class ListTicketsWithCreateAuthorization extends ListTickets
{
    protected static string $resource = CreateAuthorizationTicketResource::class;
}

class CreateAuthorizationTicketResource extends TicketResource
{
    protected static ?string $slug = 'tickets';

    public static function getCreateAuthorizationResponse(): Response
    {
        $response = parent::getCreateAuthorizationResponse();

        return $response->denied() ? $response : Response::deny('Resource hook denial.');
    }
}

class ListPostsWithPageAuthorization extends ListPosts
{
    protected function authorizeAccess(): void
    {
        Gate::authorize('access-list-posts');
    }
}
