<?php

use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\EditTicket;
use Filament\Tests\Fixtures\Resources\Tickets\RelationManagers\DepartmentsRelationManager;
use Filament\Tests\Panels\Resources\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

use function Filament\Tests\livewire;
use function Pest\Laravel\assertNotSoftDeleted;
use function Pest\Laravel\assertSoftDeleted;

uses(TestCase::class);

it('can render `RestoreBulkAction`', function (): void {
    $ticket = Ticket::factory()->create();

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->assertActionExists(TestAction::make(RestoreBulkAction::class)->table()->bulk());
});

it('can mount `RestoreBulkAction` confirmation modal', function (): void {
    $ticket = Ticket::factory()->create();
    $departments = Department::factory()->count(3)->hasAttached($ticket)->create();

    foreach ($departments as $department) {
        $department->delete();
    }

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->filterTable('trashed', 1)
        ->selectTableRecords($departments)
        ->mountAction(TestAction::make(RestoreBulkAction::class)->table()->bulk())
        ->assertActionMounted(TestAction::make(RestoreBulkAction::class)->table()->bulk());
});

it('can restore selected soft deleted records using `RestoreBulkAction`', function (): void {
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
        ->callTableBulkAction(RestoreBulkAction::class, $departments);

    foreach ($departments as $department) {
        assertNotSoftDeleted($department);
    }
});

it('can show success notification after restoring records', function (): void {
    $ticket = Ticket::factory()->create();
    $departments = Department::factory()->count(2)->hasAttached($ticket)->create();

    foreach ($departments as $department) {
        $department->delete();
    }

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->filterTable('trashed', 1)
        ->callTableBulkAction(RestoreBulkAction::class, $departments)
        ->assertNotified();
});

it('only restores selected records', function (): void {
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
        ->callTableBulkAction(RestoreBulkAction::class, $selectedDepartments);

    foreach ($selectedDepartments as $department) {
        assertNotSoftDeleted($department);
    }

    foreach ($unselectedDepartments as $department) {
        assertSoftDeleted($department);
    }
});

it('restores the other records in a database transaction when a query fails for one of them', function (): void {
    $ticket = Ticket::factory()->create();
    [$firstDepartment, $failingDepartment, $lastDepartment] = Department::factory()->count(3)->hasAttached($ticket)->create()->each->delete()->all();
    Exceptions::fake();

    // PostgreSQL aborts the transaction when a query fails.
    Department::restoring(static fn (Department $department): bool => (! $department->is($failingDepartment)) || DB::table('departments')->insert(['id' => $department->getKey()]));

    RestoreBulkAction::configureUsing(
        static fn (RestoreBulkAction $action): RestoreBulkAction => $action->databaseTransaction(),
        during: static fn () => livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
            ->filterTable('trashed', 1)
            ->callTableBulkAction(RestoreBulkAction::class, [$firstDepartment, $failingDepartment, $lastDepartment]),
    );

    expect(Department::onlyTrashed()->pluck('id')->all())->toBe([$failingDepartment->getKey()]);

    Exceptions::assertReportedCount(1);
});

it('returns `restore` from `getDefaultName()`', function (): void {
    expect(RestoreBulkAction::getDefaultName())->toBe('restore');
});
