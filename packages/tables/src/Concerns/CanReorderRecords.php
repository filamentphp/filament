<?php

namespace Filament\Tables\Concerns;

use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

use function Filament\Support\is_database_driver_supported;

trait CanReorderRecords
{
    #[Locked]
    public bool $isTableReordering = false;

    /**
     * @param  array<int | string>  $order
     */
    #[Exposed]
    public function reorderTable(array $order, int | string | null $draggedRecordKey = null): void
    {
        if (! $this->getTable()->isReorderable()) {
            return;
        }

        $order = array_values($order);

        $this->getTable()->callBeforeReordering($order);

        $orderColumn = (string) str($this->getTable()->getReorderColumn())->afterLast('.');

        DB::transaction(function () use ($order, $orderColumn): void {
            $table = $this->getTable();
            $relationship = $table->getRelationship();
            $tableQuery = $table->getQuery();
            $model = $tableQuery->getModel();
            $recordKeyColumn = $model->getQualifiedKeyName();

            if (
                ($relationship instanceof BelongsToMany) &&
                in_array($orderColumn, $relationship->getPivotColumns())
            ) {
                $pivotKeyName = app($relationship->getPivotClass())->getKeyName();
                $keyColumn = ($table->allowsDuplicates() || in_array($pivotKeyName, $relationship->getPivotColumns(), true))
                    ? $pivotKeyName
                    : $relationship->getRelatedPivotKeyName();
                $qualifiedKeyColumn = $relationship->qualifyPivotColumn($keyColumn);
                $qualifiedOrderColumn = $relationship->qualifyPivotColumn($orderColumn);
                $updateQuery = $relationship->newPivotQuery();

                if ($table->allowsDuplicates()) {
                    $recordKeyColumn = $qualifiedKeyColumn;
                }
            } else {
                $reorderRecordsMethod = 'reorderRecords';

                if ((! is_database_driver_supported($tableQuery->getConnection())) && method_exists($tableQuery, $reorderRecordsMethod)) {
                    $tableQuery->whereIn($recordKeyColumn, $order)
                        ->{$reorderRecordsMethod}($model->getKeyName(), $orderColumn, $this->getTableReorderKeys($order)->all());

                    return;
                }
                $keyColumn = $recordKeyColumn;
                $qualifiedKeyColumn = $recordKeyColumn;
                $qualifiedOrderColumn = $model->qualifyColumn($orderColumn);
                $updateQuery = $tableQuery;
            }

            // The table may identify a row by its model key while the update needs its pivot key.
            $filteredQuery = $this->getFilteredTableQuery();
            $recordsByKey = $filteredQuery
                ->whereIn($recordKeyColumn, $order)
                ->toBase()
                ->reorder()
                ->select([
                    "{$recordKeyColumn} as filament_record_key",
                    "{$qualifiedKeyColumn} as filament_update_key",
                    "{$qualifiedOrderColumn} as filament_record_position",
                ])
                ->get()
                ->keyBy('filament_record_key');

            $order = array_unique(array_filter($order, $recordsByKey->has(...)));

            if ($order === []) {
                return;
            }

            $records = collect($order)->map($recordsByKey->get(...));
            $positions = $records->pluck('filament_record_position')
                ->map(static fn (mixed $position): int | false => filter_var($position, FILTER_VALIDATE_INT))
                ->reject(static fn (int | false $position): bool => $position === false)
                ->unique();

            // Keep numbering a complete table from 1, but reuse a subset's existing slots.
            $tableQuery->withoutGlobalScopes($filteredQuery->removedScopes());
            $shouldReusePositions = ($positions->count() === count($order)) && $tableQuery->clone()
                ->whereNotIn($recordKeyColumn, $order)
                ->toBase()
                ->reorder()
                ->exists();

            $keys = $records->pluck('filament_update_key')->all();
            $connection = $model->getConnection();

            $updateQuery->whereIn($keyColumn, $keys)->update([
                $orderColumn => $this->makeTableReorderColumnExpression(
                    $keys,
                    $connection->getQueryGrammar()->wrap($keyColumn),
                    $connection,
                    $shouldReusePositions ? $positions->sort()->values()->all() : null,
                ),
            ]);
        });

        $this->flushCachedTableRecords();

        $this->getTable()->callAfterReordering($order);
    }

    #[Exposed]
    public function moveTableRecord(string $recordKey, string $direction): void
    {
        if (! $this->isTableReordering() || ! in_array($direction, ['up', 'down'], true)) {
            return;
        }

        $order = collect($this->getTableRecords()->all())
            ->map(fn (Model | array $record): string => $this->getTableRecordKey($record))
            ->values()
            ->all();

        $recordIndex = array_search($recordKey, $order, true);

        if ($recordIndex === false) {
            return;
        }

        $newRecordIndex = $recordIndex + (($direction === 'up') ? -1 : 1);

        if (! array_key_exists($newRecordIndex, $order)) {
            return;
        }

        [$order[$recordIndex], $order[$newRecordIndex]] = [$order[$newRecordIndex], $order[$recordIndex]];

        $this->reorderTable($order, $recordKey);
    }

    /**
     * @param  array<int | string>  $order
     * @param  array<int> | null  $positions
     */
    protected function makeTableReorderColumnExpression(array $order, string $wrappedKeyColumn, Connection $connection, ?array $positions = null): Expression
    {
        return new Expression(
            'case ' . $this->getTableReorderKeys($order)
                ->map(fn (int | string $recordKey, int $recordIndex): string => 'when ' . $wrappedKeyColumn . ' = ' . ((is_string($recordKey) && ($connection->getDriverName() === 'sqlsrv')) ? 'N' : '') . $connection->escape($recordKey) . ' then ' . ($positions[$recordIndex] ?? ($recordIndex + 1)))
                ->implode(' ') . ' end',
        );
    }

    /**
     * The record keys in ascending position order. Keys stay values of the
     * list, since array keys would turn numeric strings into integers.
     *
     * @param  array<int | string>  $order
     * @return Collection<int, int | string>
     */
    protected function getTableReorderKeys(array $order): Collection
    {
        return collect($order)
            ->when(
                $this->getTable()->getReorderDirection() === 'desc',
                fn (Collection $order): Collection => $order->reverse(),
            )
            ->values();
    }

    #[Exposed]
    public function toggleTableReordering(): void
    {
        $this->isTableReordering = ! $this->isTableReordering;
    }

    #[Unexposed]
    public function isTableReordering(): bool
    {
        return $this->getTable()->isReorderable() && $this->isTableReordering;
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    protected function isTablePaginationEnabledWhileReordering(): bool
    {
        return false;
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    protected function getTableReorderColumn(): ?string
    {
        return null;
    }
}
