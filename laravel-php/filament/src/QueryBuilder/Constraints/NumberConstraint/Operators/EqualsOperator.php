<?php

namespace Filament\QueryBuilder\Constraints\NumberConstraint\Operators;

class EqualsOperator extends NumberOperator
{
    protected function setUp(): void
    {
        $this->name('equals');
        $this->translationKey = 'filament-query-builder::query-builder.operators.number.equals';
        $this->form(static fn (self $operator): array => [$operator->getNumberInput('number'), ...$operator->getAggregateSchema()]);
    }

    protected function getComparisons(): array
    {
        return [[$this->isInverse() ? '!=' : '=', 'number']];
    }

    protected function getSummaryParameters(): array
    {
        return ['number' => $this->formatNumber($this->getNumber('number'))];
    }
}
