<?php

declare(strict_types=1);

namespace Filament\QueryBuilder\Constraints\TextConstraint\Operators;

class ContainsOperator extends TextOperator
{
    protected const bool LEADING_WILDCARD = true;

    protected const bool TRAILING_WILDCARD = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->name('contains');
        $this->translationKey = 'filament-query-builder::query-builder.operators.text.contains';
    }
}
