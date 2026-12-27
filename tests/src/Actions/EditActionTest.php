<?php

use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Livewire\ScopedTicketDepartmentsTable;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\HiddenDepartmentTicket;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Resources\Posts\Pages\EditPost;
use Filament\Tests\Fixtures\Resources\Tickets\Pages\EditTicket;
use Filament\Tests\Fixtures\Resources\Tickets\RelationManagers\DepartmentsRelationManager;
use Filament\Tests\Panels\Resources\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can render `EditAction`', function (): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->hasAttached($ticket)->create();

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->assertActionExists(TestAction::make(EditAction::class)->table($department));
});

it('can mount `EditAction` modal', function (): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->hasAttached($ticket)->create();

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->mountAction(TestAction::make(EditAction::class)->table($department))
        ->assertActionMounted(TestAction::make(EditAction::class)->table($department));
});

it('can fill form with record data in `EditAction`', function (): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->hasAttached($ticket)->create(['name' => 'Original Name']);

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->mountAction(TestAction::make(EditAction::class)->table($department))
        ->assertSchemaStateSet([
            'name' => 'Original Name',
        ]);
});

it('does not prefill hidden pivot attributes but saves explicitly submitted values', function (bool $isTranslatable): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->create();
    $ticket->departments()->attach($department, ['quantity' => 7, 'price' => 70]);
    $savedValues = [];
    HiddenDepartmentTicket::saving(static function (HiddenDepartmentTicket $pivot) use (&$savedValues): void {
        $savedValues[] = [$pivot->quantity, $pivot->price];
    });

    $component = livewire(ScopedTicketDepartmentsTable::class, ['ticketKey' => $ticket->getKey(), 'hasHiddenPivot' => true, 'isTranslatable' => $isTranslatable])
        ->mountAction(TestAction::make('edit')->table($department))
        ->assertSchemaStateSet(['quantity' => null, 'pivot_quantity' => null, 'created_at' => null, 'pivot_created_at' => null, 'price' => 70]);

    $component->fillForm(['quantity' => 9, 'price' => 99])->callMountedAction()->assertHasNoErrors();

    expect($ticket->departments()->first()->pivot->quantity)->toBe(9)
        ->and($ticket->departments()->first()->pivot->price)->toBe(99)
        ->and($savedValues)->toBe([[9, 99]]);
})->with([false, true]);

it('does not save a pivot when submitted schema state contains no pivot fields', function (): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->create();
    $ticket->departments()->attach($department, ['quantity' => 7, 'price' => 70]);
    $pivotSaves = 0;
    HiddenDepartmentTicket::saving(static function () use (&$pivotSaves): void {
        $pivotSaves++;
    });

    livewire(ScopedTicketDepartmentsTable::class, ['ticketKey' => $ticket->getKey(), 'hasHiddenPivot' => true, 'hasPivotFields' => false])
        ->mountAction(TestAction::make('edit')->table($department))
        ->fillForm(['name' => 'Renamed'])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect($department->fresh()->name)->toBe('Renamed')
        ->and($ticket->departments()->first()->pivot->quantity)->toBe(7)
        ->and($pivotSaves)->toBe(0);
});

it('can validate form data in `EditAction`', function (): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->hasAttached($ticket)->create();

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->callAction(TestAction::make(EditAction::class)->table($department), [
            'name' => null,
        ])
        ->assertHasFormErrors(['name' => ['required']]);
});

it('can update a record using `EditAction`', function (): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->hasAttached($ticket)->create(['name' => 'Original Name']);

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->callAction(TestAction::make(EditAction::class)->table($department), [
            'name' => $newName = Str::random(),
        ])
        ->assertHasNoFormErrors();

    expect($department->refresh()->name)->toBe($newName);
});

it('uses the mounted `EditAction` to fill and submit a form inside `Actions`', function (): void {
    $post = Post::factory()->create(['title' => 'Original title']);

    livewire(SchemaEditPostAction::class, ['record' => $post])
        ->mountAction(TestAction::make('edit')->schemaComponent('actions', schema: 'form')->arguments(['prefix' => 'Draft: ']))
        ->assertSchemaStateSet(['title' => 'Draft: Original title'])
        ->fillForm(['title' => 'Updated title'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertSet('receivedData', ['title' => 'Updated title']);

    expect($post->refresh()->title)->toBe('Updated title');
});

it('can show success notification after updating a record', function (): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->hasAttached($ticket)->create();

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->callAction(TestAction::make(EditAction::class)->table($department), [
            'name' => Str::random(),
        ])
        ->assertNotified();
});

it('does not update record when `EditAction` is cancelled', function (): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->hasAttached($ticket)->create(['name' => 'Original Name']);

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->mountAction(TestAction::make(EditAction::class)->table($department))
        ->fillForm([
            'name' => 'Changed Name',
        ])
        ->unmountAction()
        ->assertActionNotMounted();

    expect($department->refresh()->name)->toBe('Original Name');
});

it('can edit multiple records sequentially', function (): void {
    $ticket = Ticket::factory()->create();
    $department1 = Department::factory()->hasAttached($ticket)->create(['name' => 'Department 1']);
    $department2 = Department::factory()->hasAttached($ticket)->create(['name' => 'Department 2']);

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->callAction(TestAction::make(EditAction::class)->table($department1), [
            'name' => $newName1 = Str::random(),
        ])
        ->assertHasNoFormErrors()
        ->callAction(TestAction::make(EditAction::class)->table($department2), [
            'name' => $newName2 = Str::random(),
        ])
        ->assertHasNoFormErrors();

    expect($department1->refresh()->name)->toBe($newName1);
    expect($department2->refresh()->name)->toBe($newName2);
});

it('can set `mutateRecordDataUsing()` callback and returns fluent `$this`', function (): void {
    $action = EditAction::make();
    $callback = static fn (array $data): array => array_merge($data, ['extra' => 'value']);

    $result = $action->mutateRecordDataUsing($callback);

    expect($result)->toBe($action);
});

it('can clear `mutateRecordDataUsing()` with `null`', function (): void {
    $action = EditAction::make()
        ->mutateRecordDataUsing(static fn (array $data): array => $data)
        ->mutateRecordDataUsing(null);

    expect($action)->toBeInstanceOf(EditAction::class);
});

it('has `edit` as default name', function (): void {
    expect(EditAction::getDefaultName())->toBe('edit');
});

it('does not keep attributes on the record that were not saved by `EditAction`', function (Closure $rejectUpdate): void {
    $post = Post::factory()->create(['title' => 'Original title']);

    Post::updating($rejectUpdate);

    $page = livewire(EditPostWithEditAction::class, ['record' => $post->getKey()])
        ->callAction(EditAction::class, [
            'title' => 'Rejected title',
        ]);

    expect($page->instance()->getRecord())
        ->title->toBe('Original title')
        ->isDirty()->toBeFalse()
        ->and($post->refresh()->title)->toBe('Original title');
})->with([
    'model event throws a validation exception' => static fn (): never => throw ValidationException::withMessages(['mountedActions.0.data.title' => 'Rejected.']),
    'model event cancels the update' => static fn (): bool => false,
]);

it('preserves original record when `EditAction` is cancelled after filling form', function (): void {
    $ticket = Ticket::factory()->create();
    $department = Department::factory()->hasAttached($ticket)->create(['name' => 'Do Not Change']);

    livewire(DepartmentsRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => EditTicket::class])
        ->mountAction(TestAction::make(EditAction::class)->table($department))
        ->fillForm([
            'name' => 'Attempted Change',
        ])
        ->unmountAction()
        ->assertActionNotMounted();

    expect($department->refresh()->name)->toBe('Do Not Change');
});

it('returns fluent `$this` from `using()`', function (): void {
    $action = EditAction::make();

    expect($action->using(static fn () => null))->toBe($action);
});

class EditPostWithEditAction extends EditPost
{
    /**
     * @return array<EditAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->schema([
                    TextInput::make('title'),
                ]),
        ];
    }
}

class SchemaEditPostAction extends Livewire
{
    public Post $record;

    public array $receivedData = [];

    public function form(Schema $form): Schema
    {
        return $form->components([
            Actions::make([
                EditAction::make()
                    ->record(fn (): Post => $this->record)
                    ->schema([TextInput::make('title')->required()])
                    ->mutateRecordDataUsing(static fn (array $data, array $arguments): array => [
                        'title' => ($arguments['prefix'] ?? '') . $data['title'],
                    ])
                    ->using(function (Model $record, array $data): void {
                        $this->receivedData = $data;
                        $record->update($data);
                    }),
            ])->key('actions'),
        ]);
    }
}
