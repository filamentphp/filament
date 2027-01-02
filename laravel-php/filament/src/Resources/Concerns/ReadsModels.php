<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\QueryFilter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TernaryFilter;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Resources\ListSummaries;
use Filament\Resources\Record;
use Filament\Resources\RecordCursorPaginator;
use Filament\Resources\Resource;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LogicException;
use ReflectionMethod;
use ReflectionNamedType;
use stdClass;

trait ReadsModels
{
    /**
     * @param  Builder<covariant Model>  $source
     * @return Builder<Model>
     */
    private function modelQuery(Builder $source, PaginationMode $mode, bool $withTrashed = false): Builder
    {
        // Cloning a builder shares its model. Isolate scope-specific visibility without losing the source alias `setModel()` resets.
        $source = clone $source;
        $from = $source->getQuery()->from;
        $source->setModel(clone $source->getModel());
        $source->getQuery()->from = $from;

        if ($withTrashed) {
            // @phpstan-ignore filament.directQuery (Deleted-record actions and validated filters retain all other scopes.)
            $source->withoutGlobalScope(SoftDeletingScope::class);
        }

        $source = $source->applyScopes();
        // @phpstan-ignore filament.directQuery (Copy the applied scopes, including tenancy, without reapplying model scopes.)
        $query = $source->getModel()->newModelQuery()->setEagerLoads($source->getEagerLoads());
        $this->restrictQuery($query, $source, $mode, keepSelections: true);

        return $query;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  Builder<covariant Model>  $scope
     */
    private function restrictQuery(Builder $query, Builder $scope, PaginationMode $mode, bool $keepSelections = false): void
    {
        $base = $scope->getQuery();
        $base->applyBeforeQueryCallbacks();

        if (isset($base->limit) || isset($base->offset) || isset($base->groupLimit) || isset($base->unions)) {
            throw new LogicException('Restrict resource records with query conditions, without limits, offsets or unions.');
        }

        if ($base->useWritePdo) {
            $query->useWritePdo();
        }

        $key = $query->getModel()->getQualifiedKeyName();
        $differentSource = $base->from !== $query->getQuery()->from;
        $keepSelections = $keepSelections && $base->columns;

        if (! ($differentSource || $base->joins || $base->groups || $base->havings || $query->getQuery()->joins)) {
            $query->getQuery()->addNestedWhereQuery($base);

            if ($keepSelections) {
                $columns = $query->qualifyColumn('*');
                $projections = array_filter($base->columns, static fn ($column): bool => ($column !== '*') && ($column !== $columns));
                $query->select([...$projections, $columns]);
                $query->getQuery()->setBindings($base->getRawBindings()['select'], 'select');
            }

            return;
        }

        // Keep joined columns and aggregates in the scope where they were selected.
        $selected = $base->clone()->reorder();

        // The outer query already reads the model. A plain `p.*` projection doesn't
        // need a window over the entire aliased table before a cursor can seek.
        if ($keepSelections && ($mode !== PaginationMode::Default) && is_string($base->from)) {
            $source = preg_split('/\s+as\s+/i', $base->from, 2);

            if ($source && ($source[0] === $query->getModel()->getTable()) && ($base->columns === [($source[1] ?? $source[0]) . '.*'])) {
                $keepSelections = false;
            }
        }

        if ((! $differentSource) && (! $keepSelections) && ! ($base->havings && $base->columns)) {
            ListSelection::restrictToKeys($query, $selected->select($key), $mode);

            return;
        }

        // The model's table name may refer to the outer query when the source has an alias.
        if ($differentSource) {
            $selected = $base->newQuery()->fromSub($selected, 'source_records')->select('source_records.*');
            $sourceKey = 'source_records.' . $query->getModel()->getKeyName();
        } else {
            $sourceKey = $key;
        }

        $selected->addSelect($sourceKey . ' as filament_resource_key');
        $records = $base->newQuery()->fromSub($selected, 'selected_records');

        if (! $keepSelections) {
            ListSelection::restrictToKeys($query, $records->select('selected_records.filament_resource_key as ' . $query->getModel()->getKeyName()), $mode);

            return;
        }

        // Count each model once and let its original columns win for policies and accessors.
        if ($records->getGrammar() instanceof SqlServerGrammar) {
            // SQL Server rejects the trailing `order by` from `groupLimit()` inside a derived table.
            $records->select('selected_records.*')->selectRaw('row_number() over (partition by filament_resource_key order by filament_resource_key) as laravel_row');
            $query->where('resource_scope.laravel_row', 1);
        } else {
            $records->groupLimit(1, 'selected_records.filament_resource_key');
        }

        $query->joinSub($records, 'resource_scope', 'resource_scope.filament_resource_key', '=', $key)
            ->select(['resource_scope.*', $query->qualifyColumn('*')]);
        $query->getQuery()->afterQuery(self::removeScopeColumns(...));
    }

    /** @param Collection<int, stdClass> $records */
    private static function removeScopeColumns(Collection $records): void
    {
        foreach ($records as $record) {
            unset($record->filament_resource_key, $record->laravel_row);
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<array-key, mixed>  $source
     * @return LengthAwarePaginator<int, Record> | Paginator<int, Record> | RecordCursorPaginator
     */
    private function paginateQuery(Builder $query, ListSelection $selection, int $page, bool $validateInput, ?string $cursor = null, array $source = []): LengthAwarePaginator | Paginator | RecordCursorPaginator
    {
        $model = $query->getModel();
        $position = $selection->resolveCursor([$model::class, ...$source], $page, $cursor);
        $this->applyListFilters($query, $selection, $validateInput);

        return $this->paginateFilteredQuery($query, $selection, $page, $position);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function applyListOrder(Builder $query, ListSelection $selection, string $direction): void
    {
        $model = $query->getModel();
        $key = $model->getQualifiedKeyName();

        if ($selection->sortQuery instanceof Closure) {
            // Only take the ordering, never changes to the authorized selection.
            $ordered = clone $query;
            ($selection->sortQuery)($ordered);
            $query->getQuery()->orders = $ordered->getQuery()->orders;
            $query->getQuery()->setBindings($ordered->getQuery()->getRawBindings()['order'], 'order');
        } else {
            foreach ($selection->sortQuery ?? (array) $selection->sort as $column) {
                $query->orderBy($query->qualifyColumn($column), $direction);
            }
        }

        if ($selection->grouping !== null) {
            // Neither callback may replace the other's order or change which rows the caller can read.
            $groupQuery = clone $query;
            $groupQuery->reorder();
            $grouped = $selection->grouping->orderQuery($groupQuery, $selection->groupingDirection)->getQuery();
            $ordered = $query->getQuery();
            // SQL Server rejects a second order on the same column, even in the opposite direction.
            $orders = [];
            $columns = [];

            foreach ([...($grouped->orders ?? []), ...($ordered->orders ?? [])] as $order) {
                if (is_array($order) && is_string($order['column'] ?? null)) {
                    $column = $model->qualifyColumn($order['column']);

                    if (isset($columns[$column])) {
                        continue;
                    }

                    $columns[$column] = true;
                }

                $orders[] = $order;
            }

            $ordered->orders = $orders;
            $ordered->setBindings([...$grouped->getRawBindings()['order'], ...$ordered->getRawBindings()['order']], 'order');
        }

        $orderedColumns = array_column($query->getQuery()->orders ?? [], 'column');

        if (! in_array($key, $orderedColumns, true) && ! in_array($model->getKeyName(), $orderedColumns, true)) {
            $query->orderBy($key, $direction);
        }

        if ($selection->hasDuplicateLinks) {
            $lastOrder = Arr::last($query->getQuery()->orders ?? []);
            $query->orderBy('filament_links.filament_link_key', is_array($lastOrder) && ($lastOrder['direction'] ?? null) === 'desc' ? 'desc' : 'asc');
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @return LengthAwarePaginator<int, Record> | Paginator<int, Record> | RecordCursorPaginator
     */
    private function paginateFilteredQuery(Builder $query, ListSelection $selection, int $page, ?Cursor $position): LengthAwarePaginator | Paginator | RecordCursorPaginator
    {
        $model = $query->getModel();
        $key = $model->getQualifiedKeyName();
        $direction = $position?->pointsToPreviousItems() ? ($selection->direction === 'asc' ? 'desc' : 'asc') : $selection->direction;
        $this->applyListOrder($query, $selection, $direction);
        $output = $selection->attributes;

        if ($selection->grouping !== null) {
            $column = $selection->grouping->getColumn();
            $selection = clone $selection;
            $selection->attributes[$column] = $selection->groupingInputs[$column];
        }

        $aliases = $this->selectDisplayAttributes($query, $selection, $selection->search->related ?? []);
        $project = function (Model $record) use ($selection, $aliases, $output): Record {
            $attributes = $selection->attributes;

            foreach ($selection->columnViewRules as $name => $column) {
                if (! $column->canViewAttribute($record)) {
                    unset($attributes[$name]);
                }
            }

            $item = $this->toRecord($record, $attributes, $aliases, $selection->hasDuplicateLinks);

            if ($selection->grouping === null) {
                return $item;
            }

            return app(Record::class, [
                'key' => $item->key,
                'attributes' => array_intersect_key($item->attributes, $output),
                'readIdentifier' => $item->readIdentifier,
                'group' => $selection->describeGroup(self::modelKey($record), $item->attributes),
            ]);
        };

        if ($selection->paginationMode === PaginationMode::Cursor) {
            $column = is_array($selection->sortQuery) ? $selection->sortQuery[0] : ($selection->sort ?? $model->getKeyName());
            $sort = $query->qualifyColumn($column);

            if (($sort !== $key) && ! isset($selection->attributes[$column])) {
                $query->addSelect($sort);
            }

            // PDO returns SQLite blobs and text as strings. Remember the storage class
            // so a binary boundary compares in the same index range on the next read.
            $grammar = $query->getQuery()->getGrammar();
            $blobs = [];

            if ($grammar instanceof SQLiteGrammar && (($sort !== $key) || ($model->getKeyType() !== 'int') || $model->hasAnyGetMutator($model->getKeyName()))) {
                /** @var literal-string $keyColumn Grammar-quoted model key. */
                $keyColumn = $grammar->wrap($key);
                /** @var literal-string $sortColumn Grammar-quoted identifier from the authorized sort. */
                $sortColumn = $grammar->wrap($sort);
                $query->selectRaw("typeof({$keyColumn}) = 'blob' as filament_key_blob, typeof({$sortColumn}) = 'blob' as filament_sort_blob");
                $query->getQuery()->afterQuery(static function (Collection $rows) use (&$blobs): void {
                    foreach ($rows->ensure(stdClass::class) as $row) {
                        $blobs[] = [(bool) $row->filament_key_blob, (bool) $row->filament_sort_blob];
                        unset($row->filament_key_blob, $row->filament_sort_blob);
                    }
                });
            }

            // Keep the database sort value out of the projected record, including for sparse reads and accessors.
            $positions = [];
            $items = [];

            foreach ($this->cursorRanges($query, $position, $sort, $key, $direction) as $range) {
                $range->limit($selection->perPage + 1 - count($items));

                foreach ($range->get() as $record) {
                    $item = $project($record);
                    [$keyIsBlob, $sortIsBlob] = $blobs[count($items)] ?? [false, false];
                    $positions[$item->key] = [
                        'key' => $record->getRawOriginal($model->getKeyName()),
                        ...($selection->hasDuplicateLinks ? ['link' => $item->key] : []),
                        'value' => $record->getRawOriginal($column),
                        'keyIsBlob' => $keyIsBlob,
                        'sortIsBlob' => $sortIsBlob,
                    ];
                    $items[] = $item;
                }

                if (count($items) > $selection->perPage) {
                    break;
                }
            }

            return app(RecordCursorPaginator::class, [
                'items' => $items,
                'selection' => $selection,
                'cursor' => $selection->protectCursor($position),
                'positions' => $positions,
            ]);
        }

        if ($selection->paginationMode === PaginationMode::Simple) {
            $results = $query->simplePaginate($selection->perPage, page: $page);
            $results->setCollection($results->getCollection()->toBase());
            $results->through($project);

            return $results;
        }

        $results = $query->paginate($selection->perPage, page: $page);
        $results->setCollection($results->getCollection()->toBase());
        $results->through($project);

        return $results;
    }

    /**
     * @param  Builder<Model>  $query
     * @return iterable<Builder<Model>>
     */
    private function cursorRanges(Builder $query, ?Cursor $position, string $sort, string $key, string $direction): iterable
    {
        if ($position === null) {
            yield $query;

            return;
        }

        $operator = $direction === 'asc' ? '>' : '<';
        [$boundary, $value] = array_map(static function (mixed $value, mixed $blob) use ($query): mixed {
            if (! is_string($value)) {
                return $value;
            }

            $value = base64_decode($value);

            return $blob ? $query->getQuery()->newQuery()->selectRaw('cast(? as blob)', [$value]) : $value;
        }, $position->parameters(['key', 'value']), $position->parameters(['keyIsBlob', 'sortIsBlob']));

        if (isset($position->toArray()['link'])) {
            $link = $position->parameter('link');
            $ties = (clone $query)->where($key, $boundary)->where('filament_links.filament_link_key', $operator, is_string($link) ? base64_decode($link) : $link);
            yield $sort === $key ? $ties : $ties->where($sort, $value);
        }

        if ($sort === $key) {
            yield $query->where($key, $operator, $boundary);

            return;
        }

        // Combining ties, later values and nulls with `OR` can scan the index from the start.
        yield (clone $query)->where($sort, $value)->where($key, $operator, $boundary);

        $nullsLast = ($query->getQuery()->getGrammar() instanceof PostgresGrammar) === ($direction === 'asc');

        if ($value !== null) {
            yield (clone $query)->where($sort, $operator, $value);

            if ($nullsLast) {
                yield $query->where($sort, null);
            }
        } elseif (! $nullsLast) {
            yield $query->where($sort, '!=', null);
        }
    }

    /** @param Builder<Model> $query */
    private function applyListFilters(Builder $query, ListSelection $selection, bool $validateInput): void
    {
        foreach ($selection->filters as $name => $filter) {
            $isTernary = $filter instanceof TernaryFilter;

            // A ternary filter's base query runs with its condition, including a blank query when no choice is selected.
            if (! ($filter instanceof QueryFilter || $isTernary) || ! $filter->hasBaseQueryModificationCallback() || (! isset($selection->values[$name]) && ! ($isTernary && $filter->hasBlankQuery()))) {
                continue;
            }

            $value = $selection->values[$name] ?? null;
            $data = $isTernary ? ['value' => is_bool($value) ? $value : null] : (is_array($value) ? $value : ['isActive' => $value]);
            // Eloquent groups the `orWhere()` clauses of each scope without discarding its joins.
            $scope ??= clone $query;
            $scope = $scope->withGlobalScope('filament.filter', static function (Builder $query) use ($filter, $data): void {
                // @phpstan-ignore filament.directQuery (Only detach this one-shot filter before a callback reads the scoped builder. Tenant restrictions remain on the outer query.)
                $query->withoutGlobalScope('filament.filter');
                $filter->applyToBaseQuery($query, $data);
            })->applyScopes();
        }

        foreach ($selection->filters as $name => $filter) {
            // A blank `TrashedFilter` excludes deleted records even on a `withTrashed()` source.
            if (! isset($selection->values[$name]) && ! ($filter instanceof TrashedFilter) && ! ($filter instanceof TernaryFilter && $filter->hasBlankQuery())) {
                continue;
            }

            if ($filter instanceof TernaryFilter) {
                $value = $selection->values[$name] ?? null;
                ($scope ?? $query)->where(static fn (Builder $query): Builder => $filter->apply($query, is_bool($value) ? $value : null));

                continue;
            }

            $value = $selection->values[$name] ?? [];

            if ($filter instanceof QueryBuilder && is_array($value)) {
                $filter->apply($scope ?? $query, $value, $selection->paginationMode);

                continue;
            }

            if ($filter instanceof Filter) {
                ($scope ?? $query)->where(static fn (Builder $query): Builder => $filter->apply($query, is_array($value) ? $value : ['isActive' => $value]));

                continue;
            }

            if (($filter instanceof SelectFilter) && $filter->hasRelationship() && (is_string($value) || is_array($value))) {
                $filter->applyRelationship($scope ?? $query, $value);

                continue;
            }

            $attribute = $filter->getAttribute();

            if (($filter instanceof SelectFilter) && $filter->isMultiple() && is_array($value)) {
                ($scope ?? $query)->whereIn($query->qualifyColumn($attribute), $value);

                continue;
            }

            // Eloquent casts describe output, not the type used for a database comparison.
            if (is_array($value)) {
                throw new InvalidSelection('filters.' . $name);
            }

            if ($validateInput && ! ($filter instanceof SelectFilter) && ! (($selection->sourceFilters[$name] ?? null) instanceof SelectFilter)) {
                $model = $query->getModel();
                $types ??= array_column($model->getConnection()->getSchemaBuilder()->getColumns($model->getTable()), 'type_name', 'name');

                if (! $this->acceptsFilterValue($types[$attribute] ?? null, $value)) {
                    throw new InvalidSelection('filters.' . $name);
                }
            }

            ($scope ?? $query)->where($query->qualifyColumn($attribute), '=', $value);
        }

        $selection->search?->apply($scope ?? $query);

        if (isset($scope)) {
            $filtered = $this->modelQuery($scope, $selection->paginationMode);
            $this->restrictQuery($filtered, $query, $selection->paginationMode);
            $query->setQuery($filtered->getQuery())->setEagerLoads($filtered->getEagerLoads());
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, Closure(): Builder<Model>>  $related
     * @return array<string, string>
     */
    private function selectDisplayAttributes(Builder $query, ListSelection $selection, array $related = []): array
    {
        // Aggregate aliases aren't stored columns, but their view rules still need the whole parent.
        if ($query->getQuery()->columns === null && ($selection->columnViewRules || array_any($selection->attributes, static fn (Attribute $attribute): bool => $attribute->getAttributeCase()?->getAttribute()->hasViewAuthorizationCallback() ?? false))) {
            $query->select($query->qualifyColumn('*'));
        }

        $this->selectAttributes($query, array_diff_key($selection->attributes, $selection->aggregates, $selection->pivotColumns));
        $aliases = [];
        $computed = [];

        foreach ($selection->aggregates as $name => $aggregate) {
            $alias = array_search($aggregate, $computed, true);

            if ($alias === false) {
                $alias = 'filament_aggregate_' . count($aliases);
                $computed[$alias] = $aggregate;
                $query->selectSub(isset($related[$name]) ? $related[$name]() : $this->relatedQuery($query, $aggregate), $alias);

                if ($aggregate[0] === 'exists') {
                    $query->withCasts([$alias => 'bool']);
                }
            }

            $aliases[$name] = $alias;
        }

        foreach (array_intersect_key($related, $selection->pivotColumns) as $name => $subquery) {
            $alias = 'filament_pivot_' . count($aliases);
            $query->selectSub($subquery(), $alias);
            $aliases[$name] = $alias;
        }

        return $aliases;
    }

    /**
     * @param  array<string, Attribute>  $requested
     * @param  array<string, Attribute> | null  $offered
     * @return array<string, Attribute>
     */
    private function groupingAttributes(Model $model, ?Resource $resource, array $requested, ?array $offered = null): array
    {
        $attributes = match (true) {
            $offered !== null => array_intersect_key($offered, $requested),
            $resource?->hasDeclaredAttributes() => $resource->readableDisplayAttributes($model, array_keys($requested)),
            default => $this->visibleAttributes($model, $requested),
        };
        $relationships = null;

        foreach ($attributes as $path => $attribute) {
            if (! str_contains($path, '.')) {
                continue;
            }

            [$name, $field] = explode('.', $path, 2);
            $relationships ??= $resource?->getRelationships();

            if (($relationships !== null && ! in_array($name, $relationships, true)) || str_contains($field, '.')) {
                unset($attributes[$path]);

                continue;
            }

            $this->validateDisplayRelationship($model, $name);
            $relation = Relation::noConstraints(static fn () => $model->{$name}());

            if ((! $relation instanceof BelongsTo && ! $relation instanceof HasOne) || $relation instanceof MorphTo || ! $this->visibleAttributes($relation->getRelated(), [$field => $attribute])) {
                unset($attributes[$path]);
            }
        }

        return $this->viewableAttributes($attributes);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array{?string, string, string, ?Closure}  $target
     * @return Builder<Model>
     */
    private function relatedQuery(Builder $query, array $target, bool $sort = false): Builder
    {
        [$operation, $relationship, $column, $constraint] = $target;
        $relation = $query->getRelation($relationship);
        $eagerLoad = $query->getEagerLoads()[$relationship] ?? null;

        if ($eagerLoad !== null) {
            if (! is_callable($eagerLoad)) {
                throw new LogicException("Expected an eager load callback for [{$relationship}].");
            }

            $eagerLoad($relation);
        }

        // @phpstan-ignore filament.directQuery (The relationship and tenant predicates are already applied. Don't apply them twice when the callback executes a clone.)
        $scope = $relation->getQuery()->applyScopes()->withoutGlobalScopes();

        if ($constraint !== null) {
            // Group even raw alternatives separately from the readable rows, keeping joins on the same query.
            $base = $scope->getQuery();
            $readable = clone $base;
            $constraint($scope);
            $conditions = $base->forNestedWhere()->mergeWheres(
                array_slice($base->wheres, count($readable->wheres)),
                array_slice($base->getRawBindings()['where'], count($readable->getRawBindings()['where'])),
            );
            $base->wheres = [];
            $base->setBindings([], 'where')->addNestedWhereQuery($readable)->addNestedWhereQuery($conditions);
        }

        if ($relation instanceof BelongsToMany) {
            // Keep each pivot row with its own parent. Matching only the related key would admit a link belonging to a different parent.
            $links = $scope->toBase()->reorder()->select([
                $relation->getQualifiedForeignPivotKeyName() . ' as filament_parent_key',
                $scope->qualifyColumn($column === '*' ? $relation->getRelatedKeyName() : $column),
            ]);

            // Without the parent's constraints, only the morph type keeps out the links of other models with the same key.
            if ($relation instanceof MorphToMany) {
                $links->where($relation->qualifyPivotColumn($relation->getMorphType()), $relation->getMorphClass());
            }

            $model = (clone $scope->getModel())->setTable('filament_links');
            // @phpstan-ignore filament.directQuery (The derived table is the fully scoped relationship, including the pivot restrictions.)
            $related = $model->newModelQuery();
            $related->fromSub($links, $model->getTable())->whereColumn('filament_links.filament_parent_key', $relation->getQualifiedParentKeyName());
        } else {
            // @phpstan-ignore filament.directQuery (The relationship's applied scopes below include tenancy.)
            $related = $relation->getRelationExistenceQuery((clone $relation->getRelated())->newModelQuery(), $query);
            $this->restrictQuery($related, $scope, PaginationMode::Default);
        }

        if ($operation === 'exists') {
            $related->select([])->selectRaw('case when count(*) > 0 then 1 else 0 end');
        } elseif ($operation === null) {
            $field = $related->qualifyColumn($column);
            $related->select($field);

            if ($relation instanceof BelongsTo || $relation instanceof HasOne) {
                $related->getQuery()->orders = $scope->getQuery()->orders;
                $related->getQuery()->setBindings($scope->getQuery()->getRawBindings()['order'], 'order');
                $related->limit(1);
            } elseif ($sort) {
                // Reverse the order of the parents, not which list item represents each one.
                $related->whereNotNull($field)->orderBy($field)->limit(1);
            }
        } else {
            $related->getQuery()->aggregate = [
                'function' => $operation,
                'columns' => [$column === '*' ? '*' : $related->qualifyColumn($column)],
            ];
        }

        return $related;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array{?string, string, string, ?Closure}  $aggregate
     */
    private function canReadRelatedValue(Builder $query, array $aggregate, ?Resource $resource): bool
    {
        [$operation, $relationship, $column] = $aggregate;
        $model = $query->getModel();
        $path = $column === '*' ? $relationship : $relationship . '.' . $column;

        if (($column !== '*' && ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $column)) || ! $this->visibleAttributes($model, [$path => Attribute::make($path)])) {
            return false;
        }

        if ($operation !== null && $column !== '*' && $resource?->hasDeclaredAttributes()) {
            // An aggregate can have its own grant, but it can't override a restriction on its source.
            $declared = [];
            $source = $resource->readableDisplayAttributes($model, [$path], $declared)[$path] ?? null;

            if (isset($declared[$path]) && (! $source || $source->getAttributeCase()?->getAttribute()->hasViewAuthorizationCallback() || ! $source->canViewAttribute())) {
                return false;
            }
        }

        $this->validateDisplayRelationship($model, $relationship);

        return $column === '*' || $this->visibleAttributes($query->getRelation($relationship)->getRelated(), [$column => Attribute::make($column)]);
    }

    /**
     * Prepares the summaries of the attributes a selection may read. A summary needs an attribute the caller may view without a record, since a per-record check can't apply to a total.
     *
     * @param  Builder<Model>  $records  The matching records.
     * @param  array<string, array{string, Summarizer}>  $summarizers
     * @param  list<string> | null  $ids  The requested summaries, or `null` for every one.
     */
    private function listSummaries(Builder $records, ListSelection $selection, array $summarizers, ?array $ids, ?Resource $resource): ListSummaries
    {
        $available = [];
        $related = [];
        $relationships = null;

        foreach ($summarizers as $id => [$attribute, $summarizer]) {
            if ((($ids !== null) && ! in_array($id, $ids, true)) || $summarizer->isHidden() || ! $this->canSummarizeAttribute($selection, $attribute)) {
                continue;
            }

            $target = $selection->aggregates[$attribute] ?? (str_contains($attribute, '.') ? [null, Str::before($attribute, '.'), Str::after($attribute, '.'), null] : null);

            if ($target !== null) {
                $relationships ??= $resource?->getRelationships() ?? [];
                $relation = in_array($target[1], $relationships, true) && ! str_contains($target[2], '.') ? $records->getRelation($target[1]) : null;

                // A related value must be one value per record, through a relationship the caller may read.
                if (($relation === null) || (($target[0] === null) && ! ($relation instanceof BelongsTo || $relation instanceof HasOne)) || ! $this->canReadRelatedValue($records, $target, $resource)) {
                    continue;
                }

                $related[$attribute] = fn (Builder $rows): Builder => $this->relatedQuery($rows, $target);
            }

            $available[$id] = [$attribute, $summarizer];
        }

        // Cursor pages don't know where a group starts or ends, and a per-record view rule on the group column can't apply to a group's key.
        $column = $selection->grouping?->getColumn();
        $isGroupKeyRestricted = ($column !== null) && array_any(
            [$selection->groupingInputs[$column] ?? null, $selection->columnViewRules[$column] ?? null],
            static fn (?Attribute $attribute): bool => $attribute?->getAttributeCase()?->getAttribute()->hasViewAuthorizationCallback() ?? false,
        );
        $grouping = (($selection->grouping?->canSummarize() ?? false) && ($selection->paginationMode !== PaginationMode::Cursor) && ! $isGroupKeyRestricted) ? $selection->grouping : null;

        return new ListSummaries($records, $available, $related, $grouping, $selection->hasDuplicateLinks);
    }

    /** A summary needs an attribute the caller may view without a specific record, since a per-record rule can't apply to a total. */
    private function canSummarizeAttribute(ListSelection $selection, string $attribute): bool
    {
        $definition = $selection->attributes[$attribute] ?? null;
        $rule = $selection->columnViewRules[$attribute] ?? null;

        return ($definition !== null) && $definition->canViewAttribute() && ! $definition->getAttributeCase()?->getAttribute()->hasViewAuthorizationCallback()
            && ($rule?->canViewAttribute() !== false) && ! $rule?->getAttributeCase()?->getAttribute()->hasViewAuthorizationCallback();
    }

    private function validateDisplayRelationship(Model $model, string $name): void
    {
        $method = method_exists($model, $name) ? new ReflectionMethod($model, $name) : null;
        $type = $method?->getReturnType();

        if (! $method?->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters()
            || ! $type instanceof ReflectionNamedType || ! in_array($type->getName(), [BelongsTo::class, HasOne::class, HasMany::class, MorphMany::class, BelongsToMany::class, MorphToMany::class], true)) {
            throw new LogicException("Expected a public relationship [{$name}] returning BelongsTo, HasOne, HasMany, MorphMany, BelongsToMany or MorphToMany.");
        }
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  array<string, Attribute>  $attributes
     */
    private function selectAttributes(Builder $query, array $attributes): void
    {
        $fields = [];
        $related = [];

        foreach ($attributes as $path => $attribute) {
            if (str_contains($path, '.')) {
                $related[Str::beforeLast($path, '.')][] = Str::afterLast($path, '.');
            } else {
                $fields[] = $path;
            }
        }

        $loads = [];

        foreach ($related as $name => $columns) {
            if (isset($query->getEagerLoads()[$name])) {
                continue;
            }

            $this->validateDisplayRelationship($query->getModel(), $name);
            $relation = $query->getRelation($name);

            if ($relation instanceof BelongsTo && ! $relation instanceof MorphTo) {
                $fields[] = $relation->getForeignKeyName();
                $columns[] = $relation->getOwnerKeyName();
            } elseif ($relation instanceof HasOne || $relation instanceof HasMany || $relation instanceof MorphMany) {
                $fields[] = $relation->getLocalKeyName();
                $columns[] = $relation->getForeignKeyName();
            } elseif ($relation instanceof BelongsToMany) {
                $fields[] = $relation->getParentKeyName();
                $columns[] = $relation->getRelatedKeyName();
            } else {
                throw new LogicException("Expected a BelongsTo, HasOne, HasMany, MorphMany or BelongsToMany relationship [{$name}].");
            }

            $loads[$name] = function (Relation $relation) use ($columns): void {
                $relatedQuery = $relation->getQuery();

                if ($relatedQuery->getQuery()->columns === null) {
                    $relatedQuery->select($this->readColumns($relatedQuery, $columns));
                }
            };
        }

        if ($query->getQuery()->columns === null) {
            $query->select($this->readColumns($query, $fields));
        }

        if ($loads !== []) {
            $existing = $query->getEagerLoads();
            // @phpstan-ignore filament.directQuery (Only eager load declared relationships on the scoped page, preserving related model tenancy and existing restrictions.)
            $query->with($loads);
            $query->setEagerLoads($existing + $query->getEagerLoads());
        }
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  list<string>  $attributes
     * @return list<string>
     */
    private function readColumns(Builder $query, array $attributes): array
    {
        $model = $query->getModel();
        $columns = array_unique([$model->getKeyName(), ...$attributes]);

        // Application eager loads, accessors and custom casts can read other attributes.
        if (($this instanceof Resource && $this->hasReadIdentifier()) || $query->getEagerLoads() || $query->getQuery()->columns || array_any(
            $columns,
            static fn (string $column): bool => ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $column)
            || $model->hasAnyGetMutator($column)
            || (is_string($cast = $model->getCasts()[$column] ?? null) && class_exists(Str::before($cast, ':'))),
        )) {
            return [$query->qualifyColumn('*')];
        }

        return array_map($query->qualifyColumn(...), array_values($columns));
    }

    private function acceptsFilterValue(?string $type, bool | float | int | string $value): bool
    {
        // MySQL stores booleans as `tinyint(1)` and Laravel binds them as integers.
        if (is_bool($value) && ($type === 'tinyint')) {
            return true;
        }

        if (in_array($type, ['float4', 'float8', 'float', 'double', 'real'], true)) {
            $number = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_FLOAT);

            if (($number === false) || ($type !== 'float4')) {
                return $number !== false;
            }

            // PostgreSQL rejects a nonzero `real` that rounds to zero or infinity in single precision.
            $single = unpack('fvalue', pack('f', $number))['value'] ?? null;

            return is_float($single) && is_finite($single) && (($number === 0.0) || ($single !== 0.0));
        }

        $integer = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_INT);

        return match ($type) {
            'int2' => ($integer !== false) && ($integer >= -32768) && ($integer <= 32767),
            'int4' => ($integer !== false) && ($integer >= -2147483648) && ($integer <= 2147483647),
            'int8', 'bigint', 'integer', 'int', 'smallint', 'mediumint', 'tinyint' => $integer !== false,
            'decimal', 'numeric' => is_numeric($value),
            default => true,
        };
    }

    /**
     * @param  array<string, Attribute>  $attributes
     * @return array<string, Attribute>
     */
    protected function visibleAttributes(Model $record, array $attributes): array
    {
        $visible = $record->getVisible();
        $hidden = $record->getHidden();

        return array_filter($attributes, static function (string $path) use ($visible, $hidden): bool {
            $name = Str::before($path, '.');

            return (! $visible || in_array($name, $visible, true)) && ! in_array($name, $hidden, true) && ! in_array($path, $hidden, true);
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Without a record, decides whether a list or document may use the attribute at all.
     *
     * @param  array<string, Attribute>  $attributes
     * @return array<string, Attribute>
     */
    protected function viewableAttributes(array $attributes, ?Model $record = null): array
    {
        return array_filter($attributes, static fn (Attribute $attribute): bool => $attribute->canViewAttribute($record));
    }

    /** @return array<string, mixed> */
    private function relatedValues(Model $record, string $path): array
    {
        [$relationship, $field] = explode('.', $path, 2);
        $related = $record->getRelations()[$relationship] ?? null;
        $attributes = [$field => Attribute::make($field)];
        $values = [];

        foreach ($related instanceof Collection ? $related : [$related] as $row) {
            if (! $row instanceof Model || ! $this->visibleAttributes($row, $attributes) || ! $row->hasAttribute($field)) {
                continue;
            }

            $value = $row->getAttributeValue($field);

            if (! $related instanceof Collection) {
                return [$path => $value];
            }

            // One value per related row, even a blank one, so a calculation can pair fields of the same row.
            $values[] = $value;
        }

        return $values !== [] ? [$path => $values] : [];
    }

    private static function modelKey(Model $record, bool $useLinkKey = false): int | string
    {
        $key = $useLinkKey ? $record->getRawOriginal('filament_link_key') : $record->getKey();

        if ((! is_int($key)) && (! is_string($key))) {
            throw new LogicException('The resource query must include an integer or string model key.');
        }

        return $key;
    }

    /**
     * @param  array<string, Attribute>  $attributes
     * @param  array<string, string>  $aliases
     */
    protected function toRecord(Model $record, array $attributes, array $aliases = [], bool $useLinkKey = false): Record
    {
        $key = self::modelKey($record, $useLinkKey);
        $values = [];

        foreach ($this->viewableAttributes($this->visibleAttributes($record, $attributes), $record) as $definition) {
            $attribute = $definition->getName();

            if (isset($aliases[$attribute])) {
                $values[$attribute] = $record->getAttributeValue($aliases[$attribute]);

                continue;
            }

            if (str_contains($attribute, '.')) {
                $values[$attribute] = $this->relatedValues($record, $attribute)[$attribute] ?? null;

                continue;
            }

            if (! $record->hasAttribute($attribute)) {
                throw new LogicException("Missing resource attribute [{$attribute}].");
            }

            $values[$attribute] = $record->getAttributeValue($attribute);
        }

        return app(Record::class, ['key' => $key, 'attributes' => $values, 'readIdentifier' => $this instanceof Resource ? $this->getReadIdentifier($record) : null]);
    }
}
