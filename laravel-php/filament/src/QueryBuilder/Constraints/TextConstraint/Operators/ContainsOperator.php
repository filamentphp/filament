<?php

namespace Filament\QueryBuilder\Constraints\TextConstraint\Operators;

class ContainsOperator extends TextOperator
{
    protected const bool LEADING_WILDCARD = true;

    protected const bool TRAILING_WILDCARD = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->name('contains')->label(static fn (bool $isInverse): string => $isInverse ? 'Does not contain' : 'Contains');
    }
}
