<?php

namespace Filament\Tests\SourceTables;

use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schemas\Method;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use LogicException;

enum InvoiceAttribute: string implements HasAttribute
{
    case Number = 'number';
    case Status = 'status';
    case Cost = 'cost';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Number => Attribute::make($this)->sortable(),
            self::Status => Attribute::make($this),
            self::Cost => Attribute::make($this)->sortable()->authorizeView(static fn (?array $record): Response => ($record['status'] ?? null) === 'paid' ? Response::deny() : Response::allow()),
        };
    }
}

it('uses the registered source list for table controls, requests and simple pagination', function (): void {
    $requests = [];
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)
        ->list(RecordList::make()
            ->searchable(['number'])->individuallySearchable(['number'])->splitSearchTerms(false)
            ->filters([SelectFilter::make('status')->options(['paid' => 'Paid', 'open' => 'Open'])->default('open')])
            ->groups(['status'])->sorts(['number'])->defaultSort('number', 'desc')
            ->paginated([1, 2])->paginationMode(PaginationMode::Simple))
        ->records(static function (?string $listSearch, array $searchColumns, array $searchWords, array $columnSearches, array $filters, ?string $grouping, string $groupingDirection, ?string $sortColumn, string $sortDirection, int $page, int $recordsPerPage) use (&$requests): Paginator {
            $requests[] = [$listSearch, $searchColumns, $searchWords, $columnSearches, $filters, $grouping, $groupingDirection, $sortColumn, $sortDirection, $page, $recordsPerPage];

            return new Paginator(['007' => ['number' => 'INV 007', 'status' => 'paid', 'cost' => 75], 'next' => []], $recordsPerPage, $page);
        });
    $resource = Resource::fromSource($source)->table(Table::make()->columns([TextColumn::make('number'), TextColumn::make('cost')]));
    $table = $resource->getTable();
    $table->methods(['controls' => Method::make($table->getControls(...))]);
    Panel::make('admin')->resources([$resource])->pages([Page::make('overview')->content([$table])])->register();

    $this->postJson('/admin/overview', ['component' => 'invoices', 'method' => 'controls'])->assertOk()
        ->assertJsonPath('result.searchable', true)->assertJsonPath('result.columns.0.individuallySearchable', true)
        ->assertJsonMissingPath('result.columns.1.individuallySearchable')
        ->assertJsonPath('result.columns.*.sortable', [true, false])->assertJsonPath('result.groups.0.id', 'status')
        ->assertJsonPath('result.appliedFilters.status', 'open')->assertJsonPath('result.paginationPageOptions', [1, 2]);
    expect($requests)->toBe([]);

    $read = ['component' => 'invoices', 'method' => 'getRecords'];

    foreach ([['sort' => 'cost'], ['grouping' => 'cost'], ['columnSearches' => ['cost' => '1']], ['filters' => ['status' => 'void']], ['perPage' => 3], ['search' => []], ['selectAll' => true], ['reordering' => true]] as $arguments) {
        $this->postJson('/admin/overview', $read + compact('arguments'))->assertUnprocessable();
    }
    expect($requests)->toBe([]);

    $this->postJson('/admin/overview', $read + ['arguments' => [
        'search' => '  INV 007 ', 'columnSearches' => ['number' => ' 0 '], 'filters' => ['status' => 'paid'],
        'grouping' => 'status', 'groupingDirection' => 'desc', 'sort' => 'number', 'direction' => 'asc', 'page' => 2, 'perPage' => 1,
    ]])->assertOk()->assertJsonPath('result.search', 'INV 007')->assertJsonPath('result.columnSearches.number', '0')
        ->assertJsonPath('result.records.0.key', '007')->assertJsonPath('result.records.0.group.key', 'paid')
        ->assertJsonPath('result.records.0.cells.*.props.state', ['INV 007', null])
        ->assertJsonPath('result.page', 2)->assertJsonPath('result.hasMore', true)->assertJsonMissingPath('result.total');
    expect($requests)->toBe([['INV 007', ['number'], ['INV 007'], ['number' => '0'], ['status' => 'paid'], 'status', 'desc', 'number', 'asc', 2, 1]]);
});

it('rechecks the registered list when polling and resolving a source record action', function (): void {
    $rows = [0 => ['number' => 'INV-0', 'status' => 'open', 'cost' => 75], 'a:b' => ['number' => 'INV-2', 'status' => 'paid'], 'denied' => ['number' => 'Other', 'status' => 'private']];
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)
        ->list(RecordList::make()->searchable(['number'])->individuallySearchable(['number'])->paginated([1, 2]))
        ->records(static function () use (&$rows): array {
            return $rows;
        });
    $resource = Resource::fromSource($source)->authorizeRecordUsing(static fn (Record $record): bool => $record->attributes['status'] !== 'private')->table(Table::make()
        ->columns([TextColumn::make('number'), TextColumn::make('cost')])
        ->poll('10s')
        ->recordActions([Action::make('inspect')->label(static fn (Record $record): string => $record->attributes['status'])
            ->action(static fn (Record $record): string => $record->attributes['number'])])
        ->recordAction('inspect'));
    $table = $resource->getTable();
    $resource->list(RecordList::make()->only(['number'])->paginated([2])->searchable([])->individuallySearchable([])->sorts([]));
    Panel::make('admin')->resources([$resource])->pages([Page::make('overview')->content([$table])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.columns.*.name', ['number'])
        ->assertJsonPath('props.page.schema.0.props.columns.0.sortable', false)
        ->assertJsonMissingPath('props.page.schema.0.props.searchable')
        ->assertJsonMissingPath('props.page.schema.0.props.columns.0.individuallySearchable')
        ->assertJsonPath('props.page.schema.0.props.paginationPageOptions', [2])
        ->assertJsonPath('props.page.schema.0.props.total', 2)
        ->assertJsonPath('props.page.schema.0.props.records.*.key', ['0', 'a:b'])
        ->assertJsonPath('props.page.schema.0.props.records.0.recordActions.0.props.label', 'open')
        ->assertJsonPath('props.page.schema.0.props.records.0.recordAction', 'invoices.recordActions-30.inspect');

    $action = ['component' => 'invoices.recordActions-30.inspect', 'method' => 'action', 'table' => ['component' => 'invoices', 'key' => '0']];
    $this->postJson('/admin/overview', $action)->assertOk()->assertJsonPath('result', 'INV-0');
    $action['table']['search'] = 'invoice';
    $this->postJson('/admin/overview', $action)->assertUnprocessable();
    unset($action['table']['search'], $rows[0]);
    $this->postJson('/admin/overview', $action)->assertNotFound();
    $this->postJson('/admin/overview', ['component' => 'invoices', 'method' => 'filament:refresh'])->assertOk()
        ->assertJsonPath('result.pollingInterval', 10000)->assertJsonPath('result.props.records.*.key', ['a:b']);
});

it('scopes source cursors to the active list and keeps required column inputs private', function (): void {
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)
        ->list(RecordList::make()->paginated([1])->paginationMode(PaginationMode::Cursor))
        ->records(static function (?string $list, int | string $page): CursorPaginator {
            expect($list)->toBe('paid');
            $position = is_string($page) ? Cursor::fromEncoded($page) : null;
            $rows = [['number' => 'A', 'status' => 'paid'], ['number' => 'B', 'status' => 'paid']];
            $paginator = new CursorPaginator($position === null ? $rows : array_slice($rows, 1), 1, $position, ['parameters' => ['number']]);

            return $paginator->setCollection($paginator->getCollection()->keyBy('number'));
        });
    $resource = Resource::fromSource($source)->lists(['paid' => RecordList::make()])->table(Table::make()->columns([
        TextColumn::make('number'),
        TextColumn::make('summary')->state(static fn (Record $record): string => implode(':', $record->attributes)),
        TextColumn::make('paid')->requires(['status'])->state(static fn (Record $record): bool => $record->attributes['status'] === 'paid'),
    ]));
    $table = $resource->getTable()->listTabs(['all' => ListTab::make(), 'paid' => ListTab::make()->list('paid')], 'paid');
    Panel::make('admin')->resources([$resource])->pages([Page::make('overview')->content([$table])])->register();
    $read = ['component' => 'invoices', 'method' => 'getRecords'];
    $cursor = $this->postJson('/admin/overview', $read)->assertOk()
        ->assertJsonPath('result.activeTab', 'paid')->assertJsonPath('result.records.0.cells.*.props.state', ['A', 'A', true])->json('result.nextCursor');
    expect($cursor)->toBeString();
    $this->postJson('/admin/overview', $read + ['arguments' => ['tab' => 'all', 'cursor' => $cursor]])
        ->assertUnprocessable()->assertJsonValidationErrors('arguments.cursor');
    $this->postJson('/admin/overview', $read + ['arguments' => ['cursor' => $cursor]])
        ->assertOk()->assertJsonPath('result.records.0.key', 'B')->assertJsonPath('result.nextCursor', null);
});

it('rejects unsupported source table configuration before reading records', function (string $setting): void {
    $this->withoutExceptionHandling();
    $resource = Resource::fromSource(DataSource::make('invoices')->attributes(InvoiceAttribute::class)
        ->list(RecordList::make()->paginated([1]))
        ->records(static fn (): never => throw new LogicException('Unexpected read.')))
        ->table(Table::make()->columns([TextColumn::make('number')]));
    $table = $resource->getTable();
    match ($setting) {
        'query' => $table->listTabs(['all' => ListTab::make()->modifyQueryUsing(static fn (): never => throw new LogicException('Unexpected query.'))], 'all'),
        'badge' => $table->listTabs(['all' => ListTab::make()->badge()], 'all'),
        'reorder' => $table->reorderable('number'),
        'bulk' => $table->toolbarActions([BulkAction::make('archive')]),
        'page sizes' => $table->paginated([1, 2]),
        'sort' => $table->columns([TextColumn::make('status')->sortable()]),
        'search' => $table->columns([TextColumn::make('number')->searchable()]),
        'individual search' => $table->columns([TextColumn::make('number')->searchable(isIndividual: true, isGlobal: false)]),
    };
    Panel::make('admin')->resources([$resource])->pages([Page::make('overview')->content([$table])])->register();

    expect(fn () => $this->get('/admin/overview', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, match ($setting) {
            'query', 'badge', 'reorder', 'bulk' => 'model-backed resource table',
            default => $setting,
        });
})->with(['query', 'badge', 'reorder', 'bulk', 'page sizes', 'sort', 'search', 'individual search']);
