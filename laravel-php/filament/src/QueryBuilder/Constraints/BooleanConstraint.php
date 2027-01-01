<?php

namespace Filament\QueryBuilder\Constraints;

use Filament\QueryBuilder\Constraints\BooleanConstraint\Operators\IsTrueOperator;
use Filament\QueryBuilder\Constraints\Operators\IsFilledOperator;

class BooleanConstraint extends Constraint
{
    use Concerns\CanBeNullable;

    protected function setUp(): void
    {
        $this->icon('query-builder::constraints.boolean');
        $this->operators([
            IsTrueOperator::class,
            IsFilledOperator::make()->castToString()->visible(static fn (BooleanConstraint $constraint): bool => $constraint->isNullable()),
        ]);
    }
}
