<?php

namespace Filament\QueryBuilder\Constraints\Operators;

use Closure;
use Filament\Localization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;

class IsFilledOperator extends Operator
{
    protected const bool ONLY_ADDS_WHERE_CLAUSES = true;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $shouldCastToString = false;

    protected function setUp(): void
    {
        $this->name('isFilled');
        $this->translationKey = 'filament-query-builder::query-builder.operators.is_filled';
    }

    protected function getDefaultSummary(): string
    {
        return $this->translationKey === null ? parent::getDefaultSummary() : Localization::get($this->translationKey . ($this->isInverse() ? '.summary.inverse' : '.summary.direct'), [
            'attribute' => $this->getConstraint()->getAttributeLabel(),
        ]);
    }

    public function castToString(bool | Closure $condition = true): static
    {
        $this->shouldCastToString = $condition;

        return $this;
    }

    public function shouldCastToString(): bool
    {
        return $this->shouldCastToString instanceof Closure ? $this->evaluate($this->shouldCastToString, ['operator' => $this]) : $this->shouldCastToString;
    }

    public function apply(Builder $query, string $qualifiedColumn): Builder
    {
        $grammar = $query->getQuery()->getGrammar();
        /** @var literal-string $column Grammar-quoted identifier from the authorized constraint. */
        $column = $grammar->wrap($qualifiedColumn);
        $text = match (true) {
            $grammar instanceof PostgresGrammar => new Expression("{$column}::text"),
            $grammar instanceof MySqlGrammar && $this->shouldCastToString() => new Expression("ifnull({$column}, '')"),
            $grammar instanceof SqlServerGrammar && $this->shouldCastToString() => new Expression("cast({$column} as nvarchar(max))"),
            default => $qualifiedColumn,
        };

        if ($this->isInverse()) {
            $query->whereNull($qualifiedColumn)->orWhere($text, '');
        } else {
            $query->whereNotNull($qualifiedColumn)->where($text, '!=', '');
        }

        return $query;
    }
}
