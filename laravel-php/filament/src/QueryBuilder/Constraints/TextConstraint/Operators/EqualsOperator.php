<?php

namespace Filament\QueryBuilder\Constraints\TextConstraint\Operators;

class EqualsOperator extends TextOperator
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->name('equals')->label(static fn (bool $isInverse): string => $isInverse ? 'Does not equal' : 'Equals');
    }
}
