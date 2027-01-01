<?php

declare(strict_types=1);

namespace Filament\Forms\Components;

use Filament\Context;

class DatePicker extends DateTimePicker
{
    public function hasTime(Context $context): bool
    {
        return false;
    }
}
