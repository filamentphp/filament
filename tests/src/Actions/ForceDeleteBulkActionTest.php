<?php

use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\EditTicket;
use Filament\Tests\Fixtures\Resources\Tickets\RelationManagers\DepartmentsRelationManager;
use Filament\Tests\Panels\Resources\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

use function Filament\Tests\livewire;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\assertSoftDeleted;

uses(TestCase::class);

it('can render `ForceDeleteBulkAction`', function (): void {
    $ticket = Ticket::factory()->create();

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->assertActionExists(TestAction::make(ForceDeleteBulkAction::class)->table()->bulk());
});

it('can mount `ForceDeleteBulkAction` confirmation modal', function (): void {
    $ticket = Ticket::factory()->create();
    $departments = Department::factory()->count(3)->hasAttached($ticket)->create();

    foreach ($departments as $department) {
        $department->delete();
    }

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->filterTable('trashed', 1)
        ->selectTableRecords($departments)
        ->mountAction(TestAction::make(ForceDeleteBulkAction::class)->table()->bulk())
        ->assertActionMounted(TestAction::make(ForceDeleteBulkAction::class)->table()->bulk());
});

it('can permanently delete selected soft deleted records using `ForceDeleteBulkAction`', function (): void {
    $ticket = Ticket::factory()->create();
    $departments = Department::factory()->count(3)->hasAttached($ticket)->create();

    foreach ($departments as $department) {
        $department->delete();
    }

    foreach ($departments as $department) {
        assertSoftDeleted($department);
    }

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->filterTable('trashed', 1)
        ->callTableBulkAction(ForceDeleteBulkAction::class, $departments);

    foreach ($departments as $department) {
        assertDatabaseMissing('departments', ['id' => $department->getKey()]);
    }
});

it('can show success notification after force deleting records', function (): void {
    $ticket = Ticket::factory()->create();
    $departments = Department::factory()->count(2)->hasAttached($ticket)->create();

    foreach ($departments as $department) {
        $department->delete();
    }

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->filterTable('trashed', 1)
        ->callTableBulkAction(ForceDeleteBulkAction::class, $departments)
        ->assertNotified();
});

it('only force deletes selected records', function (): void {
    $ticket = Ticket::factory()->create();
    $selectedDepartments = Department::factory()->count(2)->hasAttached($ticket)->create();
    $unselectedDepartments = Department::factory()->count(2)->hasAttached($ticket)->create();

    foreach ([$selectedDepartments, $unselectedDepartments] as $departments) {
        foreach ($departments as $department) {
            $department->delete();
        }
    }

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->filterTable('trashed', 1)
        ->callTableBulkAction(ForceDeleteBulkAction::class, $selectedDepartments);

    foreach ($selectedDepartments as $department) {
        assertDatabaseMissing('departments', ['id' => $department->getKey()]);
    }

    foreach ($unselectedDepartments as $department) {
        assertSoftDeleted($department);
    }
});

it('force deletes the other records in a database transaction when a query fails for one of them', function (): void {
    $ticket = Ticket::factory()->create();
    [$firstDepartment, $failingDepartment, $lastDepartment] = Department::factory()->count(3)->hasAttached($ticket)->create()->each->delete()->all();
    Exceptions::fake();

    // PostgreSQL aborts the transaction when a query fails.
    Department::forceDeleting(static fn (Department $department): bool => (! $department->is($failingDepartment)) || DB::table('departments')->insert(['id' => $department->getKey()]));

    ForceDeleteBulkAction::configureUsing(
        static fn (ForceDeleteBulkAction $action): ForceDeleteBulkAction => $action->databaseTransaction(),
        during: static fn () => livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->filterTable('trashed', 1)
            ->callTableBulkAction(ForceDeleteBulkAction::class, [$firstDepartment, $failingDepartment, $lastDepartment]),
    );

    expect(Department::withTrashed()->pluck('id')->all())->toBe([$failingDepartment->getKey()]);

    Exceptions::assertReportedCount(1);
});

it('returns `forceDelete` from `getDefaultName()`', function (): void {
    expect(ForceDeleteBulkAction::getDefaultName())->toBe('forceDelete');
});
