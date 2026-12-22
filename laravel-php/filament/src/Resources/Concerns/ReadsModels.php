<?php

namespace Filament\Resources\Concerns;

use Filament\Resources\Attribute;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use LogicException;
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

        $results = $query->paginate($selection->perPage, [$query->qualifyColumn('*')], page: $page);
        $results->setCollection($results->getCollection()->toBase());
        $results->through(fn (Model $record): Record => $this->toRecord($record, $selection->attributes));

        return $results;
    }

    /** @param Builder<Model> $query */
    private function applyListFilters(Builder $query, ListSelection $selection, bool $validateInput): void
    {
        foreach ($selection->values as $name => $value) {
            $filter = $selection->filters[$name];
            $attribute = $filter->getAttribute();

            // Eloquent casts describe output, not the type used for a database comparison.
            if ($validateInput && ! ($filter instanceof SelectFilter) && ! (($selection->sourceFilters[$name] ?? null) instanceof SelectFilter)) {
                $model = $query->getModel();
                $types ??= array_column($model->getConnection()->getSchemaBuilder()->getColumns($model->getTable()), 'type_name', 'name');

                if (! $this->acceptsFilterValue($types[$attribute] ?? null, $value)) {
                    throw new InvalidSelection('filters.' . $name);
                }
            }

            $query->where($query->qualifyColumn($attribute), '=', $value);
        }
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
        if ($record->getVisible() !== []) {
            $attributes = array_intersect_key($attributes, array_flip($record->getVisible()));
        }

        return array_diff_key($attributes, array_flip($record->getHidden()));
    }

    /** @param array<string, Attribute> $attributes */
    protected function toRecord(Model $record, array $attributes): Record
    {
        $key = $record->getKey();

        if ((! is_int($key)) && (! is_string($key))) {
            throw new LogicException('The resource query must include an integer or string model key.');
        }

        $values = [];

        foreach ($this->visibleAttributes($record, $attributes) as $definition) {
            $attribute = $definition->getName();

            if (! $record->hasAttribute($attribute)) {
                throw new LogicException("Missing resource attribute [{$attribute}].");
            }

            $values[$attribute] = $record->getAttributeValue($attribute);
        }

        return app(Record::class, ['key' => $key, 'attributes' => $values, 'readIdentifier' => $this instanceof Resource ? $this->getReadIdentifier($record) : null]);
    }
}
