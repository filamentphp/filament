<?php

namespace Filament\QueryBuilder\Constraints\DateConstraint\Operators;

use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;
use Filament\Localization;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Matches a month of any year, read from the stored value.
 */
class IsMonthOperator extends Operator
{
    protected const bool ONLY_ADDS_WHERE_CLAUSES = true;

    protected function setUp(): void
    {
        $this->name('isMonth');
        $this->translationKey = 'filament-query-builder::query-builder.operators.date.is_month';
        $this->form(static fn (): array => [
            Select::make('month')
                ->label(Localization::get('filament-query-builder::query-builder.operators.date.form.month.label'))
                ->options(array_combine(range(1, 12), array_map(static::getMonthLabel(...), range(1, 12))))
                ->required(),
        ]);
    }

    protected function getDefaultSummary(): string
    {
        if ($this->translationKey === null) {
            return parent::getDefaultSummary() . ' ' . static::getMonthLabel($this->getMonth());
        }

        return Localization::get($this->translationKey . ($this->isInverse() ? '.summary.inverse' : '.summary.direct'), [
            'attribute' => $this->getConstraint()->getAttributeLabel(),
            'month' => static::getMonthLabel($this->getMonth()),
        ]);
    }

    public function describe(): array
    {
        return ['month' => $this->getMonth()];
    }

    public function apply(Builder $query, string $qualifiedColumn): Builder
    {
        $query->whereMonth($qualifiedColumn, $this->isInverse() ? '!=' : '=', $this->getMonth());

        return $query;
    }

    protected static function getMonthLabel(int $month): string
    {
        return DateOperator::translatedFormat(new CarbonImmutable(sprintf('2000-%02d-01', $month), 'UTC'), 'F');
    }

    private function getMonth(): int
    {
        $month = $this->getSettings()['month'] ?? null;

        return is_numeric($month) ? (int) $month : throw new LogicException('The month operator needs a [month] setting.');
    }
}
