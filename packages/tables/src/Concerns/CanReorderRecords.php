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
            if (
                (($relationship = $this->getTable()->getRelationship()) instanceof BelongsToMany) &&
                in_array($orderColumn, $relationship->getPivotColumns())
            ) {
                $keyColumn = $this->getTable()->allowsDuplicates()
                    ? app($relationship->getPivotClass())->getKeyName()
                    : $relationship->getRelatedPivotKeyName();

                $connection = $relationship->getRelated()->getConnection();

                if ((! $this->getTable()->allowsDuplicates()) && ($relationship->getRelatedKeyName() !== $relationship->getRelated()->getKeyName())) {
                    // Records are identified by their primary keys, but the pivot
                    // table stores the values of the relationship's related key.
                    $relatedKeys = $this->getFilteredTableQuery()
                        ->whereKey($order)
                        ->toBase()
                        ->addSelect([
                            "{$relationship->getRelated()->getQualifiedKeyName()} as filament_record_key",
                            "{$relationship->getQualifiedRelatedKeyName()} as filament_related_key",
                        ])
                        ->pluck('filament_related_key', 'filament_record_key');

                    $order = collect($order)
                        ->filter(static fn (int | string $key): bool => $relatedKeys->has($key))
                        ->map(static fn (int | string $key): int | string => $relatedKeys->get($key))
                        ->values()
                        ->all();
                }

                $pivotQuery = $relationship->newPivotQuery()->whereIn($keyColumn, $order);
                $pivotKeyName = app($relationship->getPivotClass())->getKeyName();
                $pivotConstraintKeyName = in_array($pivotKeyName, $relationship->getPivotColumns(), true)
                    ? $pivotKeyName
                    : $keyColumn;
                $qualifiedPivotConstraintKeyName = $relationship->qualifyPivotColumn($pivotConstraintKeyName);

                $admittedPivotKeys = $this->getFilteredTableQuery()
                    ->whereIn($relationship->qualifyPivotColumn($keyColumn), $order)
                    ->toBase()
                    ->addSelect("{$qualifiedPivotConstraintKeyName} as filament_pivot_key")
                    ->pluck('filament_pivot_key');

                $pivotQuery->whereIn($pivotConstraintKeyName, $admittedPivotKeys);

                $pivotQuery->update([
                    $orderColumn => $this->makeTableReorderColumnExpression($order, $connection->getQueryGrammar()->wrap($keyColumn), $connection),
                ]);

                return;
            }

            $model = app($this->getTable()->getModel());
            $modelKeyName = $model->getQualifiedKeyName();
            $connection = $model->getConnection();

            $query = $this->getTable()
                ->getQuery()
                ->whereIn($modelKeyName, $order);

            $reorderRecordsMethod = 'reorderRecords';

            if (
                (! is_database_driver_supported($query->getConnection())) &&
                method_exists($query, $reorderRecordsMethod)
            ) {
                $query->{$reorderRecordsMethod}($model->getKeyName(), $orderColumn, $this->getTableReorderKeys($order)->all());

                return;
            }

            $query->update([
                $orderColumn => $this->makeTableReorderColumnExpression($order, $connection->getQueryGrammar()->wrap($modelKeyName), $connection),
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
     */
    protected function makeTableReorderColumnExpression(array $order, string $wrappedKeyColumn, Connection $connection): Expression
    {
        return new Expression(
            'case ' . $this->getTableReorderKeys($order)
                ->map(fn (int | string $recordKey, int $recordIndex): string => 'when ' . $wrappedKeyColumn . ' = ' . ((is_string($recordKey) && ($connection->getDriverName() === 'sqlsrv')) ? 'N' : '') . $connection->escape($recordKey) . ' then ' . ($recordIndex + 1))
                ->implode(' ') . ' end',
        );
    }

    /**
     * The record keys in their new order, reversed for descending tables, so
     * the position of a record is its index plus one. Keys stay values of the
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
