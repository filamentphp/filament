<?php

namespace Filament\QueryBuilder\Constraints;

use Closure;
use Filament\QueryBuilder\Constraints\Operators\IsFilledOperator;
use Filament\QueryBuilder\Constraints\TextConstraint\Operators\ContainsOperator;
use Filament\QueryBuilder\Constraints\TextConstraint\Operators\EndsWithOperator;
use Filament\QueryBuilder\Constraints\TextConstraint\Operators\EqualsOperator;
use Filament\QueryBuilder\Constraints\TextConstraint\Operators\StartsWithOperator;

class TextConstraint extends Constraint
{
    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isNullable = false;

    protected function setUp(): void
    {
        $this->icon('query-builder::constraints.text');
        $this->operators([
            ContainsOperator::class,
            StartsWithOperator::class,
            EndsWithOperator::class,
            EqualsOperator::class,
            IsFilledOperator::make()->visible(static fn (TextConstraint $constraint): bool => $constraint->isNullable()),
        ]);
    }

    public function nullable(bool | Closure $condition = true): static
    {
        $this->isNullable = $condition;

        return $this;
    }

    public function isNullable(): bool
    {
        return $this->resolve($this->isNullable);
    }
}
