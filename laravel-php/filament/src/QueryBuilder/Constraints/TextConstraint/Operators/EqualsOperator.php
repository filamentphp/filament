<?php

declare(strict_types=1);

namespace Filament\QueryBuilder\Constraints\TextConstraint\Operators;

class EqualsOperator extends TextOperator
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->name('equals');
        $this->translationKey = 'filament-query-builder::query-builder.operators.text.equals';
    }
}
