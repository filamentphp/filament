<?php

namespace Filament\QueryBuilder\Constraints\DateConstraint\Operators;

class IsBeforeOperator extends DateOperator
{
    protected function setUp(): void
    {
        $this->name('isBefore');
        $this->translationKey = 'filament-query-builder::query-builder.operators.date.is_before';
        $this->form(static fn (self $operator): array => $operator->getPointFormSchema());
    }

    protected function getRange(): array
    {
        [$point, $isInstant] = $this->getPoint();

        // The selected day or second is included.
        return [null, $isInstant ? $point->addSecond() : $this->nextDay($point)];
    }

    protected function getSummaryParameters(): array
    {
        return $this->getPointSummaryParameters();
    }
}
