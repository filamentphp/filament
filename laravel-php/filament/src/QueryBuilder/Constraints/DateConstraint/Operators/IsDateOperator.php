<?php

namespace Filament\QueryBuilder\Constraints\DateConstraint\Operators;

use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Localization;

class IsDateOperator extends DateOperator
{
    protected function setUp(): void
    {
        $this->name('isDate');
        $this->translationKey = 'filament-query-builder::query-builder.operators.date.is_date';
        $this->form([
            DatePicker::make('date')
                ->label(static fn (): string => Localization::get('filament-query-builder::query-builder.operators.date.form.date.label'))
                ->required(),
        ]);
    }

    protected function getRange(): array
    {
        [$date] = $this->getPoint();

        return [$this->startOfDay($date->year, $date->month, $date->day), $this->nextDay($date)];
    }

    protected function getSummaryParameters(): array
    {
        return ['date' => $this->formatDate($this->getPoint()[0], withTime: false)];
    }

    protected function getPoint(): array
    {
        return [CarbonImmutable::parse($this->getRequiredSetting('date'), 'UTC'), false];
    }
}
