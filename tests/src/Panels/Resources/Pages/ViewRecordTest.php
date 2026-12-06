<?php

use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Events\RecordChangedBroadcast;
use Filament\Support\Facades\FilamentRealtime;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\TicketMessage;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Policies\TicketPolicy;
use Filament\Tests\Fixtures\Resources\Posts\Pages\ViewPost;
use Filament\Tests\Fixtures\Resources\Posts\PostResource;
use Filament\Tests\Fixtures\Resources\TicketMessages\TicketMessageResource;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\ViewTicket;
use Filament\Tests\Fixtures\Resources\Tickets\TicketResource;
use Filament\Tests\Panels\Resources\TestCase;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can render page', function (): void {
    $this->get(PostResource::getUrl('view', [
        'record' => Post::factory()->create(),
    ]))->assertSuccessful();
});

it('can retrieve data', function (): void {
    $post = Post::factory()->create();

    livewire(ViewPost::class, [
        'record' => $post->getKey(),
    ])
        ->assertSchemaStateSet([
            'author_id' => $post->author->getKey(),
            'content' => $post->content,
            'tags' => $post->tags,
            'title' => $post->title,
        ]);
});

it('can refresh data', function (): void {
    $post = Post::factory()->create();

    $page = livewire(ViewPost::class, [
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

it('can render ticket messages page without a policy', function (): void {
    $message = TicketMessage::factory()
        ->create();

    $this->get(TicketMessageResource::getUrl('view', ['record' => $message]))
        ->assertSuccessful();
});

it('can render tickets page if the policy `viewAny()` returns `true`', function (): void {
    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('view', ['record' => $ticket]))
        ->assertSuccessful();
});

it('can render tickets page if the policy `viewAny()` returns an allowed response', function (): void {
    app()->bind(TicketPolicy::class . '::viewAny', fn (): Response => Response::allow());

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('view', ['record' => $ticket]))
        ->assertSuccessful();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('does not render ticket messages page without a policy if authorization is strict', function (): void {
    Filament::getCurrentOrDefaultPanel()->strictAuthorization();

    $message = TicketMessage::factory()
        ->create();

    $this->get(TicketMessageResource::getUrl('view', ['record' => $message]))
        ->assertServerError();

    Filament::getCurrentOrDefaultPanel()->strictAuthorization(false);
});

it('does not render tickets page if the policy `viewAny()` returns `false`', function (): void {
    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => false);

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('view', ['record' => $ticket]))
        ->assertForbidden();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('does not render tickets page if the policy `viewAny()` returns a denied response', function (): void {
    app()->bind(TicketPolicy::class . '::viewAny', fn (): Response => Response::deny());

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('view', ['record' => $ticket]))
        ->assertForbidden();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
});

it('can render tickets page if the policy `view()` returns `true`', function (): void {
    app()->bind(TicketPolicy::class . '::view', fn (): bool => true);

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('view', ['record' => $ticket]))
        ->assertSuccessful();
});

it('can render tickets page if the policy `view()` returns an allowed response', function (): void {
    app()->bind(TicketPolicy::class . '::view', fn (): Response => Response::allow());

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('view', ['record' => $ticket]))
        ->assertSuccessful();

    app()->bind(TicketPolicy::class . '::view', fn (): bool => true);
});

it('does not render tickets page if the policy `view()` returns `false`', function (): void {
    app()->bind(TicketPolicy::class . '::view', fn (): bool => false);

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('view', ['record' => $ticket]))
        ->assertForbidden();

    app()->bind(TicketPolicy::class . '::view', fn (): bool => true);
});

it('does not render tickets page if the policy `view()` returns a denied response', function (): void {
    app()->bind(TicketPolicy::class . '::view', fn (): Response => Response::deny());

    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('view', ['record' => $ticket]))
        ->assertForbidden();

    app()->bind(TicketPolicy::class . '::view', fn (): bool => true);
});

it('re-authorizes `view()` on Livewire updates after the initial mount', function (): void {
    $ticket = Ticket::factory()
        ->create();

    app()->bind(TicketPolicy::class . '::view', fn (): bool => true);

    $component = livewire(ViewTicket::class, ['record' => $ticket->getKey()]);

    app()->bind(TicketPolicy::class . '::view', fn (): bool => false);

    $component
        ->set('data.subject', 'foo')
        ->assertStatus(403);

    app()->bind(TicketPolicy::class . '::view', fn (): bool => true);
});

it('re-authorizes `viewAny()` on Livewire updates after the initial mount of a view page', function (): void {
    $ticket = Ticket::factory()
        ->create();

    app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);

    $component = livewire(ViewTicket::class, ['record' => $ticket->getKey()]);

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

    livewire(ViewTicket::class, ['record' => $ticket->getKey()])
        ->{$isVisible ? 'assertActionVisible' : 'assertActionHidden'}($action);

    app()->bind(TicketPolicy::class . '::' . $policyMethod, fn (): bool => true);
})->with([
    'create action with policy returning true' => fn (): array => [CreateAction::class, 'create', true, true],
    'create action with policy returning allowed response' => fn (): array => [CreateAction::class, 'create', Response::allow(), true],
    'create action with policy returning false' => fn (): array => [CreateAction::class, 'create', false, false],
    'create action with policy returning denied response' => fn (): array => [CreateAction::class, 'create', Response::deny(), false],
    'edit action with policy returning true' => fn (): array => [EditAction::class, 'update', true, true],
    'edit action with policy returning allowed response' => fn (): array => [EditAction::class, 'update', Response::allow(), true],
    'edit action with policy returning false' => fn (): array => [EditAction::class, 'update', false, false],
    'edit action with policy returning denied response' => fn (): array => [EditAction::class, 'update', Response::deny(), false],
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

it('header action with custom model different from page record receives null record', function (): void {
    $post = Post::factory()->create();

    livewire(ViewPost::class, [
        'record' => $post->getKey(),
    ])
        ->callAction('actionWithCustomModel', data: [
            'name' => 'Test Name',
        ])
        ->assertHasNoFormErrors()
        ->assertDispatched(
            'action-with-custom-model-called',
            fn (string $event, array $data): bool => $data[0]['recordIsNull'] === true && $data[0]['modelIsUser'] === true
        );
});

it('header action with same model as page record receives the record', function (): void {
    $post = Post::factory()->create();

    livewire(ViewPost::class, [
        'record' => $post->getKey(),
    ])
        ->callAction('actionWithSameModel', data: [
            'title' => 'Test Title',
        ])
        ->assertHasNoFormErrors()
        ->assertDispatched(
            'action-with-same-model-called',
            fn (string $event, array $data): bool => $data[0]['recordIsPost'] === true && $data[0]['modelIsPost'] === true
        );
});

it('header action without custom model receives the page record', function (): void {
    $post = Post::factory()->create();

    livewire(ViewPost::class, [
        'record' => $post->getKey(),
    ])
        ->callAction('actionWithoutCustomModel', data: [
            'title' => 'Test Title',
        ])
        ->assertHasNoFormErrors()
        ->assertDispatched(
            'action-without-custom-model-called',
            fn (string $event, array $data): bool => $data[0]['recordIsPost'] === true && $data[0]['modelIsPost'] === true
        );
});

it('modal action does not return URL when modal is explicitly set', function (): void {
    $post = Post::factory()->create();

    livewire(ViewPost::class, [
        'record' => $post->getKey(),
    ])
        ->assertActionExists('createUserWithModal', function (CreateAction $action): bool {
            return $action->hasModal() === true && $action->getUrl() === null;
        });
});

it('create action with custom model and modal opens modal instead of redirecting', function (): void {
    Gate::define('create', static fn (User $user, string $model): bool => $model === User::class);

    $post = Post::factory()->create();

    livewire(ViewPost::class, [
        'record' => $post->getKey(),
    ])
        ->mountAction('createUserWithModal')
        ->assertActionMounted('createUserWithModal')
        ->assertSchemaStateSet([
            'name' => '',
        ]);
});

it('create action with custom model returns null for record', function (): void {
    $post = Post::factory()->create();

    livewire(ViewPost::class, [
        'record' => $post->getKey(),
    ])
        ->assertActionExists('createUserWithModal', function (CreateAction $action): bool {
            return $action->getRecord() === null;
        });
});

it('action with modal and custom model can be called without relationship errors', function (): void {
    $post = Post::factory()->create();

    livewire(ViewPost::class, [
        'record' => $post->getKey(),
    ])
        ->callAction('simpleModalAction', data: [
            'name' => 'Test Name',
        ])
        ->assertHasNoFormErrors()
        ->assertDispatched('simple-modal-action-called');
});

it('preserves content tab customization for infolists and disabled forms', function (bool $hasInfolist): void {
    $component = livewire(CombinedContentViewTicket::class, ['record' => Ticket::factory()->create()->getRouteKey()])
        ->set('hasOverviewInfolist', $hasInfolist)
        ->assertSuccessful();

    $tabs = $component->instance()->getSchema('content')->getComponents()[0]->getChildSchema()->getComponents(withOriginalKeys: true);

    expect(array_keys($tabs))->toBe([''])
        ->and($tabs['']->getLabel())->toBe('Ticket details')
        ->and($tabs['']->getBadge())->toBe('Read only');

    if ($hasInfolist) {
        $component
            ->assertSee('Read-only overview')
            ->assertDontSeeHtml('id="view-ticket-note"');
    } else {
        $component
            ->assertFormFieldDisabled('note')
            ->assertSeeHtml('id="view-ticket-note"')
            ->assertDontSee('Read-only overview');
    }
})->with([false, true]);

it('refills a live view form through its mapping without fill hooks or changing open action data', function (): void {
    config(['filament.broadcasting.echo' => ['broadcaster' => 'null']]);
    Event::fake([RecordChangedBroadcast::class]);
    FilamentRealtime::subscribe(Post::class);
    $post = Post::factory()->create(['title' => 'Original']);
    $newAuthor = User::factory()->create();

    $page = livewire(LiveUpdatedViewPost::class, ['record' => $post->getKey()])
        ->assertSet('data.title', 'ORIGINAL')
        ->mountAction('simpleModalAction')
        ->fillForm(['name' => 'Retained action draft']);

    $post->update(['title' => 'Updated elsewhere', 'author_id' => $newAuthor->getKey()]);

    $page->call('refreshRecordPage')
        ->assertSet('data.title', 'UPDATED ELSEWHERE')
        ->assertSet('data.author_id', $newAuthor->getKey())
        ->assertSchemaStateSet(['name' => 'Retained action draft'])
        ->assertActionMounted('simpleModalAction')
        ->assertNotDispatched('before-view-fill')
        ->assertNotDispatched('after-view-fill')
        ->callMountedAction()
        ->assertDispatched('simple-modal-action-called');
});

class LiveUpdatedViewPost extends ViewPost
{
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'title' => strtoupper($data['title'])];
    }

    protected function beforeFill(): void
    {
        $this->dispatch('before-view-fill');
    }

    protected function afterFill(): void
    {
        $this->dispatch('after-view-fill');
    }
}

it('does not run table record actions on the page record when they are mounted without a record', function (array $mountedActions): void {
    $pageRecord = Post::factory()->create();
    $tableRecord = Post::factory()->create();

    livewire(TableViewPost::class, ['record' => $pageRecord->getKey()])
        ->set('mountedActions', $mountedActions)
        ->call('callMountedAction')
        ->assertNotDispatched('discarded');

    expect($pageRecord->fresh()->trashed())->toBeFalse()
        ->and($tableRecord->fresh()->trashed())->toBeFalse();
})->with([
    'record action' => [[['name' => 'discard', 'arguments' => [], 'context' => ['table' => true]]]],
    'column action' => [[['name' => 'discardColumn', 'arguments' => [], 'context' => ['table' => true]]]],
    'nested action' => [[
        ['name' => 'discardWithChild', 'arguments' => [], 'context' => ['table' => true]],
        ['name' => 'confirmDiscard', 'arguments' => [], 'context' => []],
    ]],
]);

it('does not mount table record actions without a record', function (string $name): void {
    livewire(TableViewPost::class, ['record' => Post::factory()->create()->getKey()])
        ->call('mountAction', $name, [], ['table' => true])
        ->assertSet('mountedActions', [])
        ->call('mountTableAction', $name)
        ->assertSet('mountedActions', []);
})->with(['discard', 'discardColumn', 'discardWithChild']);

it('runs table record actions on the record from the table', function (): void {
    $pageRecord = Post::factory()->create();
    $tableRecord = Post::factory()->create();

    livewire(TableViewPost::class, ['record' => $pageRecord->getKey()])
        ->callAction(TestAction::make('discard')->table($tableRecord))
        ->assertDispatched('discarded', key: $tableRecord->getKey());

    expect($pageRecord->fresh()->trashed())->toBeFalse()
        ->and($tableRecord->fresh()->trashed())->toBeTrue();
});

it('passes the page record to table header actions', function (): void {
    $pageRecord = Post::factory()->create();

    livewire(TableViewPost::class, ['record' => $pageRecord->getKey()])
        ->callAction(TestAction::make('pageRecord')->table())
        ->assertDispatched('page-record', key: $pageRecord->getKey());
});

it('runs table header and bulk actions with the context they are rendered with', function (): void {
    $pageRecord = Post::factory()->create();
    $tableRecord = Post::factory()->create();

    $component = livewire(TableViewPost::class, ['record' => $pageRecord->getKey()]);

    $table = $component->instance()->getTable();

    $component
        ->call('mountAction', 'pageRecord', [], $table->getAction('pageRecord')->getContext())
        ->assertDispatched('page-record', key: $pageRecord->getKey())
        ->set('selectedTableRecords', [(string) $tableRecord->getKey()])
        ->call('mountAction', 'bulkPageRecord', [], $table->getBulkAction('bulkPageRecord')->getContext())
        ->assertDispatched('bulk-page-record', keys: [$tableRecord->getKey()])
        ->call('mountAction', 'discard', [], $table->getBulkAction('discard')->getContext())
        ->assertDispatched('bulk-discarded', keys: [$tableRecord->getKey()]);
});

class TableViewPost extends ViewPost implements HasTable
{
    use InteractsWithTable;

    public function table(Table $table): Table
    {
        $discard = function ($record): void {
            $record->delete();

            $this->dispatch('discarded', key: $record->getKey());
        };

        return $table
            ->query(Post::query()->whereKeyNot($this->getRecord()->getKey()))
            ->columns([
                TextColumn::make('title')->action(Action::make('discardColumn')->requiresConfirmation()->action($discard)),
            ])
            ->recordActions([
                Action::make('discard')->requiresConfirmation()->action($discard),
                Action::make('discardWithChild')
                    ->requiresConfirmation()
                    ->registerModalActions([
                        Action::make('confirmDiscard')->requiresConfirmation()->action($discard),
                    ])
                    ->action(static fn () => null),
            ])
            ->headerActions([
                Action::make('pageRecord')->action(fn ($record) => $this->dispatch('page-record', key: $record?->getKey())),
            ])
            ->toolbarActions([
                BulkAction::make('bulkPageRecord')->action(fn (Collection $records) => $this->dispatch('bulk-page-record', keys: $records->modelKeys())),
                BulkAction::make('discard')->action(fn (Collection $records) => $this->dispatch('bulk-discarded', keys: $records->modelKeys())),
            ]);
    }
}

class CombinedContentViewTicket extends ViewTicket
{
    public bool $hasOverviewInfolist = false;

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabComponent(): Tab
    {
        return parent::getContentTabComponent()->label('Ticket details')->badge('Read only');
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components($this->hasOverviewInfolist ? [TextEntry::make('summary')->state('Read-only overview')] : []);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([TextInput::make('note')->id('view-ticket-note')]);
    }
}
