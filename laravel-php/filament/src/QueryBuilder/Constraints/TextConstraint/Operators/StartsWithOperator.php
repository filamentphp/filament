<?php

declare(strict_types=1);

namespace Filament\QueryBuilder\Constraints\TextConstraint\Operators;

class StartsWithOperator extends TextOperator
{
    protected const bool TRAILING_WILDCARD = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->name('startsWith');
        $this->translationKey = 'filament-query-builder::query-builder.operators.text.starts_with';
    }
}
