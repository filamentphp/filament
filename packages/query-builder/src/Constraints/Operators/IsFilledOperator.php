<?php

namespace Filament\QueryBuilder\Constraints\Operators;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

class IsFilledOperator extends Operator
{
    protected bool | Closure $shouldCastToString = false;

    public function castToString(bool | Closure $condition = true): static
    {
        $this->shouldCastToString = $condition;

        return $this;
    }

    public function shouldCastToString(): bool
    {
        return (bool) $this->evaluate($this->shouldCastToString);
    }

    public function getName(): string
    {
        return 'isFilled';
    }

    public function getLabel(): string
    {
        return __(
            $this->isInverse() ?
                    'filament-query-builder::query-builder.operators.is_filled.label.inverse' :
                    'filament-query-builder::query-builder.operators.is_filled.label.direct',
        );
    }

    public function getSummary(): string
    {
        return __(
            $this->isInverse() ?
                    'filament-query-builder::query-builder.operators.is_filled.summary.inverse' :
                    'filament-query-builder::query-builder.operators.is_filled.summary.direct',
            ['attribute' => $this->getConstraint()->getAttributeLabel()],
        );
    }

    public function apply(Builder $query, string $qualifiedColumn): Builder
    {
        $qualifiedStringColumn = $qualifiedColumn;

        /** @var Connection $databaseConnection */
        $databaseConnection = $query->getConnection();

        if ($databaseConnection->getDriverName() === 'pgsql') {
            $qualifiedStringColumn = new Expression('(' . $query->getQuery()->getGrammar()->wrap($qualifiedColumn) . ')::text');
        } elseif (
            in_array($databaseConnection->getDriverName(), ['mysql', 'mariadb', 'sqlsrv'], true) &&
            $this->shouldCastToString()
        ) {
            // Compare the column as text, otherwise `''` is cast to the column's type, which treats `0` and `false` as blank and, on MySQL, matches no dates.
            $wrappedColumn = $query->getQuery()->getGrammar()->wrap($qualifiedColumn);

            // `IFNULL(..., '')` converts non-text values to strings while preserving text column collations.
            $qualifiedStringColumn = new Expression($databaseConnection->getDriverName() === 'sqlsrv'
                ? "cast({$wrappedColumn} as nvarchar(max))"
                : "ifnull({$wrappedColumn}, '')");
        }

        return $query->where(
            fn (Builder $query) => $query
                ->{$this->isInverse() ? 'whereNull' : 'whereNotNull'}($qualifiedColumn)
                ->{$this->isInverse() ? 'orWhere' : 'whereNot'}($qualifiedStringColumn, ''),
        );
    }
}
