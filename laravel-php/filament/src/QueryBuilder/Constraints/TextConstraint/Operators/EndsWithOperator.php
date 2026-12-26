<?php

namespace Filament\QueryBuilder\Constraints\TextConstraint\Operators;

class EndsWithOperator extends TextOperator
{
    protected const bool LEADING_WILDCARD = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->name('endsWith')->label(static fn (bool $isInverse): string => $isInverse ? 'Does not end with' : 'Ends with');
    }
}
