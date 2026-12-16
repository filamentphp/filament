<?php

use Filament\Actions\AssociateAction;
use Filament\Actions\AttachAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\SubclassDepartment;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Policies\DepartmentPolicy;
use Filament\Tests\Fixtures\Policies\RelationshipActionsPolicy;
use Filament\Tests\Fixtures\Policies\TicketPolicy;
use Filament\Tests\Fixtures\Resources\Departments\CustomUpdateAuthorizationDepartmentResource;
use Filament\Tests\Fixtures\Resources\Departments\DepartmentResource;
use Filament\Tests\Fixtures\Resources\Departments\EditAuthorizationDepartmentResource;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\ManageTicketDepartments;
use Filament\Tests\Fixtures\Resources\Tickets\TicketResource;
use Filament\Tests\Fixtures\Resources\Users\Pages\ManageUserPosts;
use Filament\Tests\Panels\Resources\TestCase;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can render page', function (): void {
    $ticket = Ticket::factory()
        ->create();

    $this->get(TicketResource::getUrl('departments', ['record' => $ticket]))
        ->assertSuccessful();
});

it('can list departments', function (): void {
    $ticket = Ticket::factory()
        ->hasAttached(Department::factory(10))
        ->create();

    livewire(ManageTicketDepartments::class, ['record' => $ticket->getKey()])
        ->assertCanSeeTableRecords($ticket->departments);
});

it('uses a fluent `recordTitleAttribute()` override with a nested related resource', function (): void {
    $user = User::factory()->create();
    $post = Post::factory()->for($user, 'author')->create(['title' => 'Contextual post']);

    $component = livewire(ManageUserPostsWithRecordTitle::class, ['record' => $user->getKey()])
        ->assertCanSeeTableRecords([$post]);

    expect($component->instance()->getTable()->getRecordTitle($post))->toBe('Contextual post');
});

describe('authorization', function (): void {
    it('authorizes `CreateAction` using its model', function (bool $isCrossModel, bool $ownerAllowed, bool $actionAllowed, ?bool $authorization, bool $expectedAllowed): void {
        $ownerResponse = $ownerAllowed ? Response::allow('Owner grant.') : Response::deny('Owner denial.');
        $actionResponse = $actionAllowed ? Response::allow('Action grant.') : Response::denyAsNotFound('Action denial.', 'action-denied');
        app()->bind(DepartmentPolicy::class . '::create', static fn (): Response => $ownerResponse);
        app()->bind(TicketPolicy::class . '::create', static fn (): Response => $actionResponse);

        $ticket = Ticket::factory()->create();

        CreateAction::configureUsing(
            static fn (CreateAction $action) => $action
                ->model($isCrossModel ? Ticket::class : Department::class)
                ->authorize($authorization),
            during: function () use ($ticket, $isCrossModel, $authorization, $expectedAllowed, $ownerResponse, $actionResponse): void {
                $component = livewire(ManageTicketDepartments::class, ['record' => $ticket->getKey()])
                    ->{$expectedAllowed ? 'assertActionVisible' : 'assertActionHidden'}('create');
                $action = $component->instance()->getAction('create');

                expect($action->getUrl())->toBeNull();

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

    it('preserves protected create authorization overrides only for the table model', function (bool $isCrossModel): void {
        $ticket = Ticket::factory()->create();

        CreateAction::configureUsing(
            static fn (CreateAction $action) => $action->model($isCrossModel ? Ticket::class : Department::class),
            during: function () use ($ticket, $isCrossModel): void {
                $component = livewire(ManageDepartmentsWithCreateAuthorization::class, ['record' => $ticket->getKey()])
                    ->{$isCrossModel ? 'assertActionVisible' : 'assertActionHidden'}('create');

                expect($component->instance()->getAction('create')->getUrl())
                    ->toBe($isCrossModel ? null : DepartmentResource::getUrl('create'));
            },
        );
    })->with([false, true]);

    it('delegates edit authorization to the related resource', function (string $page): void {
        app()->bind(DepartmentPolicy::class . '::update', static fn (): bool => true);
        $ticket = Ticket::factory()->create();
        $editable = Department::factory()->create(['name' => 'Editable']);
        $readOnly = Department::factory()->create(['name' => 'Read only']);
        $ticket->departments()->attach([$editable->getKey(), $readOnly->getKey()]);

        $component = livewire($page, ['record' => $ticket->getKey()])
            ->assertActionVisible(TestAction::make(EditAction::class)->table($editable))
            ->assertActionHidden(TestAction::make(EditAction::class)->table($readOnly))
            ->mountAction(TestAction::make(EditAction::class)->table($readOnly))
            ->assertActionNotMounted();

        expect($component->instance()->getAuthorizationResponse('update', $readOnly)->message())->toBe('Editing is disabled by the resource.');

        app()->bind(DepartmentPolicy::class . '::update', static fn (): Response => Response::denyAsNotFound('Policy denial.'));

        expect($component->instance()->getAuthorizationResponse('update', $editable))
            ->denied()->toBeTrue()
            ->status()->toBe(404)
            ->message()->toBe('Policy denial.');

        $component
            ->assertActionHidden(TestAction::make(EditAction::class)->table($editable))
            ->assertActionVisible(TestAction::make(DeleteAction::class)->table($readOnly))
            ->callAction(TestAction::make(DeleteAction::class)->table($readOnly));

        expect($readOnly->fresh()->trashed())->toBeTrue();
    })->with([
        'resource edit hook' => [ManageDepartmentsWithEditResourceAuthorization::class],
        'ignores noncanonical update hook' => [ManageDepartmentsWithCustomUpdateResourceAuthorization::class],
    ]);

    it('honors relationship table `getEditAuthorizationResponse()` overrides', function (): void {
        $ticket = Ticket::factory()->hasAttached(Department::factory())->create();
        $department = $ticket->departments->first();

        livewire(ManageDepartmentsWithEditAuthorization::class, ['record' => $ticket->getKey()])
            ->assertActionHidden(TestAction::make(EditAction::class)->table($department))
            ->mountAction(TestAction::make(EditAction::class)->table($department))
            ->assertActionNotMounted()
            ->assertActionVisible(TestAction::make(DeleteAction::class)->table($department));
    });

    it('delegates authorization to the related resource for records that are subclasses of its model', function (): void {
        app()->bind(DepartmentPolicy::class . '::update', static fn (): bool => true);
        $ticket = Ticket::factory()->create();
        $editable = Department::factory()->create(['name' => 'Editable']);
        $readOnly = Department::factory()->create(['name' => 'Read only']);
        $ticket->departments()->attach([$editable->getKey(), $readOnly->getKey()]);

        $component = livewire(ManageSubclassDepartmentsWithEditResourceAuthorization::class, ['record' => $ticket->getKey()])
            ->assertActionVisible(TestAction::make(EditAction::class)->table($editable))
            ->assertActionHidden(TestAction::make(EditAction::class)->table($readOnly))
            ->mountAction(TestAction::make(EditAction::class)->table($readOnly))
            ->assertActionNotMounted();

        expect($component->instance()->getTableRecord($readOnly->getKey()))->toBeInstanceOf(SubclassDepartment::class);
    });

    it('honors relationship table `get*AuthorizationResponse()` overrides for attach and detach actions', function (string $page, bool $isAllowed): void {
        Gate::policy(Department::class, RelationshipActionsPolicy::class);

        $ticket = Ticket::factory()->hasAttached(Department::factory())->create();
        $department = $ticket->departments->first();

        foreach ([
            TestAction::make(AttachAction::class)->table(),
            TestAction::make(DetachAction::class)->table($department),
            TestAction::make(DetachBulkAction::class)->table()->bulk(),
        ] as $action) {
            livewire($page, ['record' => $ticket->getKey()])
                ->selectTableRecords([$department])
                ->{$isAllowed ? 'assertActionVisible' : 'assertActionHidden'}($action)
                ->mountAction($action)
                ->{$isAllowed ? 'assertActionMounted' : 'assertActionNotMounted'}();
        }
    })->with([
        'without overrides, ignoring denying policy methods' => [ManageDepartmentsWithRelationshipActions::class, true],
        'denying overrides' => [ManageDepartmentsWithDeniedRelationshipActions::class, false],
    ]);

    it('honors relationship table `get*AuthorizationResponse()` overrides for associate and dissociate actions', function (string $page, bool $isAllowed): void {
        Gate::policy(Post::class, RelationshipActionsPolicy::class);

        $user = User::factory()->create();
        $post = Post::factory()->for($user, 'author')->create();

        foreach ([
            TestAction::make(AssociateAction::class)->table(),
            TestAction::make(DissociateAction::class)->table($post),
            TestAction::make(DissociateBulkAction::class)->table()->bulk(),
        ] as $action) {
            livewire($page, ['record' => $user->getKey()])
                ->selectTableRecords([$post])
                ->{$isAllowed ? 'assertActionVisible' : 'assertActionHidden'}($action)
                ->mountAction($action)
                ->{$isAllowed ? 'assertActionMounted' : 'assertActionNotMounted'}();
        }
    })->with([
        'without overrides, ignoring denying policy methods' => [ManagePostsWithRelationshipActions::class, true],
        'denying overrides' => [ManagePostsWithDeniedRelationshipActions::class, false],
    ]);

    it('can render page if the policy `viewAny()` returns `true`', function (): void {
        app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);

        $ticket = Ticket::factory()
            ->create();

        $this->get(TicketResource::getUrl('departments', ['record' => $ticket]))
            ->assertSuccessful();
    });

    it('can render page if the policy `viewAny()` returns an allowed response', function (): void {
        app()->bind(TicketPolicy::class . '::viewAny', fn (): Response => Response::allow());

        $ticket = Ticket::factory()
            ->create();

        $this->get(TicketResource::getUrl('departments', ['record' => $ticket]))
            ->assertSuccessful();

        app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
    });

    it('does not render page if the policy `viewAny()` returns `false`', function (): void {
        app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => false);

        $ticket = Ticket::factory()
            ->create();

        $this->get(TicketResource::getUrl('departments', ['record' => $ticket]))
            ->assertForbidden();

        app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
    });

    it('does not render page if the policy `viewAny()` returns a denied response', function (): void {
        app()->bind(TicketPolicy::class . '::viewAny', fn (): Response => Response::deny());

        $ticket = Ticket::factory()
            ->create();

        $this->get(TicketResource::getUrl('departments', ['record' => $ticket]))
            ->assertForbidden();

        app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
    });

    it('can render page if the related policy `viewAny()` returns `true`', function (): void {
        app()->bind(DepartmentPolicy::class . '::viewAny', fn (): bool => true);

        $ticket = Ticket::factory()
            ->create();

        $this->get(TicketResource::getUrl('departments', ['record' => $ticket]))
            ->assertSuccessful();
    });

    it('can render page if the related policy `viewAny()` returns an allowed response', function (): void {
        app()->bind(DepartmentPolicy::class . '::viewAny', fn (): Response => Response::allow());

        $ticket = Ticket::factory()
            ->create();

        $this->get(TicketResource::getUrl('departments', ['record' => $ticket]))
            ->assertSuccessful();

        app()->bind(DepartmentPolicy::class . '::viewAny', fn (): bool => true);
    });

    it('does not render page if the related policy `viewAny()` returns `false`', function (): void {
        app()->bind(DepartmentPolicy::class . '::viewAny', fn (): bool => false);

        $ticket = Ticket::factory()
            ->create();

        $this->get(TicketResource::getUrl('departments', ['record' => $ticket]))
            ->assertForbidden();

        app()->bind(DepartmentPolicy::class . '::viewAny', fn (): bool => true);
    });

    it('does not render page if the related policy `viewAny()` returns a denied response', function (): void {
        app()->bind(DepartmentPolicy::class . '::viewAny', fn (): Response => Response::deny());

        $ticket = Ticket::factory()
            ->create();

        $this->get(TicketResource::getUrl('departments', ['record' => $ticket]))
            ->assertForbidden();

        app()->bind(DepartmentPolicy::class . '::viewAny', fn (): bool => true);
    });

    it('re-authorizes `viewAny()` on Livewire updates after the initial mount of a related records page', function (): void {
        $ticket = Ticket::factory()
            ->create();

        app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);

        $component = livewire(ManageTicketDepartments::class, ['record' => $ticket->getKey()]);

        app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => false);

        $component
            ->set('tableSearch', 'foo')
            ->assertStatus(403);

        app()->bind(TicketPolicy::class . '::viewAny', fn (): bool => true);
    });
});

it('renders actions based on policy', function (string $action, string $policyMethod, bool | Response $policyResult, bool $isVisible, bool $isSoftDeleted = false, bool $isTableAction = false, bool $isBulkAction = false): void {
    $policy = ($isTableAction || ($policyMethod === 'create')) ? DepartmentPolicy::class : TicketPolicy::class;

    app()->bind("{$policy}::{$policyMethod}", fn (): bool | Response => $policyResult);

    $ticket = Ticket::factory()
        ->create();

    if ($isSoftDeleted) {
        $ticket->delete();
    }

    if ($isTableAction) {
        $department = Department::factory()
            ->hasAttached($ticket)
            ->create();

        if ($isSoftDeleted) {
            $department->delete();
        }

        livewire(ManageTicketDepartments::class, ['record' => $ticket->getKey()])
            ->filterTable('trashed', $isSoftDeleted ? 1 : null)
            ->{$isVisible ? 'assertActionVisible' : 'assertActionHidden'}(TestAction::make($action)->table($isBulkAction ? true : $department)->bulk($isBulkAction));
    } else {
        livewire(ManageTicketDepartments::class, ['record' => $ticket->getKey()])
            ->{$isVisible ? 'assertActionVisible' : 'assertActionHidden'}($action);
    }

    app()->bind("{$policy}::{$policyMethod}", fn (): bool => true);
})->with([
    'create action with policy returning true' => fn (): array => [CreateAction::class, 'create', true, true],
    'create action with policy returning allowed response' => fn (): array => [CreateAction::class, 'create', Response::allow(), true],
    'create action with policy returning false' => fn (): array => [CreateAction::class, 'create', false, false],
    'create action with policy returning denied response' => fn (): array => [CreateAction::class, 'create', Response::deny(), false],
    'view action with policy returning true' => fn (): array => [ViewAction::class, 'view', true, true, false],
    'view action with policy returning allowed response' => fn (): array => [ViewAction::class, 'view', Response::allow(), true, false],
    'view action with policy returning false' => fn (): array => [ViewAction::class, 'view', false, false, false],
    'view action with policy returning denied response' => fn (): array => [ViewAction::class, 'view', Response::deny(), false, false],
    'edit action with policy returning true' => fn (): array => [EditAction::class, 'update', true, true, false],
    'edit action with policy returning allowed response' => fn (): array => [EditAction::class, 'update', Response::allow(), true, false],
    'edit action with policy returning false' => fn (): array => [EditAction::class, 'update', false, false, false],
    'edit action with policy returning denied response' => fn (): array => [EditAction::class, 'update', Response::deny(), false, false],
    'delete action with policy returning true' => fn (): array => [DeleteAction::class, 'delete', true, true, false],
    'delete action with policy returning allowed response' => fn (): array => [DeleteAction::class, 'delete', Response::allow(), true, false],
    'delete action with policy returning false' => fn (): array => [DeleteAction::class, 'delete', false, false, false],
    'delete action with policy returning denied response' => fn (): array => [DeleteAction::class, 'delete', Response::deny(), false, false],
    'force delete action with policy returning true' => fn (): array => [ForceDeleteAction::class, 'forceDelete', true, true, true],
    'force delete action with policy returning allowed response' => fn (): array => [ForceDeleteAction::class, 'forceDelete', Response::allow(), true, true],
    'force delete action with policy returning false' => fn (): array => [ForceDeleteAction::class, 'forceDelete', false, false, true],
    'force delete action with policy returning denied response' => fn (): array => [ForceDeleteAction::class, 'forceDelete', Response::deny(), false, true],
    'restore action with policy returning true' => fn (): array => [RestoreAction::class, 'restore', true, true, true],
    'restore action with policy returning allowed response' => fn (): array => [RestoreAction::class, 'restore', Response::allow(), true, true],
    'restore action with policy returning false' => fn (): array => [RestoreAction::class, 'restore', false, false, true],
    'restore action with policy returning denied response' => fn (): array => [RestoreAction::class, 'restore', Response::deny(), false, true],
    'replicate action with policy returning true' => fn (): array => [ReplicateAction::class, 'replicate', true, true, false],
    'replicate action with policy returning allowed response' => fn (): array => [ReplicateAction::class, 'replicate', Response::allow(), true, false],
    'replicate action with policy returning false' => fn (): array => [ReplicateAction::class, 'replicate', false, false, false],
    'replicate action with policy returning denied response' => fn (): array => [ReplicateAction::class, 'replicate', Response::deny(), false, false],
    'table view action with policy returning true' => fn (): array => [ViewAction::class, 'view', true, true, false, true],
    'table view action with policy returning allowed response' => fn (): array => [ViewAction::class, 'view', Response::allow(), true, false, true],
    'table view action with policy returning false' => fn (): array => [ViewAction::class, 'view', false, false, false, true],
    'table view action with policy returning denied response' => fn (): array => [ViewAction::class, 'view', Response::deny(), false, false, true],
    'table edit action with policy returning true' => fn (): array => [EditAction::class, 'update', true, true, false, true],
    'table edit action with policy returning allowed response' => fn (): array => [EditAction::class, 'update', Response::allow(), true, false, true],
    'table edit action with policy returning false' => fn (): array => [EditAction::class, 'update', false, false, false, true],
    'table edit action with policy returning denied response' => fn (): array => [EditAction::class, 'update', Response::deny(), false, false, true],
    'table delete action with policy returning true' => fn (): array => [DeleteAction::class, 'delete', true, true, false, true],
    'table delete action with policy returning allowed response' => fn (): array => [DeleteAction::class, 'delete', Response::allow(), true, false, true],
    'table delete action with policy returning false' => fn (): array => [DeleteAction::class, 'delete', false, false, false, true],
    'table delete action with policy returning denied response' => fn (): array => [DeleteAction::class, 'delete', Response::deny(), false, false, true],
    'table force delete action with policy returning true' => fn (): array => [ForceDeleteAction::class, 'forceDelete', true, true, true, true],
    'table force delete action with policy returning allowed response' => fn (): array => [ForceDeleteAction::class, 'forceDelete', Response::allow(), true, true, true],
    'table force delete action with policy returning false' => fn (): array => [ForceDeleteAction::class, 'forceDelete', false, false, true, true],
    'table force delete action with policy returning denied response' => fn (): array => [ForceDeleteAction::class, 'forceDelete', Response::deny(), false, true, true],
    'table restore action with policy returning true' => fn (): array => [RestoreAction::class, 'restore', true, true, true, true],
    'table restore action with policy returning allowed response' => fn (): array => [RestoreAction::class, 'restore', Response::allow(), true, true, true],
    'table restore action with policy returning false' => fn (): array => [RestoreAction::class, 'restore', false, false, true, true],
    'table restore action with policy returning denied response' => fn (): array => [RestoreAction::class, 'restore', Response::deny(), false, true, true],
    'table replicate action with policy returning true' => fn (): array => [ReplicateAction::class, 'replicate', true, true, false, true],
    'table replicate action with policy returning allowed response' => fn (): array => [ReplicateAction::class, 'replicate', Response::allow(), true, false, true],
    'table replicate action with policy returning false' => fn (): array => [ReplicateAction::class, 'replicate', false, false, false, true],
    'table replicate action with policy returning denied response' => fn (): array => [ReplicateAction::class, 'replicate', Response::deny(), false, false, true],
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

class ManageUserPostsWithRecordTitle extends ManageUserPosts
{
    public function table(Table $table): Table
    {
        return parent::table($table)->recordTitleAttribute('title');
    }
}

class ManageDepartmentsWithEditResourceAuthorization extends ManageTicketDepartments
{
    protected static ?string $relatedResource = EditAuthorizationDepartmentResource::class;
}

class ManageDepartmentsWithCustomUpdateResourceAuthorization extends ManageTicketDepartments
{
    protected static ?string $relatedResource = CustomUpdateAuthorizationDepartmentResource::class;
}

class ManageDepartmentsWithEditAuthorization extends ManageTicketDepartments
{
    protected function getEditAuthorizationResponse(Model $record): Response
    {
        $response = parent::getEditAuthorizationResponse($record);

        return $response->denied() ? $response : Response::deny();
    }
}

class ManageDepartmentsWithCreateAuthorization extends ManageTicketDepartments
{
    protected static ?string $relatedResource = DepartmentResource::class;

    protected function getCreateAuthorizationResponse(): Response
    {
        $response = parent::getCreateAuthorizationResponse();

        return $response->denied() ? $response : Response::deny('Relationship hook denial.');
    }
}

class ManageSubclassDepartmentsWithEditResourceAuthorization extends ManageDepartmentsWithEditResourceAuthorization
{
    public function getRelationship(): Relation | Builder
    {
        return $this->getOwnerRecord()->belongsToMany(SubclassDepartment::class, 'department_ticket', 'ticket_id', 'department_id');
    }
}

class ManageDepartmentsWithRelationshipActions extends ManageTicketDepartments
{
    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([TextColumn::make('name')])
            ->headerActions([AttachAction::make()])
            ->recordActions([DetachAction::make()])
            ->toolbarActions([DetachBulkAction::make()]);
    }
}

class ManageDepartmentsWithDeniedRelationshipActions extends ManageDepartmentsWithRelationshipActions
{
    protected function getAttachAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    protected function getDetachAuthorizationResponse(Model $record): Response
    {
        return Response::deny();
    }

    protected function getDetachAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }
}

class ManagePostsWithRelationshipActions extends ManageUserPosts
{
    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->inverseRelationship('author')
            ->columns([TextColumn::make('title')])
            ->headerActions([AssociateAction::make()])
            ->recordActions([DissociateAction::make()])
            ->toolbarActions([DissociateBulkAction::make()]);
    }
}

class ManagePostsWithDeniedRelationshipActions extends ManagePostsWithRelationshipActions
{
    protected function getAssociateAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    protected function getDissociateAuthorizationResponse(Model $record): Response
    {
        return Response::deny();
    }

    protected function getDissociateAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }
}
