<?php

namespace EditableColumns;

use Closure;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\Layout;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Testing\TestPage;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;

use function Filament\Testing\page;

class Report extends Model
{
    public $timestamps = false;

    protected $casts = ['approved' => 'boolean'];
}

enum ReportAttribute: string implements HasAttribute
{
    case Approved = 'approved';
    case Restricted = 'restricted';

    public function getAttribute(): Attribute
    {
        if ($this === self::Restricted) {
            return Attribute::make($this)->authorizeView(static fn ($record): Response => $record === null ? Response::deny() : Response::allow());
        }

        return Attribute::make($this)->label('Manager approval')
            ->authorizeView(static fn (?Report $record): Response => $record?->name === 'Private' ? Response::deny() : Response::allow())
            ->authorizeUpdate(static fn (Report $record): Response => $record->locked ? Response::deny() : Response::allow())
            ->rules(['accepted']);
    }
}

beforeEach(function (): void {
    DB::statement('create table reports (id integer primary key, name text, approved boolean, locked boolean)');
    DB::table('reports')->insert(['id' => 7, 'name' => 'Travel', 'approved' => false, 'locked' => false]);
    $this->requestBody = ['component' => 'reports', 'method' => 'updateTableColumnState', 'arguments' => ['key' => '7', 'column' => 'approved', 'input' => true]];
});

it('rechecks resource and attribute access on a fresh record before saving one attribute', function (): void {
    $events = [];
    $column = CheckboxColumn::fromAttribute(ReportAttribute::Approved)
        ->rules(static fn (Report $record): array => $record->name === 'Draft' ? ['declined'] : [])
        ->validationMessages(['declined' => 'Finish the report first.'])
        ->beforeStateUpdated(static function (Report $record, bool $state) use (&$events): void {
            $events[] = [$record->approved, $state];
        })
        ->afterStateUpdated(static function (Report $record, bool $state) use (&$events): void {
            $events[] = [$record->approved, $state];
        });
    $resource = Resource::make(Report::class)
        ->authorizeEditUsing(static fn (Report $record): bool => $record->name !== 'Closed')
        ->table(Table::make()->columns([TextColumn::make('name'), $column]));
    Panel::make('admin')->resources([$resource])->pages([Page::make('overview')->content([$resource->getTable()])])->register();
    $read = ['component' => 'reports', 'method' => 'getRecords'];
    $this->postJson('/admin/overview', $read)->assertOk()
        ->assertJsonPath('result.columns.1.label', 'Manager approval')
        ->assertJsonPath('result.records.0.cells.1.props.disabled', false);

    foreach ([['locked' => true], ['locked' => false, 'name' => 'Closed']] as $changes) {
        Report::query()->update($changes);
        $this->postJson('/admin/overview', $this->requestBody)->assertForbidden();
        $this->postJson('/admin/overview', $read)->assertOk()->assertJsonPath('result.records.0.cells.1.props.disabled', true);
    }

    Report::query()->update(['name' => 'Private']);
    $this->postJson('/admin/overview', $read)->assertOk()
        ->assertJsonPath('result.records.0.cells.1.hidden', true)
        ->assertJsonMissingPath('result.records.0.cells.1.props.state');
    $page = page($this, '/admin/overview')->assertTableColumnVisible('approved');
    expect(static fn (): TestPage => $page->assertTableColumnStateSet('approved', null, 7))->toThrow(AssertionFailedError::class);
    $this->postJson('/admin/overview', $this->requestBody)->assertNotFound();

    Report::query()->update(['name' => 'Draft']);
    $this->postJson('/admin/overview', $this->requestBody)->assertUnprocessable()->assertJsonValidationErrors(['approved' => 'Finish the report first.']);
    Report::query()->update(['name' => 'Travel']);
    $this->postJson('/admin/overview', array_replace_recursive($this->requestBody, ['arguments' => ['input' => false]]))->assertUnprocessable();
    expect($events)->toBe([])->and(Report::find(7)->approved)->toBeFalse();

    $this->postJson('/admin/overview', $this->requestBody)->assertOk()->assertJsonPath('result.record.cells.1.props.state', true);
    expect($events)->toBe([[false, true], [true, true]])->and(Report::find(7)->approved)->toBeTrue();
});

it('rechecks the enclosing layout before saving a cell and rebuilds it after the edit', function (): void {
    $table = Table::make()->key('reports')->query(Report::query())->columns([
        TextColumn::make('name'),
        Layout\Panel::make([
            Layout\Stack::make([CheckboxColumn::make('approved')])
                ->visible(static fn (?Record $record): bool => $record !== null && ! $record->attributes['approved']),
        ])->collapsed(false)->extraAttributes(static fn (Table $table, Layout\Panel $panel, ?object $rowLoop): array => [
            'data-row' => $table->getKey() . '-' . $rowLoop?->parent?->iteration,
            'data-fields' => count($panel->getComponents()),
        ]),
    ]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', ['component' => 'reports', 'method' => 'getRecords'])->assertOk()
        ->assertJsonPath('result.records.0.layout.1.extraAttributes.data-row', 'reports-1')
        ->assertJsonPath('result.records.0.layout.1.extraAttributes.data-fields', '1')
        ->assertJsonPath('result.records.0.layout.1.collapsed', false);

    $this->postJson('/admin/overview', $this->requestBody)->assertOk()
        ->assertJsonPath('result.record.layout', [['name' => 'name']])
        ->assertJsonPath('result.record.cells.1.hidden', true);
    $this->postJson('/admin/overview', array_replace_recursive($this->requestBody, ['arguments' => ['input' => false]]))->assertNotFound();
    expect(Report::find(7)->approved)->toBeTrue();
});

it('keeps a hidden default sort query without allowing users to request it', function (): void {
    DB::table('reports')->insert(['id' => 8, 'name' => 'Expenses', 'approved' => false]);
    $table = Table::make()->key('reports')->query(Report::query())->columns([
        TextColumn::make('name'),
        Layout\Stack::make([CheckboxColumn::make('approved')->sortable(['approved', 'name'])])->hidden(),
    ])->defaultSort('approved');
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $read = ['component' => 'reports', 'method' => 'getRecords'];
    $this->postJson('/admin/overview', $read)->assertOk()->assertJsonPath('result.records.*.key', ['8', '7']);
    $this->postJson('/admin/overview', $read + ['arguments' => ['sort' => 'approved']])->assertUnprocessable();
});

it('keeps authorized inputs for visibility checks when the user hides the source column', function (): void {
    $table = Table::make()->key('reports')->query(Report::query())->columns([
        TextColumn::make('name'),
        TextColumn::make('locked')->toggleable(isToggledHiddenByDefault: true),
        CheckboxColumn::make('approved')->hidden(static fn (?Record $record): bool => (bool) ($record?->attributes['locked'] ?? false)),
    ]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $read = ['component' => 'reports', 'method' => 'getRecords'];
    $this->postJson('/admin/overview', $read)->assertOk()
        ->assertJsonPath('result.columns.*.name', ['name', 'approved'])
        ->assertJsonPath('result.records.0.cells.1.props.state', false);

    DB::table('reports')->update(['locked' => true]);
    $this->postJson('/admin/overview', $read)->assertOk()->assertJsonPath('result.records.0.cells.1.hidden', true);
    $this->postJson('/admin/overview', $this->requestBody)->assertNotFound();
    expect(Report::find(7)->approved)->toBeFalse();
});

it('edits only applied columns and refreshes cells in their displayed order', function (): void {
    $table = Table::make()->key('reports')->query(Report::query())->reorderableColumns()->columns([
        TextColumn::make('name'),
        CheckboxColumn::make('approved')->toggleable(isToggledHiddenByDefault: true),
    ]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $state = ['reordered' => true, 'columns' => [['name' => 'approved', 'visible' => true]]];
    $edit = $this->requestBody;
    $edit['arguments']['columnManager'] = $state;
    $this->postJson('/admin/overview', $edit)->assertNotFound();
    expect(Report::find(7)->approved)->toBeFalse();

    $this->postJson('/admin/overview', ['component' => 'reports', 'method' => 'getRecords', 'arguments' => ['columnManager' => $state]])
        ->assertOk()->assertJsonPath('result.columns.*.name', ['approved', 'name']);
    $this->postJson('/admin/overview', $this->requestBody)->assertOk()
        ->assertJsonPath('result.columns', ['approved', 'name'])
        ->assertJsonPath('result.record.cells.*.props.state', [true, 'Travel']);
});

it('removes the row when a saved record leaves the query and rejects stale keys', function (): void {
    $table = Table::make()->key('reports')->query(static fn (): Builder => Report::where('approved', false))
        ->columns([CheckboxColumn::make('approved')]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', array_replace_recursive($this->requestBody, ['arguments' => ['input' => 'invalid']]))->assertUnprocessable();
    $this->postJson('/admin/overview', $this->requestBody)->assertOk()->assertExactJson(['result' => ['record' => null]]);
    expect(Report::find(7)->approved)->toBeTrue();
    $this->postJson('/admin/overview', $this->requestBody)->assertNotFound();
});

it('keeps Laravel closure rules and does not write to a query alias', function (): void {
    $table = Table::make()->key('reports')->query(Report::query()->selectRaw('locked as restricted'))->columns([
        CheckboxColumn::make('restricted'),
        CheckboxColumn::make('approved')->rules([static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value) {
                $fail('Missing receipt.');
            }
        }]),
    ]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', ['component' => 'reports', 'method' => 'getRecords'])->assertOk()->assertJsonPath('result.records.0.cells.0.props.disabled', true);
    $this->postJson('/admin/overview', array_replace_recursive($this->requestBody, ['arguments' => ['column' => 'restricted']]))->assertForbidden();
    $this->postJson('/admin/overview', $this->requestBody)->assertUnprocessable()->assertJsonValidationErrors(['approved' => 'Missing receipt.']);
});

it('does not run the after hook when a custom save rejects the value', function (): void {
    $table = Table::make()->key('reports')->query(Report::query())->columns([
        CheckboxColumn::make('approved')
            ->updateStateUsing(static fn (): never => throw ValidationException::withMessages(['approved' => 'Missing receipt.']))
            ->afterStateUpdated(static fn (): never => throw new LogicException('Rejected updates must not run this hook.')),
    ]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', $this->requestBody)->assertUnprocessable()->assertJsonValidationErrors(['approved' => 'Missing receipt.']);
});

it('withholds a computed attribute denied without a record and rejects edits', function (): void {
    $table = Table::make()->key('reports')->records(static fn (): array => [7 => ['name' => 'Travel']])->columns([
        TextColumn::make('name'),
        CheckboxColumn::fromAttribute(ReportAttribute::Restricted)->state(true)->sortable(['approved'])
            ->updateStateUsing(static fn (): never => throw new LogicException('The attribute is hidden.')),
    ]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', ['component' => 'reports', 'method' => 'getRecords'])->assertOk()->assertJsonCount(1, 'result.columns');
    $this->postJson('/admin/overview', ['component' => 'reports', 'method' => 'getRecords', 'arguments' => ['sort' => 'restricted']])->assertUnprocessable()->assertJsonValidationErrors('arguments.sort');
    $this->postJson('/admin/overview', array_replace_recursive($this->requestBody, ['arguments' => ['column' => 'restricted']]))->assertNotFound();
});

it('does not retry a saved value when the row cannot be refreshed', function (): void {
    $table = Table::make()->key('reports')->query(static fn (): Builder => Report::find(7)->approved
        ? throw ValidationException::withMessages(['approved' => 'Refresh failed.'])
        : Report::query())->columns([CheckboxColumn::make('approved')]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', $this->requestBody)->assertServerError();
    expect(Report::find(7)->approved)->toBeTrue();
});

it('does not report a rejected after hook as retryable validation', function (): void {
    $table = Table::make()->key('reports')->query(Report::query())->columns([
        CheckboxColumn::make('approved')->afterStateUpdated(static fn (): never => throw ValidationException::withMessages(['approved' => 'Notification failed.'])),
    ]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', $this->requestBody)->assertServerError();
    expect(Report::find(7)->approved)->toBeTrue();
});

it('requires a custom save on a different connection', function (): void {
    config(['database.connections.archive' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::connection('archive')->statement('create table reports (id integer primary key, approved boolean, locked boolean)');
    DB::connection('archive')->table('reports')->insert(['id' => 7, 'approved' => false, 'locked' => false]);
    $table = Table::make()->key('reports')->query(Report::on('archive'))->columns([
        CheckboxColumn::make('approved')->beforeStateUpdated(static fn (): never => throw new LogicException('The connection is read-only.')),
        CheckboxColumn::make('locked')->updateStateUsing(static fn (Report $record, bool $state): bool => $record->forceFill(['locked' => $state])->save()),
    ]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', ['component' => 'reports', 'method' => 'getRecords'])->assertOk()
        ->assertJsonPath('result.records.0.cells.0.props.disabled', true)
        ->assertJsonPath('result.records.0.cells.1.props.disabled', false);
    $this->postJson('/admin/overview', $this->requestBody)->assertForbidden();
    $this->postJson('/admin/overview', array_replace_recursive($this->requestBody, ['arguments' => ['column' => 'locked']]))->assertOk();
    expect((bool) Report::on('archive')->find(7)->locked)->toBeTrue()->and((bool) Report::find(7)->locked)->toBeFalse();
});
