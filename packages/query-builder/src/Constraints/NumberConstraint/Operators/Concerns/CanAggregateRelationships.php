<?php

namespace Filament\QueryBuilder\Constraints\NumberConstraint\Operators\Concerns;

use Filament\Forms\Components\Select;
use Filament\QueryBuilder\Constraints\NumberConstraint;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use LogicException;

use function Filament\Support\is_database_driver_supported;

trait CanAggregateRelationships
{
    public static function getAggregateSelectName(): string
    {
        return 'aggregate';
    }

    public static function getAggregateAverageKey(): string
    {
        return 'avg';
    }

    public static function getAggregateMaxKey(): string
    {
        return 'max';
    }

    public static function getAggregateMinKey(): string
    {
        return 'min';
    }

    public static function getAggregateSumKey(): string
    {
        return 'sum';
    }

    public function queriesRelationshipsUsingSubSelect(): bool
    {
        return parent::queriesRelationshipsUsingSubSelect() && ($this->getAggregate() === null);
    }

    protected function getNumericCastType(Builder $query): string
    {
        /** @var Connection $databaseConnection */
        $databaseConnection = $query->getConnection();

        $driver = $databaseConnection->getDriverName();

        return match ($driver) {
            'sqlite' => 'real',
            'pgsql' => 'numeric',
            'sqlsrv' => 'decimal(38,2)',
            default => 'decimal(65,2)',
        };
    }

    protected function applyAggregateComparison(Builder $query, string $operator, int | float $value): Builder
    {
        $relationshipName = $this->getConstraint()->getRelationshipName();
        $attributeForQuery = $this->getConstraint()->getAttributeForQuery();
        $aggregate = $this->getAggregate();
        $modifyRelationshipQueryUsing = $this->getConstraint()->getModifyRelationshipQueryUsing();
        $whereRelationAggregateMethod = 'whereRelationAggregate';

        if (
            (! is_database_driver_supported($query->getConnection())) &&
            method_exists($query, $whereRelationAggregateMethod)
        ) {
            return $query->{$whereRelationAggregateMethod}(
                $relationshipName,
                $attributeForQuery,
                $aggregate,
                $operator,
                $value,
                $modifyRelationshipQueryUsing
                    ? fn (Builder $relationshipQuery): Builder => $this->evaluate($modifyRelationshipQueryUsing, ['query' => $relationshipQuery]) ?? $relationshipQuery
                    : null,
            );
        }

        /** @var Relation $relationship */
        $relationship = Relation::noConstraints(
            static fn (): Relation => $query->getModel()->{$relationshipName}(),
        );

        $relatedModel = $relationship->getModel();
        $castType = $this->getNumericCastType($query);

        if (! ($relationship instanceof BelongsToMany) && ! ($relationship instanceof HasOneOrMany)) {
            throw new LogicException('Relationship type [' . $relationship::class . '] is not supported for aggregate queries.');
        }

        $subQuery = $relationship->getRelationExistenceQuery(
            $relatedModel->newQueryWithoutRelationships(),
            $query,
            [],
        )->mergeConstraintsFrom($relationship->getQuery());

        $attributeForQuery = $subQuery->qualifyColumn($attributeForQuery);
        $attributeForQuery = $subQuery->getQuery()->getGrammar()->wrap($attributeForQuery);

        $subQuery->selectRaw("cast({$aggregate}({$attributeForQuery}) as {$castType})");

        if ($modifyRelationshipQueryUsing) {
            $relationshipQuery = clone $subQuery->getQuery();
            $subQuery = $this->evaluate($modifyRelationshipQueryUsing, ['query' => $subQuery]) ?? $subQuery;

            // Keep the relationship correlation mandatory even if the callback adds an `orWhere()`.
            $modifiedQuery = clone $subQuery->getQuery();
            $subQuery->getQuery()->wheres = [];
            $subQuery->getQuery()->setBindings([], 'where');
            $subQuery->getQuery()->addNestedWhereQuery($relationshipQuery);
            $subQuery->getQuery()->addNestedWhereQuery($modifiedQuery);
        }

        $subQuery = $subQuery->toBase();

        return $query->whereRaw("({$subQuery->toSql()}) {$operator} ?", [...$subQuery->getBindings(), $value]);
    }

    protected function getAggregateSelect(): Select
    {
        return Select::make(static::getAggregateSelectName())
            ->label(__('filament-query-builder::query-builder.operators.number.form.aggregate.label'))
            ->options([
                static::getAggregateSumKey() => __('filament-query-builder::query-builder.operators.number.aggregates.sum.label'),
                static::getAggregateAverageKey() => __('filament-query-builder::query-builder.operators.number.aggregates.average.label'),
                static::getAggregateMaxKey() => __('filament-query-builder::query-builder.operators.number.aggregates.max.label'),
                static::getAggregateMinKey() => __('filament-query-builder::query-builder.operators.number.aggregates.min.label'),
            ])
            ->visible($this->getConstraint()->queriesRelationships());
    }

    protected function getAggregate(): ?string
    {
        $aggregate = $this->getSettings()[static::getAggregateSelectName()] ?? null;

        if ($aggregate === null) {
            return null;
        }

        // Security: a tampered request can set the aggregate to a non-scalar (e.g. an array),
        // which would throw a `TypeError` at the `array_key_exists()` offset check below. Fail
        // closed by treating anything that is not a recognised option as no aggregate.
        if (! is_scalar($aggregate)) {
            return null;
        }

        if (! array_key_exists($aggregate, $this->getAggregateSelect()->getOptions())) {
            return null;
        }

        return (string) $aggregate;
    }

    protected function getAttributeLabel(): string
    {
        $attributeLabel = $this->getConstraint()->getAttributeLabel();

        return __(match ($this->getAggregate()) {
            static::getAggregateAverageKey() => 'filament-query-builder::query-builder.operators.number.aggregates.average.summary',
            static::getAggregateMaxKey() => 'filament-query-builder::query-builder.operators.number.aggregates.max.summary',
            static::getAggregateMinKey() => 'filament-query-builder::query-builder.operators.number.aggregates.min.summary',
            static::getAggregateSumKey() => 'filament-query-builder::query-builder.operators.number.aggregates.sum.summary',
            default => $attributeLabel,
        }, ['attribute' => $attributeLabel]);
    }

    public function getConstraint(): ?NumberConstraint
    {
        $constraint = parent::getConstraint();

        if (! ($constraint instanceof NumberConstraint)) {
            throw new LogicException('Constraint must be an instance of [' . NumberConstraint::class . '].');
        }

        return $constraint;
    }
}
