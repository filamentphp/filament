<?php

namespace Filament\QueryBuilder\Constraints\DateConstraint;

use Filament\Localization;

enum DateUnit: string
{
    case Second = 'second';
    case Minute = 'minute';
    case Hour = 'hour';
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Quarter = 'quarter';
    case Year = 'year';

    public function getLabel(): string
    {
        return Localization::get("filament-query-builder::query-builder.operators.date.unit_labels.{$this->value}");
    }

    public function isTimeUnit(): bool
    {
        return in_array($this, [self::Second, self::Minute, self::Hour], strict: true);
    }
}
