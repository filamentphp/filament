<?php

namespace Filament\QueryBuilder\Constraints\NumberConstraint\Operators;

class IsMaxOperator extends NumberOperator
{
    protected function setUp(): void
    {
        $this->name('isMax');
        $this->translationKey = 'filament-query-builder::query-builder.operators.number.is_max';
        $this->form(static fn (self $operator): array => [$operator->getNumberInput('number'), ...$operator->getAggregateSchema()]);
    }

    protected function getComparisons(): array
    {
        return [[$this->isInverse() ? '>' : '<=', 'number']];
    }

    protected function getSummaryParameters(): array
    {
        return ['number' => $this->formatNumber($this->getNumber('number'))];
    }
}
