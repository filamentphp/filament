<?php

namespace Filament\Tables\Concerns;

use Closure;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Services\RelationshipJoiner;
use Filament\Support\Services\RelationshipOrderer;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

use function Filament\Support\is_database_driver_supported;

trait CanSummarizeRecords
{
    /**
     * @param  Model | array<string, mixed> | null  $lastRecord
     */
    #[Unexposed]
    public function shouldRenderTrailingGroupedTableSummary(Model | array | null $lastRecord): bool
    {
        if ($lastRecord === null) {
            return false;
        }

        $records = $this->getTableRecords();

        $isPaginated = ($records instanceof Paginator) || ($records instanceof CursorPaginator);

        if ((! $isPaginated) || (! $records->hasMorePages())) {
            return true;
        }

        $group = $this->getTableGrouping();

        if (! $group) {
            return true;
        }

        $query = $this->getFilteredSortedTableQuery();

        if ($query === null) {
            return true;
        }

        if ($records instanceof CursorPaginator) {
            $nextCursor = $records->nextCursor();

            if (! $nextCursor) {
                return true;
            }

            $nextPageFirstRecord = (clone $query)
                ->cursorPaginate(perPage: 1, cursor: $nextCursor)
                ->items()[0] ?? null;
        } else {
            $nextPageFirstRecord = (clone $query)
                ->skip($records->currentPage() * $records->perPage())
                ->first();
        }

        if ($nextPageFirstRecord === null) {
            return true;
        }

        return $group->getStringKey($nextPageFirstRecord) !== $group->getStringKey($lastRecord);
    }

    #[Unexposed]
    public function getAllTableSummaryQuery(): ?Builder
    {
        return $this->selectPivotDataInTableSummaryQuery($this->getFilteredTableQuery());
    }

    #[Unexposed]
    public function getPageTableSummaryQuery(): ?Builder
    {
        return $this->selectPivotDataInTableSummaryQuery($this->getFilteredSortedTableQuery())?->forPage(
            page: $this->getTableRecords()->currentPage(),
            perPage: $this->getTableRecords()->perPage(),
        );
    }

    protected function selectPivotDataInTableSummaryQuery(?Builder $query): ?Builder
    {
        // With `allowDuplicates()`, the table query does not select the pivot columns until its records are loaded.
        if (($query instanceof Builder) && $this->getTable()->hasPivotRecordKeys()) {
            $this->getTable()->selectPivotDataInQuery($query);
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    #[Unexposed]
    public function getTableSummarySelectedState(?Builder $query = null, ?Closure $modifyQueryUsing = null): array
    {
        if ((! $query instanceof Builder) || (! is_database_driver_supported($query->getConnection()))) {
            return [];
        }

        $selects = [];

        // https://github.com/filamentphp/filament/issues/19594
        // Check if we have pivot columns selected (`BelongsToMany` `RelationManager` context)
        $hasPivotColumns = collect($query->getQuery()->getColumns())
            ->contains(fn (string $column): bool => str($column)->contains(' as pivot_'));

        // If we have pivot columns, remove the join table's wildcard to prevent
        // duplicate column errors (e.g., both tables have `id`) when the query
        // is used as a subquery in MySQL. Only the join table's wildcard is removed
        // so that non-pivot columns from the related model remain accessible.
        if ($hasPivotColumns && ($joinTable = ($query->getQuery()->joins[0]->table ?? null))) {
            $query->getQuery()->columns = array_filter(
                $query->getQuery()->columns,
                fn (mixed $column): bool => ! is_string($column) || $column !== "{$joinTable}.*",
            );
        }

        foreach ($this->getTable()->getVisibleColumns() as $column) {
            $summarizers = $column->getVisibleSummarizers($query);

            if (! count($summarizers)) {
                continue;
            }

            if ($column->hasRelationship($query->getModel())) {
                continue;
            }

            $columnName = $column->getName();

            // https://github.com/filamentphp/filament/issues/19594
            // Check if this column is actually a pivot column by looking for its alias.
            // Handle both `pivot.amount_total` (explicit) and `quantity` (implicit) column names.
            $pivotAlias = str($columnName)->startsWith('pivot.')
                ? (string) str($columnName)->after('pivot.')->prepend('pivot_')
                : 'pivot_' . $columnName;
            $isPivotColumn = $hasPivotColumns && collect($query->getQuery()->getColumns())
                ->contains(fn (string $column): bool => str($column)->endsWith(" as {$pivotAlias}"));

            // Use the pivot alias if this is a pivot column, otherwise qualify with the model's table
            $qualifiedAttribute = $isPivotColumn
                ? $pivotAlias
                : $query->getModel()->qualifyColumn($columnName);

            foreach ($summarizers as $summarizer) {
                if ($summarizer->hasQueryModificationCallback()) {
                    continue;
                }

                $selectStatements = $summarizer
                    ->query($query)
                    ->getSelectStatements($qualifiedAttribute);

                foreach ($selectStatements as $alias => $statement) {
                    $selects[] = "{$statement} as \"{$alias}\"";
                }
            }
        }

        if (! count($selects)) {
            return [];
        }

        $queryToJoin = $query->getModel()->newQuery();
        $joins = [];

        $grouping = $modifyQueryUsing instanceof Closure ? $this->getTableGrouping() : null;
        $groupingRelationshipName = $grouping?->getRelationshipName();
        $groupingKeyColumn = null;

        // The pivot table's wildcard was removed above, so its columns are only available by their aliases. On a
        // record, a column of the related table takes precedence over a pivot column with the same name.
        if (
            $hasPivotColumns &&
            $grouping &&
            blank($groupingRelationshipName) &&
            (! $grouping->hasGroupQueryUsingCallback()) &&
            collect($query->getQuery()->getColumns())->contains(
                static fn (string $column): bool => str($column)->endsWith(" as pivot_{$grouping->getColumn()}"),
            ) &&
            (! $query->getModel()->getConnection()->getSchemaBuilder()->hasColumn($query->getModel()->getTable(), $grouping->getColumn()))
        ) {
            $groupingKeyColumn = "pivot_{$grouping->getColumn()}";
        }

        // The group key is selected with the same relationship sub-query that the groups are ordered by,
        // since a join would not apply the relationship's constraints or the related model's global scopes.
        if (filled($groupingRelationshipName) && (! $grouping->hasGroupQueryUsingCallback())) {
            try {
                $groupingKeyQuery = app(RelationshipOrderer::class)->buildSubquery(
                    $query,
                    $groupingRelationshipName,
                    $grouping->getRelationshipAttribute(),
                );
            } catch (InvalidArgumentException) {
                // Relationships that return many records cannot be selected as one value, so they are joined instead.
                $groupingKeyQuery = null;
            }

            if ($groupingKeyQuery) {
                $groupingKeyColumn = 'filament_grouping_key';

                $query = $query->clone();

                // `addSelect()` would otherwise select only the columns of the query's own table.
                $query->getQuery()->columns ??= ['*'];

                $query->addSelect([$groupingKeyColumn => $groupingKeyQuery]);
            }
        }

        $query = $query->getModel()->resolveConnection($query->getModel()->getConnectionName())
            ->table($query->toBase(), $query->getModel()->getTable());

        if ($modifyQueryUsing instanceof Closure) {
            $query = $modifyQueryUsing($query) ?? $query;
        }

        if (filled($groupingKeyColumn) && filled($query->groups)) {
            $query->groups = [
                $grouping->isDate()
                    ? new Expression($query->getGrammar() instanceof SqlServerGrammar
                        ? "cast({$groupingKeyColumn} as date)"
                        : "date({$groupingKeyColumn})")
                    : $groupingKeyColumn,
            ];
        }

        $group = $query->groups[0] ?? null;
        $groupSelectAlias = null;

        if ($group !== null) {
            $groupSelectAlias = Str::random();

            $group = $group instanceof Expression
                ? $group->getValue($query->getGrammar())
                : $query->getGrammar()->wrap($group);

            $selects[] = "{$group} as \"{$groupSelectAlias}\"";

            if (blank($groupingKeyColumn) && filled($groupingRelationshipName = $this->getTableGrouping()?->getRelationshipName())) {
                $joins = app(RelationshipJoiner::class)->getLeftJoinsForRelationship(
                    query: $queryToJoin,
                    relationship: $groupingRelationshipName,
                );
            }
        }

        foreach ($joins as $join) {
            $query->joins[] = $join;
            $query->addBinding($join->getBindings(), 'join');
        }

        return $query
            ->selectRaw(implode(', ', $selects))
            ->get()
            ->mapWithKeys(function (stdClass $state, $key) use ($groupSelectAlias): array {
                if ($groupSelectAlias !== null) {
                    $key = $state->{$groupSelectAlias};

                    // PHP truncates a float array key to an integer, which can be the key of another group.
                    if (is_float($key)) {
                        $key = strval($key);
                    }

                    unset($state->{$groupSelectAlias});
                }

                return [$key => (array) $state];
            })
            ->all();
    }
}
