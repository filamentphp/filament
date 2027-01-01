<?php

namespace Filament\QueryBuilder\Constraints;

use Closure;
use Filament\QueryBuilder\Constraints\DateConstraint\Operators\IsAfterOperator;
use Filament\QueryBuilder\Constraints\DateConstraint\Operators\IsBeforeOperator;
use Filament\QueryBuilder\Constraints\DateConstraint\Operators\IsDateOperator;
use Filament\QueryBuilder\Constraints\DateConstraint\Operators\IsMonthOperator;
use Filament\QueryBuilder\Constraints\DateConstraint\Operators\IsYearOperator;
use Filament\QueryBuilder\Constraints\Operators\IsFilledOperator;

class DateConstraint extends Constraint
{
    use Concerns\CanBeNullable;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $hasTime = false;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $timezone = null;

    protected function setUp(): void
    {
        $this->icon('query-builder::constraints.date');
        $this->operators([
            IsAfterOperator::class,
            IsBeforeOperator::class,
            IsDateOperator::class,
            IsMonthOperator::class,
            IsYearOperator::class,
            IsFilledOperator::make()->castToString()->visible(static fn (DateConstraint $constraint): bool => $constraint->isNullable()),
        ]);
    }

    public function time(bool | Closure $condition = true): static
    {
        $this->hasTime = $condition;

        return $this;
    }

    public function hasTime(): bool
    {
        return (bool) $this->resolve($this->hasTime);
    }

    public function timezone(string | Closure | null $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function getTimezone(): string
    {
        return $this->resolve($this->timezone) ?? config()->string('app.timezone');
    }
}
