<?php

declare(strict_types=1);

namespace Filament\Forms\Components;

use Filament\Context;

class TimePicker extends DateTimePicker
{
    public function hasDate(Context $context): bool
    {
        return false;
    }
}
