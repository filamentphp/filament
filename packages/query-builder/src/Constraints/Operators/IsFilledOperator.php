<?php

namespace Filament\QueryBuilder\Constraints\Operators;

use Filament\QueryBuilder\Constraints\BooleanConstraint;
use Filament\QueryBuilder\Constraints\NumberConstraint;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

class IsFilledOperator extends Operator
{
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
            (($this->getConstraint() instanceof BooleanConstraint) || ($this->getConstraint() instanceof NumberConstraint))
        ) {
            // Compare numeric and boolean columns as text, otherwise `''` is cast to `0` and `0` or `false` values are treated as blank.
            $stringType = ($databaseConnection->getDriverName() === 'sqlsrv') ? 'nvarchar(max)' : 'char';

            $qualifiedStringColumn = new Expression('cast(' . $query->getQuery()->getGrammar()->wrap($qualifiedColumn) . " as {$stringType})");
        }

        return $query->where(
            fn (Builder $query) => $query
                ->{$this->isInverse() ? 'whereNull' : 'whereNotNull'}($qualifiedColumn)
                ->{$this->isInverse() ? 'orWhere' : 'whereNot'}($qualifiedStringColumn, ''),
        );
    }
}
