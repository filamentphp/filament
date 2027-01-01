<?php

namespace Filament\QueryBuilder\Constraints\NumberConstraint\Operators;

use Brick\Math\BigDecimal;
use Filament\Localization;
use Filament\Schemas\Components\Grid;
use Illuminate\Validation\ValidationException;

/** Matches numbers from the first to the second, including both. Inverse rules match numbers outside them. */
class IsBetweenOperator extends NumberOperator
{
    protected function setUp(): void
    {
        $this->name('isBetween');
        $this->translationKey = 'filament-query-builder::query-builder.operators.number.is_between';
        $this->form(static fn (self $operator): array => [
            Grid::make(2)->schema([$operator->getNumberInput('from'), $operator->getNumberInput('to')]),
            ...$operator->getAggregateSchema(),
        ]);
    }

    public function validatedSettings(array $input): array
    {
        $settings = parent::validatedSettings($input);
        $operator = (clone $this)->settings($settings);

        if (BigDecimal::of((string) $operator->getNumber('from'))->isGreaterThan((string) $operator->getNumber('to'))) {
            throw ValidationException::withMessages(['to' => Localization::get('filament-query-builder::validation.number.between', [
                'from' => $operator->formatNumber($operator->getNumber('from')),
            ])]);
        }

        return $settings;
    }

    protected function getComparisons(): array
    {
        return $this->isInverse() ? [['<', 'from'], ['>', 'to']] : [['>=', 'from'], ['<=', 'to']];
    }

    protected function getSummaryParameters(): array
    {
        return [
            'from' => $this->formatNumber($this->getNumber('from')),
            'to' => $this->formatNumber($this->getNumber('to')),
        ];
    }
}
