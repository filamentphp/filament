<?php

declare(strict_types=1);

namespace Filament\Tables\Components;

class ReorderRecordsTrigger extends TableComponent
{
    public function getType(): string
    {
        return 'table-reorder-trigger';
    }
}
