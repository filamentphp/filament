<?php

namespace Filament\QueryBuilder\Constraints\DateConstraint\Operators;

use Filament\Forms\Components\TextInput;
use Filament\Localization;

class IsYearOperator extends DateOperator
{
    protected function setUp(): void
    {
        $this->name('isYear');
        $this->translationKey = 'filament-query-builder::query-builder.operators.date.is_year';
        $this->form([
            TextInput::make('year')
                ->label(static fn (): string => Localization::get('filament-query-builder::query-builder.operators.date.form.year.label'))
                ->integer()
                ->minValue(1)
                ->maxValue(9999)
                ->required(),
        ]);
    }

    protected function getRange(): array
    {
        $year = $this->getYear();

        return [$this->startOfDay($year), $this->startOfDay($year + 1)];
    }

    protected function getSummaryParameters(): array
    {
        return ['year' => (string) $this->getYear()];
    }

    protected function getPoint(): array
    {
        return [static::calendarDate($this->getYear()), false];
    }

    private function getYear(): int
    {
        return (int) $this->getRequiredSetting('year');
    }
}
