<?php

namespace Filament\QueryBuilder\Constraints\TextConstraint\Operators;

class StartsWithOperator extends TextOperator
{
    protected const bool TRAILING_WILDCARD = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->name('startsWith')->label(static fn (bool $isInverse): string => $isInverse ? 'Does not start with' : 'Starts with');
    }
}
