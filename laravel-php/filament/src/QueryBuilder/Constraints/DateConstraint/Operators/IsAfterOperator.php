<?php

namespace Filament\QueryBuilder\Constraints\DateConstraint\Operators;

class IsAfterOperator extends DateOperator
{
    protected function setUp(): void
    {
        $this->name('isAfter');
        $this->translationKey = 'filament-query-builder::query-builder.operators.date.is_after';
        $this->form(static fn (self $operator): array => $operator->getPointFormSchema());
    }

    protected function getRange(): array
    {
        [$point, $isInstant] = $this->getPoint();

        return [$isInstant ? $point : $this->startOfDay($point->year, $point->month, $point->day), null];
    }

    protected function getSummaryParameters(): array
    {
        return $this->getPointSummaryParameters();
    }
}
