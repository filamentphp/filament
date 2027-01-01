<?php

declare(strict_types=1);

namespace Filament\Tables\Components;

class ReorderingIndicator extends TableComponent
{
    public function getType(): string
    {
        return 'table-reordering-indicator';
    }
}
