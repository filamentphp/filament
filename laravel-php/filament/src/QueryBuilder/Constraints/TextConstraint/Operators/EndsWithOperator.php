<?php

declare(strict_types=1);

namespace Filament\QueryBuilder\Constraints\TextConstraint\Operators;

class EndsWithOperator extends TextOperator
{
    protected const bool LEADING_WILDCARD = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->name('endsWith');
        $this->translationKey = 'filament-query-builder::query-builder.operators.text.ends_with';
    }
}
