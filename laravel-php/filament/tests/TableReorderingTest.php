<?php

namespace TableReordering;

use Filament\Actions\Action;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\TernaryFilter;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class Task extends Model
{
    public $timestamps = false;
}

enum TaskAttribute: string implements HasAttribute
{
    case Name = 'name';
    case Position = 'position';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Name => Attribute::make($this),
            self::Position => Attribute::make($this)
                ->authorizeView(static fn (): Response => request()->hasHeader('Private') ? Response::denyAsNotFound() : Response::allow())
                ->authorizeUpdate(static fn (Task | Record $record): Response => ($record instanceof Record ? $record->key : $record->id) === 14 ? Response::denyAsNotFound() : Response::allow()),
        };
    }
}

class Prioritize
{
    public array $calls = [];

    public function __invoke(array $data): void
    {
        $this->calls[] = $data;
    }
}

/**
 * @return array<string, mixed>
 */
function scenarios(): array
{
    return json_decode(file_get_contents(__DIR__ . '/../../../conformance/table-reordering.json'), true, flags: JSON_THROW_ON_ERROR);
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    DB::statement('create table tasks (id integer primary key, parent_id integer, name text, position integer)');
    DB::table('tasks')->insert(scenarios()['records']);
    $this->table = Table::make()->query(Task::query()->where('parent_id', 7))
        ->columns([TextColumn::make('name')->searchable()->sortable()])->paginated([2])->reorderable('position');
    $this->read = ['component' => 'table', 'method' => 'getRecords'];
    $this->save = ['component' => 'table', 'method' => 'reorderTable'];
    $this->url = '/admin/tasks';
});

it('reorders a scoped table and rejects a stale move', function (array $case): void {
    $table = $this->table->reorderable('tasks.position', direction: $case['direction'] ?? null)
        ->paginatedWhileReordering($case['paginated'] ?? false);
    Panel::make('admin')->pages([Page::make('tasks')->content([$table])])->register();
    $arguments = ['reordering' => true, ...$case['arguments']];
    $read = $this->read + ['arguments' => $arguments];
    $token = $this->postJson($this->url, $read)->assertOk()->assertJsonPath('result.records.*.key', $case['keys'])
        ->assertJsonPath('result.paginationPageOptions', ($case['paginated'] ?? false) ? [2] : [])
        ->assertJsonPath('result.reorderRecordsTriggerAction.props.label', 'Finish reordering records')->json('result.reorderToken');
    $save = $this->save + ['arguments' => $arguments + ['movedKey' => $case['movedKey'], 'toIndex' => $case['toIndex'], 'reorderToken' => $token]];
    $this->postJson($this->url, $save)->assertOk();
    expect(Task::orderBy('id')->pluck('position')->all())->toBe($case['positionsById']);
    $this->postJson($this->url, $read)->assertOk()->assertJsonPath('result.records.*.key', $case['order']);
    $this->postJson($this->url, $save)->assertConflict();
})->with(static function (): iterable {
    foreach (scenarios()['cases'] as $case) {
        yield $case['name'] => [$case];
    }
});

it('suspends default and requested grouping while reordering', function (): void {
    $table = $this->table->list(RecordList::make()->groups(['name'])->defaultGroup('name'));
    Panel::make('admin')->pages([Page::make('tasks')->content([$table])])->register();
    $arguments = ['reordering' => true];
    $token = $this->postJson($this->url, $this->read + ['arguments' => $arguments])->assertOk()
        ->assertJsonMissingPath('result.records.0.group')->assertJsonPath('result.records.*.key', ['13', '12', '11', '14'])->json('result.reorderToken');
    $arguments += ['grouping' => 'name', 'groupingDirection' => 'desc'];
    $this->postJson($this->url, $this->save + ['arguments' => $arguments + ['movedKey' => '14', 'toIndex' => 0, 'reorderToken' => $token]])->assertOk();
    expect(Task::where('parent_id', 7)->orderBy('position')->pluck('id')->all())->toBe([14, 13, 12, 11]);
    $this->postJson($this->url, $this->read)->assertOk()->assertJsonPath('result.records.0.group.id', 'name');
});

it('reorders more records than the request input limit in one move', function (): void {
    DB::table('tasks')->delete();

    foreach (array_chunk(range(1, 1001), 200) as $keys) {
        DB::table('tasks')->insert(array_map(static fn (int $id): array => ['id' => $id, 'position' => $id, 'parent_id' => 7], $keys));
    }
    Panel::make('admin')->pages([Page::make('tasks')->content([$this->table])])->register();
    $arguments = ['reordering' => true];
    $token = $this->postJson($this->url, $this->read + ['arguments' => $arguments])->assertOk()->json('result.reorderToken');
    $this->postJson($this->url, $this->save + ['arguments' => $arguments + ['movedKey' => '1001', 'toIndex' => 0, 'reorderToken' => $token]])->assertOk();
    expect(Task::orderBy('position')->pluck('id')->all())->toBe([1001, ...range(1, 1000)]);
});

it('rejects ambiguous slots, forged keys and changes to the original filter before invoking hooks', function (): void {
    $table = $this->table->filters([Filter::make('oak')->query(static fn (Builder $query) => $query->where('name', 'like', 'Oak%'))])
        ->beforeReordering(static fn () => abort(500));
    Panel::make('admin')->pages([Page::make('tasks')->content([$table])])->register();
    $arguments = ['reordering' => true, 'filters' => ['oak' => true]];
    $read = $this->read + ['arguments' => $arguments];
    $token = $this->postJson($this->url, $read)->assertOk()->assertJsonPath('result.records.*.key', ['13', '11', '14'])->json('result.reorderToken');

    foreach ([['11', 3], ['14', -1], ['15', 0], ['12', 1]] as [$movedKey, $toIndex]) {
        $this->postJson($this->url, $this->save + ['arguments' => $arguments + compact('movedKey', 'toIndex') + ['reorderToken' => $token]])->assertConflict();
    }
    $this->postJson($this->url, $this->save + ['arguments' => ['reordering' => true, 'movedKey' => '12', 'toIndex' => 0, 'reorderToken' => $token]])->assertConflict();
    Task::whereKey(14)->update(['position' => 8]);
    $token = $this->postJson($this->url, $read)->assertOk()->json('result.reorderToken');
    $this->postJson($this->url, $this->save + ['arguments' => $arguments + ['movedKey' => '14', 'toIndex' => 0, 'reorderToken' => $token]])->assertUnprocessable();
});

it("preserves positions hidden by a ternary filter's blank query", function (): void {
    $oak = static fn (Builder $query): Builder => $query->where('name', 'like', 'Oak%');
    $table = $this->table->filters([TernaryFilter::make('oak')->queries($oak, static fn (Builder $query): Builder => $query->where('name', 'not like', 'Oak%'), $oak)]);
    Panel::make('admin')->pages([Page::make('tasks')->content([$table])])->register();
    $arguments = ['reordering' => true];
    $token = $this->postJson($this->url, $this->read + ['arguments' => $arguments])->assertOk()
        ->assertJsonPath('result.records.*.key', ['13', '11', '14'])->json('result.reorderToken');
    $this->postJson($this->url, $this->save + ['arguments' => $arguments + ['movedKey' => '13', 'toIndex' => 2, 'reorderToken' => $token]])->assertOk();
    expect(Task::orderBy('id')->pluck('position')->all())->toBe([4, 6, 12, 8, 5]);
});

it('rechecks resource permissions on the locked page and rolls back a failing hook', function (): void {
    $events = [];
    $table = Table::make()->columns([TextColumn::make('name')])->paginated([2])->paginationMode(PaginationMode::Cursor)
        ->reorderable('position')->paginatedWhileReordering()->authorizeReorder(static fn (): bool => ! request()->hasHeader('Deny'))
        ->beforeReordering(static function (array $order) use (&$events): void {
            $events[] = $order;
        })->afterReordering(static function (array $order) use (&$events): void {
            $events[] = $order;
            abort_if(request()->hasHeader('Rollback'), 409);
        });
    $resource = Resource::make(Task::class)->table($table)->modifyQueryUsing(static fn (Builder $query) => $query->where('parent_id', 7))
        ->authorizeReorderUsing(static fn (): Response => request()->hasHeader('Restricted') ? Response::denyAsNotFound() : Response::allow())
        ->authorizeRecordUsing(static fn (Task $record): Response => $record->name === 'Hidden' ? Response::denyAsNotFound() : Response::allow())
        ->authorizeEditUsing(static fn (Task $record): bool => $record->name !== 'Locked');
    Panel::make('admin')->resources([$resource])->pages([Page::make('tasks')->content([$resource->getTable()])])->register();
    $arguments = ['reordering' => true, 'page' => 2];
    $token = $this->postJson($this->url, ['component' => 'tasks', 'method' => 'getRecords', 'arguments' => $arguments])->assertOk()
        ->assertJsonPath('result.records.*.key', ['11', '14'])->json('result.reorderToken');
    $save = ['component' => 'tasks', 'method' => 'reorderTable', 'arguments' => $arguments + ['movedKey' => '14', 'toIndex' => 0, 'reorderToken' => $token]];
    $this->postJson($this->url, $save, ['Deny' => 'yes'])->assertForbidden();
    $this->postJson($this->url, $save, ['Restricted' => 'yes'])->assertNotFound();

    Task::whereKey(11)->update(['name' => 'Locked']);
    $this->postJson($this->url, $save)->assertForbidden();
    Task::whereKey(11)->update(['name' => 'Hidden']);
    $this->postJson($this->url, $save)->assertNotFound();
    expect($events)->toBe([]);
    Task::whereKey(11)->update(['name' => 'Oak']);
    $this->postJson($this->url, $save, ['Rollback' => 'yes'])->assertConflict();
    expect(Task::find(11)->position)->toBe(8)->and($events)->toBe([['14', '11'], ['14', '11']]);
    $this->postJson($this->url, $save)->assertOk();
    expect(Task::find(11)->position)->toBe(12);
});

it('rejects a position shared across the page boundary before running hooks', function (): void {
    Task::whereKey(12)->update(['position' => 8]);
    $table = $this->table->paginatedWhileReordering()->beforeReordering(static fn () => abort(500));
    Panel::make('admin')->pages([Page::make('tasks')->content([$table])])->register();
    $arguments = ['reordering' => true, 'page' => 2];
    $token = $this->postJson($this->url, $this->read + ['arguments' => $arguments])->assertOk()
        ->assertJsonPath('result.records.*.key', ['12', '14'])->json('result.reorderToken');
    $this->postJson($this->url, $this->save + ['arguments' => $arguments + ['movedKey' => '14', 'toIndex' => 0, 'reorderToken' => $token]])->assertUnprocessable();
});

it('honors the update decision for a position attribute whether displayed or not', function (bool $displayed): void {
    $resource = Resource::make(Task::class)->attributes(TaskAttribute::class)
        ->table(Table::make()->columns([TextColumn::make('name'), ...$displayed ? [TextColumn::make('position')] : []])->reorderable('position'));
    Panel::make('admin')->resources([$resource])->pages([Page::make('tasks')->content([$resource->getTable()])])->register();
    $arguments = ['reordering' => true];
    $this->postJson($this->url, ['component' => 'tasks', 'method' => 'getRecords', 'arguments' => $arguments], ['Private' => 'yes'])
        ->assertOk()->assertJsonMissingPath('result.reorderRecordsTriggerAction')->assertJsonMissingPath('result.reorderToken');
    $token = $this->postJson($this->url, ['component' => 'tasks', 'method' => 'getRecords', 'arguments' => $arguments])->assertOk()->json('result.reorderToken');
    $this->postJson($this->url, ['component' => 'tasks', 'method' => 'reorderTable', 'arguments' => $arguments + [
        'movedKey' => '14', 'toIndex' => 0, 'reorderToken' => $token,
    ]])->assertNotFound();
    expect(Task::find(14)->position)->toBe(12);
})->with([true, false]);

it('checks the bound position even when excluded from the display', function (bool $custom): void {
    $table = $custom ? Table::make()->records(static fn (): array => [11 => ['position' => 8], 14 => ['position' => 12]])
        ->reorderable('position')->reorderRecordsUsing(Action::make('prioritize')->action(Prioritize::class)) : $this->table;
    $table->columns([TextColumn::make('name'), TextColumn::fromAttribute(TaskAttribute::Position)])
        ->beforeReordering(static fn () => abort(500));
    Panel::make('admin')->pages([Page::make('tasks')->content([$table])])->register();
    $arguments = ['reordering' => true];
    $read = $this->read + ['arguments' => $arguments];
    $this->postJson($this->url, $read, ['Private' => 'yes'])->assertOk()->assertJsonMissingPath('result.reorderRecordsTriggerAction')->assertJsonMissingPath('result.reorderToken');
    $token = $this->postJson($this->url, $read)->assertOk()->json('result.reorderToken');
    $save = $this->save + ['arguments' => $arguments + ['movedKey' => '14', 'toIndex' => 0, 'reorderToken' => $token]];
    $this->postJson($this->url, $save, ['Private' => 'yes'])->assertNotFound();
    $this->postJson($this->url, $save)->assertNotFound();
})->with([true, false]);

it('rejects ambiguous positions and mismatched custom pages before hooks', function (array $neighbor, int $status, array $headers = []): void {
    $table = Table::make()->columns([TextColumn::make('position')])->paginated([2])->paginatedWhileReordering()
        ->records(static fn (int $page, int $recordsPerPage): LengthAwarePaginator => new LengthAwarePaginator(
            $page === 1 ? [30 => ['position' => 1], 10 => ['position' => 2]] : $neighbor,
            3,
            request()->hasHeader('WrongSize') ? 3 : $recordsPerPage,
            request()->hasHeader('WrongPage') && $page === 2 ? 1 : $page,
        ))->reorderable('position')->reorderRecordsUsing(Action::make('prioritize')->action(Prioritize::class))
        ->beforeReordering(static fn () => abort(500));
    Panel::make('admin')->pages([Page::make('tasks')->content([$table])])->register();
    $arguments = ['reordering' => true];
    $token = $this->postJson($this->url, $this->read + ['arguments' => $arguments])->assertOk()->json('result.reorderToken');
    $this->postJson($this->url, $this->save + ['arguments' => $arguments + ['movedKey' => '10', 'toIndex' => 0, 'reorderToken' => $token]], $headers)->assertStatus($status);
})->with([
    'tied position' => [[20 => ['position' => 2]], 422],
    'missing page' => [[], 422],
    'wrong size' => [[20 => ['position' => 3]], 409, ['WrongSize' => 'yes']],
    'wrong neighbor' => [[20 => ['position' => 3]], 409, ['WrongPage' => 'yes']],
]);

it('binds a move to the repeater item that displayed the records', function (): void {
    $table = Table::make()->columns([TextColumn::make('name')])->records(static fn (): array => [1 => ['name' => 'Oak'], 2 => ['name' => 'Ash']])
        ->reorderable('position')->reorderRecordsUsing(Action::make('prioritize')->action(Prioritize::class))
        ->beforeReordering(static fn () => abort(500));
    $form = Form::make('form')->schema([Repeater::make('projects')->schema([$table])]);
    Panel::make('admin')->pages([Page::make('tasks')->content([$form])])->register();
    $state = ['projects' => ['first', 'second']];
    $arguments = ['reordering' => true];
    $token = $this->postJson($this->url, ['component' => 'form.projects.first.table', 'method' => 'getRecords', 'state' => $state, 'arguments' => $arguments])->assertOk()->json('result.reorderToken');
    $this->postJson($this->url, ['component' => 'form.projects.second.table', 'method' => 'reorderTable', 'state' => $state, 'arguments' => $arguments + [
        'movedKey' => '2', 'toIndex' => 0, 'reorderToken' => $token,
    ]])->assertConflict();
});

it('runs the same application action inside and outside a custom table', function (): void {
    $handler = app()->instance(Prioritize::class, new Prioritize);
    $resource = Resource::make(Task::class)->actions([Action::make('prioritize')->authorize(static fn (): bool => ! request()->hasHeader('Deny'))->action(Prioritize::class)]);
    $action = $resource->getAction('prioritize');
    $table = Table::make()->columns([TextColumn::make('name')])->records(static fn (): array => ['01' => ['name' => 'Oak'], '1' => ['name' => 'Ash']])
        ->reorderable('position')->reorderRecordsUsing($action)
        ->reorderRecordsTriggerAction(static fn (Action $action, bool $isReordering): Action => $action
            ->button()->icon(null)->label($isReordering ? 'Done' : 'Prioritize')->hidden(request()->hasHeader('Hide')));
    Panel::make('admin')->resources([$resource])->pages([Page::make('tasks')->content([$table])])->register();
    $this->postJson($this->url, $this->read, ['Hide' => 'yes'])->assertOk()->assertJsonMissingPath('result.reorderRecordsTriggerAction');
    $this->postJson($this->url, $this->read)->assertOk()->assertJsonPath('result.reorderRecordsTriggerAction.props.label', 'Prioritize')
        ->assertJsonMissingPath('result.reorderRecordsTriggerAction.props.icon');
    $arguments = ['reordering' => true];
    $token = $this->postJson($this->url, $this->read + ['arguments' => $arguments])->assertOk()->assertJsonPath('result.reorderRecordsTriggerAction.props.label', 'Done')->json('result.reorderToken');
    $input = ['order' => ['1', '01'], 'positions' => [1, 2]];
    $save = $this->save + ['arguments' => $arguments + ['movedKey' => '1', 'toIndex' => 0, 'reorderToken' => $token]];
    $this->postJson($this->url, $save, ['Deny' => 'yes'])->assertForbidden();
    $this->postJson($this->url, $save)->assertOk();
    $action->run(data: $input);
    expect($handler->calls)->toBe([$input, $input]);
});
