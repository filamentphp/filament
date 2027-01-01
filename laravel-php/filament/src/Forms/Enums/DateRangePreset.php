<?php

declare(strict_types=1);

namespace Filament\Forms\Enums;

enum DateRangePreset: string
{
    case Today = 'today';
    case Yesterday = 'yesterday';
    case WeekToDate = 'weekToDate';
    case PastSevenDays = 'pastSevenDays';
    case PastThirtyDays = 'pastThirtyDays';
    case MonthToDate = 'monthToDate';
    case PreviousMonth = 'previousMonth';
    case YearToDate = 'yearToDate';
}
