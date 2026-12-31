<?php

namespace Filament\Tables\Concerns;

use Filament\Support\ArrayRecord;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use LogicException;

use function Livewire\invade;

trait HasRecords
{
    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    protected bool $allowsDuplicates = false;

    protected Collection | Paginator | CursorPaginator | null $cachedTableRecords = null;

    protected bool $shouldApplyTableColumnRelationshipAggregates = true;

    protected bool $shouldFilterTableQueryForExport = true;

    #[Unexposed]
    public function getFilteredTableQuery(): ?Builder
    {
        $query = $this->getTable()->getQuery();

        if (! $query) {
            return null;
        }

        $shouldApplyTableColumnRelationshipAggregates = $this->shouldApplyTableColumnRelationshipAggregates;
        $this->shouldApplyTableColumnRelationshipAggregates = true;

        try {
            return $this->filterTableQuery($query);
        } finally {
            $this->shouldApplyTableColumnRelationshipAggregates = $shouldApplyTableColumnRelationshipAggregates;
        }
    }

    #[Unexposed]
    public function filterTableQuery(Builder $query): Builder
    {
        $this->applyFiltersToTableQuery($query);

        $this->applySearchToTableQuery($query);

        foreach ($this->getTable()->getVisibleColumns() as $column) {
            if ($this->shouldApplyTableColumnRelationshipAggregates) {
                $column->applyRelationshipAggregates($query);
            }

            if ($this->getTable()->isGroupsOnly()) {
                continue;
            }

            $column->applyEagerLoading($query);
        }

        return $query;
    }

    #[Unexposed]
    public function getFilteredSortedTableQuery(): ?Builder
    {
        $query = $this->getFilteredTableQuery();

        if (! $query instanceof Builder) {
            return null;
        }

        $this->applyGroupingToTableQuery($query);

        $this->applySortingToTableQuery($query);

        return $query;
    }

    #[Unexposed]
    public function getTableQueryForExport(): Builder
    {
        $query = $this->getTable()->getQuery();

        if ($this->getTable()->hasPivotRecordKeys()) {
            // Without an explicit selection, the pivot table's `id` would replace the key of the related record.
            $this->getTable()->selectPivotDataInQuery($query);
            $query->addSelect("{$this->getQualifiedTablePivotKeyName()} as filament_pivot_key");
        }

        if ($this->shouldFilterTableQueryForExport) {
            $this->applyFiltersToTableQuery($query);
            $this->applySearchToTableQuery($query);
        } else {
            $this->applyFilterBaseQueriesToTableQuery($query);
        }

        foreach ($this->getTable()->getVisibleColumns() as $column) {
            $column->applyRelationshipAggregates($query);
        }

        $this->applySortingToTableQuery($query);

        if ($this->getTable()->hasPivotRecordKeys() && $this->getTable()->hasDefaultKeySort()) {
            $this->applyPivotRecordKeySortToTableQuery($query);
        }

        return $query;
    }

    #[Unexposed]
    public function getTableQueryForBulkExport(): Builder
    {
        $shouldFilterTableQueryForExport = $this->shouldFilterTableQueryForExport;

        // Records can stay selected after the filters or search have changed, so
        // they must not be excluded from the export by the current ones.
        $this->shouldFilterTableQueryForExport = $this->getTable()->shouldDeselectAllRecordsWhenFiltered();

        try {
            return $this->getTableQueryForExport();
        } finally {
            $this->shouldFilterTableQueryForExport = $shouldFilterTableQueryForExport;
        }
    }

    protected function hydratePivotRelationForTableRecords(EloquentCollection | Paginator | CursorPaginator $records): EloquentCollection | Paginator | CursorPaginator
    {
        $table = $this->getTable();
        $relationship = $table->getRelationship();

        if ($relationship instanceof BelongsToMany) {
            invade($relationship)->hydratePivotRelation($records->all());

            foreach ($records as $record) {
                $pivotAccessor = $relationship->getPivotAccessor();
                $pivot = $record->relationLoaded($pivotAccessor) ? $record->getRelation($pivotAccessor) : $relationship->newPivot();
                $hiddenPivotAttributes = $pivot->getHidden();

                $record->makeHidden([
                    ...$hiddenPivotAttributes,
                    ...array_map(static fn (string $attribute): string => "pivot_{$attribute}", $hiddenPivotAttributes),
                ]);
            }
        }

        return $records;
    }

    #[Unexposed]
    public function getTableRecords(): Collection | Paginator | CursorPaginator
    {
        if (! $this->getTable()->hasQuery()) {
            if ($this->cachedTableRecords) {
                return $this->cachedTableRecords;
            }

            $sortColumn = $this->getTableSortColumn();
            $sortDirection = $this->getTableSortDirection();

            if ($sortColumn && $this->getTable()->getColumn($sortColumn)?->isToggledHidden()) {
                $sortColumn = null;
                $sortDirection = null;
            }

            $records = $this->getTable()->evaluate($this->getTable()->getDataSource(), [
                'columnSearches' => fn (): array => $this->getTableColumnSearches(),
                'filters' => fn (): ?array => $this->tableFilters,
                'page' => fn (): int | string => $this->getTablePage(),
                'recordsPerPage' => fn (): int | string => $this->getTableRecordsPerPage(),
                'search' => fn (): ?string => $this->getTableSearch(),
                'sort' => static fn (): array => [$sortColumn, $sortDirection],
                'sortColumn' => static fn (): ?string => $sortColumn,
                'sortDirection' => static fn (): ?string => $sortDirection,
            ]);

            if (is_array($records)) {
                $collection = collect($records);
            } elseif (
                ($records instanceof Paginator || $records instanceof CursorPaginator) &&
                method_exists($records, 'getCollection')
            ) {
                $collection = $records->getCollection();
            } else {
                $collection = $records;
            }

            $collection = $collection->mapWithKeys(function (array | Model $record, string | int $key): array {
                if ($record instanceof Model) {
                    return [$record->getKey() => $record];
                }

                $keyName = ArrayRecord::getKeyName();

                $record[$keyName] ??= $key;
                $record[$keyName] = (string) $record[$keyName];

                return [$record[$keyName] => $record];
            });

            if (
                ($records instanceof Paginator || $records instanceof CursorPaginator) &&
                method_exists($records, 'setCollection')
            ) {
                $records->setCollection($collection);
            } else {
                $records = $collection;
            }

            return $this->cachedTableRecords = $records;
        }

        if ($translatableContentDriver = $this->makeFilamentTranslatableContentDriver()) {
            $setRecordLocales = function (EloquentCollection | Paginator | CursorPaginator $records) use ($translatableContentDriver): EloquentCollection | Paginator | CursorPaginator {
                $records->transform(fn (Model $record) => $translatableContentDriver->setRecordLocale($record));

                return $records;
            };
        } else {
            $setRecordLocales = fn (EloquentCollection | Paginator | CursorPaginator $records): EloquentCollection | Paginator | CursorPaginator => $records;
        }

        if ($this->cachedTableRecords) {
            return $setRecordLocales($this->cachedTableRecords);
        }

        $query = $this->getFilteredSortedTableQuery();

        if (! $query) {
            $livewireClass = $this::class;

            throw new LogicException("Table [{$livewireClass}] must have a [query()], [relationship()], or [records()].");
        }

        if ($this->getTable()->hasPivotRecordKeys()) {
            $query = $this->applyPivotRecordKeyToTableQuery($query);
        }

        if (
            (! $this->getTable()->isPaginated()) ||
            ($this->isTableReordering() && (! $this->getTable()->isPaginatedWhileReordering()))
        ) {
            return $setRecordLocales($this->cachedTableRecords = $this->hydratePivotRelationForTableRecords($query->get()));
        }

        $records = $this->paginateTableQuery($query->clone());

        if ($this->isTablePageOutOfRange($records)) {
            $this->setLivewirePage($this->getFallbackTablePage($records, $query), $this->getTablePaginationPageName());

            $records = $this->paginateTableQuery($query);
        }

        return $setRecordLocales($this->cachedTableRecords = $this->hydratePivotRelationForTableRecords($records));
    }

    /**
     * @return Model | array<string, mixed> | null
     */
    protected function resolveTableRecord(?string $key): Model | array | null
    {
        if ($key === null) {
            return null;
        }

        if (! $this->getTable()->hasQuery()) {
            return $this->getTable()->getRecords()[$key] ?? null;
        }

        if (! ($this->getTable()->getRelationship() instanceof BelongsToMany)) {
            $query = $this->applyFiltersToTableQuery(
                $this->getTable()->getQuery(isResolvingRecord: true),
                isResolvingRecord: true,
            );

            // Record callbacks may depend on aggregates from hidden columns too.
            foreach ($this->getTable()->getColumns() as $column) {
                $column->applyRelationshipAggregates($query);
            }

            return $query->find($key);
        }

        $relationship = $this->getTable()->getRelationship();

        $pivotClass = $relationship->getPivotClass();
        $pivotKeyName = app($pivotClass)->getKeyName();

        $table = $this->getTable();

        $relationshipQuery = $relationship->getQuery();
        $table->applyQueryScopes($relationshipQuery, isResolvingRecord: true);
        $this->applyFiltersToTableQuery($relationshipQuery, isResolvingRecord: true);

        $query = $table->allowsDuplicates() ?
            $relationship->wherePivot($pivotKeyName, $key) :
            $relationship->where($relationship->getRelated()->getQualifiedKeyName(), $key);

        foreach ($table->getColumns() as $column) {
            $column->applyRelationshipAggregates($query);
        }

        if ($table->hasPivotRecordKeys()) {
            $this->applyPivotRecordKeyToTableQuery($query->getQuery());
        }

        $record = $table->selectPivotDataInQuery($query)->first();

        if (! $record) {
            return null;
        }

        $record->setRawAttributes($record->getRawOriginal());
        $pivotAccessor = $relationship->getPivotAccessor();
        $pivot = $record->relationLoaded($pivotAccessor) ? $record->getRelation($pivotAccessor) : $relationship->newPivot();
        $hiddenPivotAttributes = $pivot->getHidden();

        return $record->makeHidden([
            ...$hiddenPivotAttributes,
            ...array_map(static fn (string $attribute): string => "pivot_{$attribute}", $hiddenPivotAttributes),
        ]);
    }

    /**
     * @return Model | array<string, mixed> | null
     */
    #[Unexposed]
    public function getTableRecord(?string $key): Model | array | null
    {
        $record = $this->resolveTableRecord($key);

        if ($record && filled($this->getActiveTableLocale())) {
            $this->makeFilamentTranslatableContentDriver()->setRecordLocale($record);
        }

        return $record;
    }

    /**
     * @param  Model | array<string, mixed>  $record
     */
    #[Unexposed]
    public function getTableRecordKey(Model | array $record): string
    {
        if (is_array($record)) {
            return $record[ArrayRecord::getKeyName()] ?? throw new LogicException('Record arrays must have a unique [key] entry for identification.');
        }

        $table = $this->getTable();

        if (! $table->hasPivotRecordKeys()) {
            return $record->getKey();
        }

        if (array_key_exists('filament_pivot_key', $record->getAttributes())) {
            return $record->getAttribute('filament_pivot_key');
        }

        /** @var BelongsToMany $relationship */
        $relationship = $table->getRelationship();

        $pivotClass = $relationship->getPivotClass();
        $pivotKeyName = app($pivotClass)->getKeyName();

        return $record->getAttributeValue($pivotKeyName);
    }

    protected function getQualifiedTablePivotKeyName(): string
    {
        /** @var BelongsToMany $relationship */
        $relationship = $this->getTable()->getRelationship();

        return $relationship->qualifyPivotColumn(app($relationship->getPivotClass())->getKeyName());
    }

    protected function applyPivotRecordKeySortToTableQuery(Builder $query): Builder
    {
        $qualifiedKeyName = $this->getQualifiedTablePivotKeyName();
        $orders = $query->getQuery()->orders ?? [];
        $orderColumns = array_column($orders, 'column');

        if (
            in_array($qualifiedKeyName, $orderColumns, true) ||
            in_array('filament_pivot_key', $orderColumns, true)
        ) {
            return $query;
        }

        // Duplicates share the key of their related record, so only the pivot key keeps them in a consistent order across pages.
        return $query->orderBy($qualifiedKeyName, Arr::last($orders)['direction'] ?? 'asc');
    }

    protected function applyPivotRecordKeyToTableQuery(Builder $query): Builder
    {
        $qualifiedKeyName = $this->getQualifiedTablePivotKeyName();
        $query->addSelect("{$qualifiedKeyName} as filament_pivot_key");

        $isCursorPaginated = $this->getTable()->getPaginationMode() === PaginationMode::Cursor;

        if ($isCursorPaginated || $this->getTable()->hasDefaultKeySort()) {
            $this->applyPivotRecordKeySortToTableQuery($query);
        }

        if ($isCursorPaginated) {
            foreach ($query->getQuery()->orders ?? [] as $orderIndex => $order) {
                if (($order['column'] ?? null) === $qualifiedKeyName) {
                    $query->getQuery()->orders[$orderIndex]['column'] = 'filament_pivot_key';
                }
            }
        }

        return $query->withGlobalScope('filamentPivotRecordKey', function (Builder $query) use ($qualifiedKeyName): void {
            $this->getTable()->selectPivotDataInQuery($query);
            $query->addSelect("{$qualifiedKeyName} as filament_pivot_key");
        });
    }

    #[Unexposed]
    public function getAllTableRecordsCount(): int
    {
        if ($this->cachedTableRecords instanceof LengthAwarePaginator) {
            return $this->cachedTableRecords->total();
        }

        return $this->getFilteredTableQuery()->count();
    }

    #[Unexposed]
    public function flushCachedTableRecords(): void
    {
        $this->cachedTableRecords = null;
        $this->cachedTableRecordSelectabilityUsingQuery = [];
        $this->cachedSelectedTableRecords = null;
        $this->cachedSelectedTableRecordsState = null;
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    #[Unexposed]
    public function allowsDuplicates(): bool
    {
        return $this->allowsDuplicates;
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    #[Unexposed]
    public function getTableRecordTitle(Model $record): ?string
    {
        return null;
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    #[Unexposed]
    public function getTableModelLabel(): ?string
    {
        return null;
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    #[Unexposed]
    public function getTablePluralModelLabel(): ?string
    {
        return null;
    }
}
