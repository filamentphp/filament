<?php

namespace Filament\Resources;

use Closure;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Grouping\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use LogicException;

/**
 * Calculates a list's summaries in the database over the records a query matches.
 *
 * @internal
 */
class ListSummaries
{
    /** @var array<string, string> */
    private array $columns = [];

    /** @var Builder<Model> */
    private readonly Builder $rows;

    /**
     * @param  Builder<Model>  $records  The matching records, after access restrictions, filters and searches.
     * @param  array<string, array{string, Summarizer}>  $summarizers  Summaries the caller may read, keyed by ID.
     * @param  array<string, Closure(Builder<Model>): Builder<Model>>  $related  Scoped queries for related values, keyed by attribute.
     */
    public function __construct(
        Builder $records,
        private array $summarizers,
        array $related = [],
        private readonly ?Group $grouping = null,
        private readonly bool $hasDuplicateLinks = false,
    ) {
        $model = $records->getModel();
        $key = $model->getQualifiedKeyName();
        $base = $records->getQuery();

        if (! $hasDuplicateLinks && ($base->joins || $base->groups || $base->havings || $base->unions || $base->distinct || ($base->columns !== null))) {
            // Joins and projections may repeat or rename the model's columns. Read each matching model once instead.
            // @phpstan-ignore filament.directQuery (The keys come from the scoped and filtered records.)
            $rows = $model->newModelQuery();
            $rows->whereIn($key, (clone $records)->toBase()->reorder()->select($key));
        } else {
            $rows = clone $records;
            $rows->getQuery()->reorder()->limit = null;
            $rows->getQuery()->offset = null;
        }

        $rows->select($rows->qualifyColumn('*'));

        if ($hasDuplicateLinks) {
            // The relationship join contributes one row per link, even when the same model spans pages.
            $rows->addSelect('filament_links.filament_link_key');
        }

        foreach ($summarizers as [$attribute]) {
            if (isset($this->columns[$attribute])) {
                continue;
            }

            if (! isset($related[$attribute])) {
                $this->columns[$attribute] = $attribute;

                continue;
            }

            $alias = 'filament_summary_' . count($this->columns);
            $rows->selectSub($related[$attribute]($rows), $alias);
            $this->columns[$attribute] = $alias;
        }

        $this->rows = $rows;
    }

    /** @return array<string, array{string, Summarizer}> */
    public function getSummarizers(): array
    {
        return $this->summarizers;
    }

    public function canSummarizeGroups(): bool
    {
        return $this->grouping !== null;
    }

    public function getQualifiedRowKey(): string
    {
        return $this->hasDuplicateLinks ? 'filament_links.filament_link_key' : $this->rows->getModel()->getQualifiedKeyName();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    public function all(array $ids): array
    {
        return $this->calculate($this->rows, $ids);
    }

    /**
     * @param  list<string>  $ids
     * @param  list<int | string>  $keys  The records on the page.
     * @return array<string, mixed>
     */
    public function page(array $ids, array $keys): array
    {
        $rows = clone $this->rows;
        $rows->whereIn($this->getQualifiedRowKey(), $keys);

        return $this->calculate($rows, $ids);
    }

    /** Counts the groups of the matching records. */
    public function countGroups(): int
    {
        $grouping = $this->grouping ?? throw new LogicException('Summarize groups of a grouped list.');
        $rows = clone $this->rows;
        $grouping->selectSummaryValue($rows);
        $query = $grouping->groupSummaryQuery($rows, $this->outer($rows), 'filament_group_key');

        return $query->newQuery()->fromSub($query, 'filament_groups')->count();
    }

    /**
     * Summarizes the groups of the records with `$keys`, or a page of every group in the order of their keys, each with one of its records.
     *
     * @param  list<string>  $ids
     * @param  list<int | string> | null  $keys
     * @param  'asc' | 'desc'  $direction
     * @param  array{int, int} | null  $window  The offset and number of groups to read without `$keys`.
     * @return list<array{key: ?string, record: int | string | null, values: array<string, mixed>}>
     */
    public function groups(array $ids, ?array $keys = null, string $direction = 'asc', ?array $window = null): array
    {
        $grouping = $this->grouping ?? throw new LogicException('Summarize groups of a grouped list.');
        $rows = clone $this->rows;
        $grouping->selectSummaryValue($rows);
        $model = $rows->getModel();
        $outer = $this->outer($rows);

        if ($keys !== null) {
            $page = clone $rows;
            $page->whereIn($this->getQualifiedRowKey(), $keys);
            $outer = $grouping->restrictSummaryQuery($rows, $outer, $page);
        }

        $query = $grouping->groupSummaryQuery($rows, clone $outer, 'filament_group_key');

        if ($keys === null) {
            $key = $this->wrap($this->hasDuplicateLinks ? 'filament_link_key' : $model->getKeyName());
            // PostgreSQL has no `min()` for some key types, such as `uuid`.
            $this->selectRaw($query, [($query->getGrammar() instanceof PostgresGrammar) ? "min(cast({$key} as text)) as filament_group_record" : "min({$key}) as filament_group_record"]);
            // Keys can tie under a case-insensitive collation while their groups stay distinct.
            $query->orderBy('filament_group_key', $direction)->orderBy('filament_group_record', $direction);

            if ($window !== null) {
                $query->offset($window[0])->limit($window[1]);
            }
        }

        [$selects, $separate] = $this->selects($query, $ids);
        $groups = [];

        foreach ($this->selectRaw(clone $query, $selects)->get() as $row) {
            $row = get_object_vars($row);
            $record = $row['filament_group_record'] ?? null;

            if (($record !== null) && (! is_int($record)) && (! is_string($record))) {
                throw new LogicException('A summarized group needs a record key.');
            }

            $groups[] = [
                'value' => $row['filament_group_key'],
                'key' => $grouping->keyFromSummary($rows, $row['filament_group_key']),
                'record' => $record,
                'values' => $this->states($row, $ids),
            ];
        }

        if (($keys === null) && ($separate !== [])) {
            // Separate summaries only need the groups in the window, each found through one of its records.
            $page = clone $rows;
            $page->whereIn($this->getQualifiedRowKey(), array_column($groups, 'record'));
            $outer = $grouping->restrictSummaryQuery($rows, $outer, $page);
        }

        foreach ($separate as $id) {
            [, $summarizer] = $this->summarizers[$id];

            if ($summarizer->hasUsingCallback()) {
                foreach ($groups as $index => $group) {
                    $groups[$index]['values'][$id] = $this->separately($grouping->scopeSummaryQuery($rows, clone $outer, $group['value']), $id);
                }

                continue;
            }

            $narrowed = $grouping->groupSummaryQuery($rows, $this->narrow(clone $outer, $id), 'filament_group_key');
            [$expressions] = $this->selects($narrowed, [$id], separately: true);
            $states = [];

            foreach ($this->selectRaw($narrowed, $expressions)->get() as $row) {
                $row = get_object_vars($row);
                $states[$grouping->keyFromSummary($rows, $row['filament_group_key']) ?? ''] = $this->states($row, [$id])[$id];
            }

            foreach ($groups as $index => $group) {
                $groups[$index]['values'][$id] = $states[$group['key'] ?? ''] ?? $this->states([], [$id])[$id];
            }
        }

        return array_map(static fn (array $group): array => ['key' => $group['key'], 'record' => $group['record'], 'values' => $group['values']], $groups);
    }

    /**
     * @param  Builder<Model>  $rows
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private function calculate(Builder $rows, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $query = $this->outer($rows);
        [$selects, $separate] = $this->selects($query, $ids);
        $values = $selects === [] ? [] : $this->states($this->first($this->selectRaw(clone $query, $selects)), array_diff($ids, $separate));

        foreach ($separate as $id) {
            $values[$id] = $this->separately($query, $id);
        }

        return array_merge(array_flip($ids), $values);
    }

    private function separately(QueryBuilder $query, string $id): mixed
    {
        [$attribute, $summarizer] = $this->summarizers[$id];

        $query = $this->narrow($query, $id);

        if ($summarizer->hasUsingCallback()) {
            return $summarizer->evaluateUsing(['query' => $query, 'attribute' => $this->columns[$attribute]]);
        }

        [$expressions] = $this->selects($query, [$id], separately: true);

        return $this->states($this->first($this->selectRaw($query, $expressions)), [$id])[$id];
    }

    private function narrow(QueryBuilder $query, string $id): QueryBuilder
    {
        [$attribute, $summarizer] = $this->summarizers[$id];

        return $summarizer->narrowQuery($query, $this->columns[$attribute]);
    }

    /** @param list<string> $selects Built-in aggregates and internal aliases of grammar-quoted columns. */
    private function selectRaw(QueryBuilder $query, array $selects): QueryBuilder
    {
        /** @var literal-string $sql */
        $sql = implode(', ', $selects);

        return $query->selectRaw(($sql === '') ? '1 as filament_rows' : $sql);
    }

    /** @return array<mixed> */
    private function first(QueryBuilder $query): array
    {
        $row = $query->first();

        return is_object($row) ? get_object_vars($row) : [];
    }

    /**
     * Selects the built-in calculations together. Narrowed and custom summaries run in their own queries.
     *
     * @param  list<string>  $ids
     * @return array{list<string>, list<string>}
     */
    private function selects(QueryBuilder $query, array $ids, bool $separately = false): array
    {
        $selects = [];
        $separate = [];

        foreach ($ids as $index => $id) {
            [$attribute, $summarizer] = $this->summarizers[$id];

            if ((! $separately) && ($summarizer->hasQueryModificationCallback() || $summarizer->hasUsingCallback())) {
                $separate[] = $id;

                continue;
            }

            foreach ($summarizer->getSelectExpressions($query->getGrammar(), $this->wrap($this->columns[$attribute])) as $alias => $expression) {
                $selects[] = "{$expression} as " . $query->getGrammar()->wrap("filament_{$index}_{$alias}");
            }
        }

        return [$selects, $separate];
    }

    /**
     * @param  array<mixed>  $row
     * @param  array<int | string, string>  $ids
     * @return array<string, mixed>
     */
    private function states(array $row, array $ids): array
    {
        $states = [];

        foreach ($ids as $index => $id) {
            $prefix = "filament_{$index}_";
            $selected = [];

            foreach ($row as $alias => $value) {
                if (str_starts_with($alias, $prefix)) {
                    $selected[substr($alias, strlen($prefix))] = $value;
                }
            }

            $states[$id] = $this->summarizers[$id][1]->getStateFromSelected($selected);
        }

        return $states;
    }

    /** @param Builder<Model> $rows */
    private function outer(Builder $rows): QueryBuilder
    {
        // Name the derived table after the model's table, so a summary's `query()` can refer to its columns as usual.
        return $rows->getQuery()->newQuery()->fromSub($rows->toBase(), $this->table());
    }

    private function wrap(string $column): string
    {
        return $this->rows->getQuery()->getGrammar()->wrap($this->table() . '.' . $column);
    }

    private function table(): string
    {
        return (string) str($this->rows->getModel()->getTable())->afterLast('.');
    }
}
