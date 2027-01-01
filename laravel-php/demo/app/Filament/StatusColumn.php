<?php

declare(strict_types=1);

namespace App\Filament;

use Filament\Tables\Columns\Column;

class StatusColumn extends Column
{
    public function getType(): string
    {
        return 'status-column';
    }
}
