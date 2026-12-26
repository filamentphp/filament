<?php

namespace Filament\Resources\Concerns;

use Filament\Resources\Attribute;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\QueryFilter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Pagination\LengthAwarePaginator;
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
    private function modelQuery(Builder $source): Builder
    {
        $source = $source->applyScopes();
        // @phpstan-ignore filament.directQuery (Copy the applied scopes, including tenancy, without reapplying model scopes.)
        $query = $source->getModel()->newModelQuery()->setEagerLoads($source->getEagerLoads());
        $this->restrictQuery($query, $source, keepSelections: true);

        return $query;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  Builder<covariant Model>  $scope
     */
    private function restrictQuery(Builder $query, Builder $scope, bool $keepSelections = false): void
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

        if ((! $differentSource) && (! $keepSelections) && ! ($base->havings && $base->columns)) {
            $query->whereIn($key, $selected->select($key));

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
            $query->whereIn($key, $records->select('selected_records.filament_resource_key'));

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
     * @return LengthAwarePaginator<int, Record>
     */
    private function paginateQuery(Builder $query, ListSelection $selection, int $page, bool $validateInput): LengthAwarePaginator
    {
        $this->applyListFilters($query, $selection, $validateInput);

        if ($selection->sort !== null) {
            $query->orderBy($query->qualifyColumn($selection->sort), $selection->direction);
        }

        if ($selection->sort !== $query->getModel()->getKeyName()) {
            $query->orderBy($query->getModel()->getQualifiedKeyName(), $selection->direction);
        }

        $aliases = $this->selectDisplayAttributes($query, $selection);
        $results = $query->paginate($selection->perPage, page: $page);
        $results->setCollection($results->getCollection()->toBase());
        $results->through(fn (Model $record): Record => $this->toRecord($record, $selection->attributes, $aliases));

        return $results;
    }

    /** @param Builder<Model> $query */
    private function applyListFilters(Builder $query, ListSelection $selection, bool $validateInput): void
    {
        foreach ($selection->filters as $name => $filter) {
            if (! isset($selection->values[$name]) || ! ($filter instanceof QueryFilter) || ! $filter->hasBaseQueryModificationCallback()) {
                continue;
            }

            $value = $selection->values[$name];
            // Eloquent groups the `orWhere()` clauses of each scope without discarding its joins.
            $scope ??= clone $query;
            $scope = $scope->withGlobalScope('filament.filter', static function (Builder $query) use ($filter, $value): void {
                // @phpstan-ignore filament.directQuery (Only detach this one-shot filter before a callback reads the scoped builder. Tenant restrictions remain on the outer query.)
                $query->withoutGlobalScope('filament.filter');
                $filter->applyToBaseQuery($query, is_array($value) ? $value : ['isActive' => $value]);
            })->applyScopes();
        }

        foreach ($selection->filters as $name => $filter) {
            if (! isset($selection->values[$name])) {
                continue;
            }

            $value = $selection->values[$name];

            if ($filter instanceof QueryBuilder && is_array($value)) {
                $filter->apply($scope ?? $query, $value);

                continue;
            }

            if ($filter instanceof Filter) {
                ($scope ?? $query)->where(static fn (Builder $query) => $filter->apply($query, is_array($value) ? $value : ['isActive' => $value]));

                continue;
            }

            $attribute = $filter->getAttribute();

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

        if (isset($scope)) {
            $filtered = $this->modelQuery($scope);
            $this->restrictQuery($filtered, $query);
            $query->setQuery($filtered->getQuery())->setEagerLoads($filtered->getEagerLoads());
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @return array<string, string>
     */
    private function selectDisplayAttributes(Builder $query, ListSelection $selection): array
    {
        $this->selectAttributes($query, array_diff_key($selection->attributes, $selection->aggregates));
        $aliases = [];
        $computed = [];

        foreach ($selection->aggregates as $name => [$operation, $relationship, $column]) {
            $alias = array_search([$operation, $relationship, $column], $computed, true);

            if ($alias === false) {
                $this->validateDisplayRelationship($query->getModel(), $relationship);
                $alias = 'filament_aggregate_' . count($aliases);
                $computed[$alias] = [$operation, $relationship, $column];
                // @phpstan-ignore filament.directQuery (The declared Eloquent relationship retains its constraints and the related model's panel tenancy scope.)
                $query->withAggregate($relationship . ' as ' . $alias, $column, $operation);
            }

            $aliases[$name] = $alias;
        }

        return $aliases;
    }

    private function validateDisplayRelationship(Model $model, string $name): void
    {
        $method = method_exists($model, $name) ? new ReflectionMethod($model, $name) : null;
        $type = $method?->getReturnType();

        if (! $method?->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters()
            || ! $type instanceof ReflectionNamedType || ! in_array($type->getName(), [BelongsTo::class, HasOne::class, HasMany::class], true)) {
            throw new LogicException("Expected a public relationship [{$name}] returning BelongsTo, HasOne or HasMany.");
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
            } elseif ($relation instanceof HasOne) {
                $fields[] = $relation->getLocalKeyName();
                $columns[] = $relation->getForeignKeyName();
            } else {
                throw new LogicException("Display attributes require a belongs-to or has-one relationship [{$name}].");
            }

            $loads[$name] = function (Relation $relation) use ($columns): void {
                $relatedQuery = $relation->getQuery();

                if ($relatedQuery->getQuery()->columns === null) {
                    $relatedQuery->select($this->readColumns($relatedQuery, $columns));
                }
            };
        }

        if ($query->getQuery()->columns === null) {
            // An attribute's view callback receives the whole record.
            $query->select(array_any($attributes, static fn (Attribute $attribute): bool => $attribute->getAttributeCase()?->getAttribute()->hasViewAuthorizationCallback() ?? false)
                ? [$query->qualifyColumn('*')]
                : $this->readColumns($query, $fields));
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

    private function relatedValue(Model $record, string $path): mixed
    {
        [$relationship, $field] = explode('.', $path, 2);

        $related = $record->getRelations()[$relationship] ?? null;

        return $related instanceof Model && $this->visibleAttributes($related, [$field => Attribute::make($field)]) && $related->hasAttribute($field) ? $related->getAttributeValue($field) : null;
    }

    /**
     * @param  array<string, Attribute>  $attributes
     * @param  array<string, string>  $aliases
     */
    protected function toRecord(Model $record, array $attributes, array $aliases = []): Record
    {
        $key = $record->getKey();

        if ((! is_int($key)) && (! is_string($key))) {
            throw new LogicException('The resource query must include an integer or string model key.');
        }

        $values = [];

        foreach ($this->viewableAttributes($this->visibleAttributes($record, $attributes), $record) as $definition) {
            $attribute = $definition->getName();

            if (isset($aliases[$attribute])) {
                $values[$attribute] = $record->getAttributeValue($aliases[$attribute]);

                continue;
            }

            if (str_contains($attribute, '.')) {
                $values[$attribute] = $this->relatedValue($record, $attribute);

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
